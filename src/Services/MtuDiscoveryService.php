<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use RuntimeException;

/**
 * Automated Path MTU Discovery (PMTUD) & Tunnel Overhead Diagnostics.
 *
 * Uses DF-bit (`ping -M do`) binary search with pre- and post-test baseline control checks
 * and repeat confirmation so transient single-packet loss is never mistaken for an MTU ceiling.
 *
 * Reports:
 *  - Largest confirmed unfragmented ICMP payload & suspected Path MTU (IPv4 +28B / IPv6 +48B)
 *  - IPv4 vs IPv6 differences
 *  - ICMP Fragmentation Needed / Packet Too Big responses & reported next-hop MTU
 *  - Possible PMTUD black holes (silent drops at larger sizes while small control packets pass)
 *  - Differences across multiple probes
 *  - VPN / Tunnel impact (IPsec, GRE, VXLAN, SD-WAN, PPPoE) & recommended TCP MSS clamping
 */
final class MtuDiscoveryService
{
    public const IPV4_OVERHEAD = 28; // 20B IPv4 + 8B ICMP
    public const IPV6_OVERHEAD = 48; // 40B IPv6 + 8B ICMPv6

    /**
     * Run automated Path MTU discovery locally or via a remote probe.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function discover(string $target, string $vantageId = 'local', array $options = [], ?callable $probeFn = null): array
    {
        $cleanTarget = MtrRunner::validateTarget($target);
        $settings = SettingsStore::all();
        $ipVersion = strtolower(trim((string) ($options['ip_version'] ?? '4')));
        if (! in_array($ipVersion, ['4', '6', 'both'], true)) {
            $ipVersion = filter_var($cleanTarget, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? '6' : '4';
        }

        if ($ipVersion === 'both') {
            $v4 = self::discoverSingleFamily($cleanTarget, $vantageId, '4', $settings, $probeFn, $options);
            $v6 = self::discoverSingleFamily($cleanTarget, $vantageId, '6', $settings, $probeFn, $options);
            $diff = ($v4['suspected_path_mtu'] !== null && $v6['suspected_path_mtu'] !== null)
                ? abs((int) $v4['suspected_path_mtu'] - (int) $v6['suspected_path_mtu'])
                : null;

            return [
                'ok' => ! empty($v4['ok']) || ! empty($v6['ok']),
                'target' => $cleanTarget,
                'vantage_id' => $vantageId,
                'ip_version' => 'both',
                'ipv4' => $v4,
                'ipv6' => $v6,
                'ipv4_vs_ipv6_diff_bytes' => $diff,
                'captured_at' => gmdate('c'),
            ];
        }

        return self::discoverSingleFamily($cleanTarget, $vantageId, $ipVersion, $settings, $probeFn, $options);
    }

    /**
     * Execute DF-bit binary-search discovery for IPv4 or IPv6 (injectable $probeFn for unit testing).
     *
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function discoverSingleFamily(
        string $target,
        string $vantageId,
        string $family,
        array $settings = [],
        ?callable $probeFn = null,
        array $options = []
    ): array {
        $overhead = ($family === '6') ? self::IPV6_OVERHEAD : self::IPV4_OVERHEAD;
        $minPayload = ($family === '6') ? (1280 - $overhead) : (576 - $overhead); // 1232B for IPv6, 548B for IPv4
        $maxPayload = ($family === '6') ? (1500 - $overhead) : (1500 - $overhead); // 1452B for IPv6, 1472B for IPv4
        $controlPayload = 56;

        // Enforce target CIDR policy
        $vantage = null;
        if ($vantageId !== '' && $vantageId !== 'local') {
            foreach ((array) ($settings['vantages'] ?? []) as $v) {
                if (is_array($v) && ($v['id'] ?? '') === $vantageId && ! empty($v['enabled'])) {
                    $vantage = $v;
                    break;
                }
            }
            if ($vantage === null && $probeFn === null) {
                throw new RuntimeException("Unknown or disabled vantage: {$vantageId}");
            }
            if ($vantage !== null) {
                MtrRunner::validateRemoteVantagePolicy($vantage, $settings);
            }
        }
        ProbeSecurityPolicy::assertTargetAllowed($target, $vantage, $settings);

        // If remote vantage without custom test probeFn, delegate entire discovery to remote probe's /mtu endpoint
        if ($vantage !== null && $probeFn === null) {
            return self::executeRemoteMtu($vantage, $target, $family, (string) ($options['user'] ?? 'system'));
        }

        $execProbe = $probeFn ?? static fn (int $payloadBytes): array => self::runLocalDfPing($target, $payloadBytes, $family);

        $probes = [];
        $fragNeeded = false;
        $reportedNextHopMtu = null;

        // 1. Pre-test baseline control check (56B)
        $ctrlStart = $execProbe($controlPayload);
        $probes[] = array_merge(['payload_bytes' => $controlPayload, 'phase' => 'baseline_control'], $ctrlStart);
        if (($ctrlStart['outcome'] ?? '') !== 'ok') {
            return self::finalizeReport($target, $vantageId, $family, $overhead, null, false, null, false, true, $probes);
        }

        // 2. Fast-path check at full standard 1500B MTU
        $fullTest = $execProbe($maxPayload);
        $probes[] = array_merge(['payload_bytes' => $maxPayload, 'phase' => 'max_mtu_check'], $fullTest);
        if (($fullTest['outcome'] ?? '') === 'frag_needed') {
            $fragNeeded = true;
            if (! empty($fullTest['next_hop_mtu'])) {
                $reportedNextHopMtu = (int) $fullTest['next_hop_mtu'];
            }
        }

        $largestOk = null;
        if (($fullTest['outcome'] ?? '') === 'ok') {
            $largestOk = $maxPayload;
        } else {
            // 3. Binary search between minPayload and maxPayload - 1
            $low = $minPayload;
            $high = $maxPayload - 1;
            $largestOk = $controlPayload;

            // If ICMP Frag Needed reported an exact next_hop_mtu, test that exact size immediately!
            if ($reportedNextHopMtu !== null && $reportedNextHopMtu >= ($minPayload + $overhead) && $reportedNextHopMtu < 1500) {
                $hintPayload = $reportedNextHopMtu - $overhead;
                $hintRes = $execProbe($hintPayload);
                $probes[] = array_merge(['payload_bytes' => $hintPayload, 'phase' => 'icmp_hint'], $hintRes);
                if (($hintRes['outcome'] ?? '') === 'ok') {
                    $largestOk = $hintPayload;
                    $low = $hintPayload + 1;
                } else {
                    $high = $hintPayload - 1;
                }
            }

            $steps = 0;
            while ($low <= $high && $steps < 9) {
                $steps++;
                $mid = intdiv($low + $high, 2);
                $res = $execProbe($mid);
                $probes[] = array_merge(['payload_bytes' => $mid, 'phase' => 'binary_search'], $res);

                if (($res['outcome'] ?? '') === 'ok') {
                    $largestOk = max($largestOk, $mid);
                    $low = $mid + 1;
                } else {
                    if (($res['outcome'] ?? '') === 'frag_needed') {
                        $fragNeeded = true;
                        if (! empty($res['next_hop_mtu'])) {
                            $reportedNextHopMtu = $reportedNextHopMtu === null
                                ? (int) $res['next_hop_mtu']
                                : min($reportedNextHopMtu, (int) $res['next_hop_mtu']);
                        }
                    }
                    $high = $mid - 1;
                }
            }

            // 4. Repeat confirmation on smallest failing size above largestOk to rule out transient single-packet loss
            $confirmFailSize = min($maxPayload, $largestOk + 8);
            $retest = $execProbe($confirmFailSize);
            $probes[] = array_merge(['payload_bytes' => $confirmFailSize, 'phase' => 'confirm_ceiling'], $retest);
            if (($retest['outcome'] ?? '') === 'ok') {
                // Transient loss occurred earlier — re-check maxPayload
                $retestMax = $execProbe($maxPayload);
                $probes[] = array_merge(['payload_bytes' => $maxPayload, 'phase' => 'retest_max'], $retestMax);
                if (($retestMax['outcome'] ?? '') === 'ok') {
                    $largestOk = $maxPayload;
                } else {
                    $largestOk = max($largestOk, $confirmFailSize);
                }
            } elseif (($retest['outcome'] ?? '') === 'frag_needed') {
                $fragNeeded = true;
                if (! empty($retest['next_hop_mtu'])) {
                    $reportedNextHopMtu = (int) $retest['next_hop_mtu'];
                }
            }
        }

        // 5. Post-test control check to confirm link stayed healthy throughout test
        $ctrlEnd = $execProbe($controlPayload);
        $probes[] = array_merge(['payload_bytes' => $controlPayload, 'phase' => 'post_control'], $ctrlEnd);
        $linkRemainedHealthy = (($ctrlEnd['outcome'] ?? '') === 'ok');

        // Suspected PMTUD black hole: Path MTU < 1500, NO ICMP Frag Needed / Packet Too Big received, and both baseline + post-control passed
        $pmtudBlackHole = ($largestOk !== null && ($largestOk + $overhead) < 1500 && ! $fragNeeded && $linkRemainedHealthy);

        return self::finalizeReport(
            $target,
            $vantageId,
            $family,
            $overhead,
            $largestOk,
            $fragNeeded,
            $reportedNextHopMtu,
            $pmtudBlackHole,
            false,
            $probes
        );
    }

    /**
     * Compare discovered Path MTUs across multiple probes to identify probe-specific tunnel/WAN bottlenecks.
     *
     * @param array<int, array<string, mixed>> $probeReports
     * @return array<string, mixed>
     */
    public static function compareAcrossProbes(array $probeReports): array
    {
        $mtus = [];
        foreach ($probeReports as $r) {
            if (! is_array($r) || ! isset($r['suspected_path_mtu']) || ! is_numeric($r['suspected_path_mtu'])) {
                continue;
            }
            $vid = (string) ($r['vantage_id'] ?? 'local');
            $mtus[$vid] = (int) $r['suspected_path_mtu'];
        }
        if (count($mtus) < 2) {
            return ['mismatch' => false, 'min_mtu' => $mtus !== [] ? min($mtus) : null, 'max_mtu' => $mtus !== [] ? max($mtus) : null, 'summary' => 'Single probe result.'];
        }
        $min = min($mtus);
        $max = max($mtus);
        $mismatch = ($min !== $max);

        return [
            'mismatch' => $mismatch,
            'min_mtu' => $min,
            'max_mtu' => $max,
            'diff_bytes' => $max - $min,
            'per_probe' => $mtus,
            'summary' => $mismatch
                ? sprintf('MTU mismatch across probes: ranges from %d B to %d B (%d B difference — check VPN/GRE/SD-WAN overhead on lower-MTU probe).', $min, $max, $max - $min)
                : sprintf('Consistent %d B Path MTU across all %d probes.', $max, count($mtus)),
        ];
    }

    /**
     * Parse Linux `ping -M do` output into structured outcome (`ok | frag_needed | timeout`).
     *
     * @return array{outcome: string, rtt_ms: float|null, next_hop_mtu: int|null, raw: string}
     */
    public static function parsePingOutput(string $output, int $exitCode): array
    {
        $clean = trim($output);
        $lower = strtolower($clean);

        if (preg_match('/frag needed|message too long|packet too big|local error:\s*message too long/i', $clean)) {
            $mtu = null;
            if (preg_match('/mtu[=\s:]+(\d{3,5})/i', $clean, $m)) {
                $mtu = (int) $m[1];
            }

            return ['outcome' => 'frag_needed', 'rtt_ms' => null, 'next_hop_mtu' => $mtu, 'raw' => substr($clean, 0, 200)];
        }

        if ($exitCode === 0 && (str_contains($lower, 'bytes from') || preg_match('/([1-9]\d*)\s+received/i', $clean))) {
            $rtt = null;
            if (preg_match('/time=([0-9.]+)\s*ms/i', $clean, $m)) {
                $rtt = round((float) $m[1], 2);
            }

            return ['outcome' => 'ok', 'rtt_ms' => $rtt, 'next_hop_mtu' => null, 'raw' => substr($clean, 0, 200)];
        }

        return ['outcome' => 'timeout', 'rtt_ms' => null, 'next_hop_mtu' => null, 'raw' => substr($clean, 0, 200)];
    }

    /**
     * Evaluate discovered Path MTU impact on VPN / tunnel technologies & compute recommended TCP MSS.
     *
     * @return array<string, mixed>
     */
    public static function evaluateVpnImpact(int $pathMtu, string $family = '4'): array
    {
        $tcpHdr = ($family === '6') ? 60 : 40;
        $recommendedMss = max(536, $pathMtu - $tcpHdr);

        $tunnels = [
            'ethernet_1500' => ['label' => 'Standard Ethernet (1500B)', 'fits' => $pathMtu >= 1500],
            'pppoe_1492' => ['label' => 'PPPoE (1492B)', 'fits' => $pathMtu >= 1492],
            'gre_1476' => ['label' => 'GRE Tunnel (1476B)', 'fits' => $pathMtu >= 1476],
            'vxlan_1450' => ['label' => 'VXLAN Overlay (1450B)', 'fits' => $pathMtu >= 1450],
            'ipsec_sdwan_1400' => ['label' => 'IPsec / SD-WAN (1400B)', 'fits' => $pathMtu >= 1400],
        ];

        if ($pathMtu >= 1500) {
            $note = 'Full 1500B Ethernet Path MTU confirmed — no fragmentation expected for standard IPsec, GRE, VXLAN, or SD-WAN traffic.';
        } elseif ($pathMtu >= 1450) {
            $note = sprintf('Reduced Path MTU (%dB) — typical of PPPoE/GRE/VXLAN encapsulation. Clamp TCP MSS to <= %d bytes.', $pathMtu, $recommendedMss);
        } elseif ($pathMtu >= 1380) {
            $note = sprintf('Tunnel-constrained Path MTU (%dB) — typical of IPsec/SD-WAN encapsulation. Enable TCP MSS clamping (<= %d bytes) to prevent stalls.', $pathMtu, $recommendedMss);
        } else {
            $note = sprintf('Severely constrained Path MTU (%dB) — double encapsulation or misconfigured tunnel MTU likely. Clamp TCP MSS to <= %d bytes and inspect intermediate tunnel interfaces.', $pathMtu, $recommendedMss);
        }

        return [
            'recommended_tcp_mss' => $recommendedMss,
            'tunnels' => $tunnels,
            'summary' => $note,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $probes
     * @return array<string, mixed>
     */
    private static function finalizeReport(
        string $target,
        string $vantageId,
        string $family,
        int $overhead,
        ?int $largestPayload,
        bool $fragNeeded,
        ?int $reportedNextHopMtu,
        bool $pmtudBlackHole,
        bool $baselineFailed,
        array $probes
    ): array {
        if ($baselineFailed || $largestPayload === null) {
            return [
                'ok' => false,
                'target' => $target,
                'vantage_id' => $vantageId,
                'ip_version' => $family,
                'header_overhead_bytes' => $overhead,
                'largest_payload_bytes' => null,
                'suspected_path_mtu' => null,
                'frag_needed_received' => false,
                'reported_next_hop_mtu' => null,
                'pmtud_black_hole_suspected' => false,
                'vpn_impact' => null,
                'status' => 'unreachable',
                'diagnosis' => 'Baseline 56B control probe failed — destination is unreachable or filtering ICMP (not an MTU issue).',
                'probes' => $probes,
                'captured_at' => gmdate('c'),
            ];
        }

        $pathMtu = $largestPayload + $overhead;
        if ($reportedNextHopMtu !== null && $reportedNextHopMtu > 0 && $reportedNextHopMtu < $pathMtu) {
            $pathMtu = $reportedNextHopMtu;
        }
        $vpnImpact = self::evaluateVpnImpact($pathMtu, $family);

        if ($pmtudBlackHole) {
            $status = 'degraded';
            $diag = sprintf(
                'Possible PMTUD black hole: Path MTU appears capped at %dB (max unfragmented payload %dB + %dB header), with silent drops and NO ICMP %s received.',
                $pathMtu,
                $largestPayload,
                $overhead,
                $family === '6' ? 'Packet Too Big' : 'Fragmentation Needed'
            );
        } elseif ($pathMtu < 1500) {
            $status = 'warning';
            $diag = sprintf(
                'Reduced Path MTU detected: %dB (max unfragmented payload %dB + %dB header)%s.',
                $pathMtu,
                $largestPayload,
                $overhead,
                $fragNeeded ? ' — confirmed via ICMP Fragmentation Needed / Packet Too Big' : ''
            );
        } else {
            $status = 'healthy';
            $diag = sprintf('Healthy 1500B Path MTU confirmed (%dB unfragmented payload + %dB IPv%s/ICMP header).', $largestPayload, $overhead, $family);
        }

        return [
            'ok' => true,
            'target' => $target,
            'vantage_id' => $vantageId,
            'ip_version' => $family,
            'header_overhead_bytes' => $overhead,
            'largest_payload_bytes' => $largestPayload,
            'suspected_path_mtu' => $pathMtu,
            'frag_needed_received' => $fragNeeded,
            'reported_next_hop_mtu' => $reportedNextHopMtu,
            'pmtud_black_hole_suspected' => $pmtudBlackHole,
            'vpn_impact' => $vpnImpact,
            'status' => $status,
            'diagnosis' => $diag,
            'probes' => $probes,
            'captured_at' => gmdate('c'),
        ];
    }

    /**
     * Execute a single DF-bit ping locally via strict argv proc_open (no shell interpolation).
     *
     * @return array{outcome: string, rtt_ms: float|null, next_hop_mtu: int|null, raw: string}
     */
    private static function runLocalDfPing(string $target, int $payloadBytes, string $family): array
    {
        $pingBin = is_executable('/usr/bin/ping') ? '/usr/bin/ping' : '/bin/ping';
        if (! is_executable($pingBin)) {
            throw new RuntimeException('ping binary not found on LibreNMS host.');
        }

        $argv = [
            $pingBin,
            $family === '6' ? '-6' : '-4',
            '-M', 'do',
            '-c', '2',
            '-W', '2',
            '-s', (string) max(16, min(1472, $payloadBytes)),
            '--',
            $target,
        ];

        $proc = @proc_open($argv, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (! is_resource($proc)) {
            return ['outcome' => 'timeout', 'rtt_ms' => null, 'next_hop_mtu' => null, 'raw' => 'Failed to spawn ping'];
        }
        fclose($pipes[0]);
        $out = (string) stream_get_contents($pipes[1])."\n".(string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return self::parsePingOutput($out, $code);
    }

    /**
     * Delegate MTU discovery to a remote hardened `mtr-probe.py` (/mtu endpoint).
     *
     * @param array<string, mixed> $vantage
     * @return array<string, mixed>
     */
    private static function executeRemoteMtu(array $vantage, string $target, string $family, string $user): array
    {
        $body = json_encode(['target' => $target, 'ip_version' => $family], JSON_UNESCAPED_SLASHES) ?: '{}';
        $ts = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Mtr-Timestamp: '.$ts,
            'X-Mtr-Nonce: '.$nonce,
            'X-Mtr-User: '.$user,
        ];
        if (! empty($vantage['secret'])) {
            $headers[] = 'X-Mtr-Signature: '.MtrRunner::signPayload($body, $ts, (string) $vantage['secret'], $nonce);
        }

        $ch = curl_init(rtrim((string) $vantage['url'], '/').'/mtu');
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize cURL for remote MTU discovery.');
        }
        $verifySsl = ! array_key_exists('verify_ssl', $vantage) || ! empty($vantage['verify_ssl']);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $body,
            CURLOPT_HTTPHEADER => $headers,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 35,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($resp === false) {
            throw new RuntimeException("Remote vantage '{$vantage['name']}' unreachable: {$err}");
        }
        if ($code === 404) {
            throw new RuntimeException("Remote vantage '{$vantage['name']}' does not support /mtu yet — redeploy mtr-probe.py v3.7.0.");
        }
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException("Remote vantage '{$vantage['name']}' returned HTTP {$code}: ".substr((string) $resp, 0, 160));
        }
        $decoded = json_decode((string) $resp, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Invalid JSON returned from remote /mtu endpoint.');
        }
        $decoded['vantage_id'] = (string) ($vantage['id'] ?? 'remote');

        return $decoded;
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

/**
 * Multi-level Route Fingerprinting, ECMP Recognition, and Persistent vs. Temporary
 * Route-Change Analyzer.
 *
 * Eliminates false-positive route-change alerts caused by transient `???` timeouts or
 * normal per-flow ECMP load balancing by computing 4 distinct fingerprints:
 *  1. strict_hash          — exact ordered IP sequence including `???` timeouts
 *  2. normalized_hash      — ignores transient `???` timeouts & duplicate consecutive hops
 *  3. router_identity_hash — interface-independent router identity (LibreNMS device_id or stripped rDNS)
 *  4. asn_path_hash        — ordered deduplicated ASN/provider sequence (detects ISP provider switches)
 */
final class RouteFingerprintAnalyzer
{
    /**
     * Compute multi-level route fingerprints for a single MTR hop list.
     *
     * @param array<int, array<string, mixed>> $hops
     * @return array{
     *   strict_hash: string,
     *   normalized_hash: string,
     *   router_identity_hash: string,
     *   asn_path_hash: string,
     *   asn_sequence: array<int, string>,
     *   router_sequence: array<int, string>
     * }
     */
    public static function fingerprint(array $hops): array
    {
        $strictParts = [];
        $normParts = [];
        $routerSeq = [];
        $asnSeq = [];

        foreach ($hops as $h) {
            if (! is_array($h)) {
                continue;
            }
            $isTimeout = ! empty($h['is_timeout']);
            $ip = strtolower(trim((string) ($h['ip'] ?? '')));
            $host = strtolower(trim((string) ($h['host'] ?? '')));
            $strictToken = ($isTimeout || $ip === '' || $ip === '???') ? '???' : $ip;
            $strictParts[] = $strictToken;

            if ($isTimeout || $ip === '' || $ip === '???') {
                continue;
            }

            if ($normParts === [] || $normParts[count($normParts) - 1] !== $ip) {
                $normParts[] = $ip;
            }

            $rId = self::routerIdentity($h);
            if ($rId !== '' && ($routerSeq === [] || $routerSeq[count($routerSeq) - 1] !== $rId)) {
                $routerSeq[] = $rId;
            }

            $asn = self::extractAsnLabel($h);
            if ($asn !== '' && ($asnSeq === [] || $asnSeq[count($asnSeq) - 1] !== $asn)) {
                $asnSeq[] = $asn;
            }
        }

        return [
            'strict_hash' => substr(sha1(implode('>', $strictParts)), 0, 12),
            'normalized_hash' => substr(sha1(implode('>', $normParts)), 0, 12),
            'router_identity_hash' => substr(sha1(implode('>', $routerSeq)), 0, 12),
            'asn_path_hash' => substr(sha1(implode('>', $asnSeq)), 0, 12),
            'asn_sequence' => $asnSeq,
            'router_sequence' => $routerSeq,
        ];
    }

    /**
     * Derive an interface-independent router identity from a hop record:
     *  1. LibreNMS `device_id` (`dev:<id>`) when enriched
     *  2. Reverse-DNS hostname with leading interface tokens stripped (e.g. `xe-0-0-1.core-rtr-01.corp.net` -> `core-rtr-01.corp.net`)
     *  3. Fallback to IP address
     *
     * @param array<string, mixed> $hop
     */
    public static function routerIdentity(array $hop): string
    {
        $devId = $hop['librenms_device_id'] ?? $hop['device_id'] ?? null;
        if ($devId !== null && is_numeric($devId) && (int) $devId > 0) {
            return 'dev:'.(int) $devId;
        }

        $host = strtolower(trim((string) ($hop['host'] ?? '')));
        $ip = strtolower(trim((string) ($hop['ip'] ?? '')));
        if ($host !== '' && $host !== '???' && filter_var($host, FILTER_VALIDATE_IP) === false) {
            // Strip common router interface prefixes like xe-0-0-1., et-0-0-0., gi0-1., ae1., te0-0-0-1., be10., lag-1.
            $stripped = preg_replace(
                '/^(?:(?:xe|et|ge|gi|fa|te|hu|fo|ae|be|po|lo|vl|vlan|eth|lag|irb|bvi|bundle-ether|port-channel|tenge|gig)[a-z0-9_-]*\.)+/i',
                '',
                $host
            );
            $clean = trim((string) $stripped, '.');
            if ($clean !== '' && str_contains($clean, '.')) {
                return 'rtr:'.$clean;
            }

            return 'rtr:'.$host;
        }

        return $ip !== '' ? 'ip:'.$ip : '';
    }

    /**
     * Analyze a chronological list of MTR runs to:
     *  - Learn expected ECMP alternatives per hop position
     *  - Suppress false-positive transient `???` timeout changes
     *  - Classify transitions: `provider_change` | `route_change` | `expected_ecmp`
     *  - Confirm `persistent` vs `temporary` changes across repeated traces
     *  - Build a deduplicated Route Fingerprint History
     *
     * @param array<int, array<string, mixed>> $chronologicalRuns Oldest-first runs (each with id, created_at, avg_rtt, vantage_id, vantage_name, hops)
     * @return array{
     *   events: array<int, array<string, mixed>>,
     *   real_change_count: int,
     *   transient_ignored_count: int,
     *   expected_ecmp_hops: array<int, array<string, mixed>>,
     *   fingerprint_history: array<int, array<string, mixed>>
     * }
     */
    public static function analyzeHistory(array $chronologicalRuns): array
    {
        $n = count($chronologicalRuns);
        if ($n === 0) {
            return [
                'events' => [],
                'real_change_count' => 0,
                'transient_ignored_count' => 0,
                'expected_ecmp_hops' => [],
                'fingerprint_history' => [],
            ];
        }

        // 1. Pre-compute fingerprints & per-hop IP frequencies to recognize expected ECMP alternatives
        $fingerprints = [];
        $hopIpCounts = [];
        $hopIpHosts = [];
        $fpHistoryMap = [];

        foreach ($chronologicalRuns as $idx => $run) {
            $hops = is_array($run['hops'] ?? null) ? $run['hops'] : [];
            $fp = self::fingerprint($hops);
            $fingerprints[$idx] = $fp;

            $normHash = $fp['normalized_hash'];
            $ts = (string) ($run['created_at'] ?? '');
            $rtt = (float) ($run['avg_rtt'] ?? 0.0);

            if (! isset($fpHistoryMap[$normHash])) {
                $fpHistoryMap[$normHash] = [
                    'normalized_hash' => $normHash,
                    'router_identity_hash' => $fp['router_identity_hash'],
                    'asn_path_hash' => $fp['asn_path_hash'],
                    'asn_path_label' => $fp['asn_sequence'] !== [] ? implode(' → ', $fp['asn_sequence']) : 'Internal',
                    'first_seen' => $ts,
                    'last_seen' => $ts,
                    'occurrences' => 0,
                    'rtt_sum' => 0.0,
                ];
            }
            $fpHistoryMap[$normHash]['occurrences']++;
            if ($ts !== '' && ($fpHistoryMap[$normHash]['first_seen'] === '' || $ts < $fpHistoryMap[$normHash]['first_seen'])) {
                $fpHistoryMap[$normHash]['first_seen'] = $ts;
            }
            if ($ts !== '' && $ts > $fpHistoryMap[$normHash]['last_seen']) {
                $fpHistoryMap[$normHash]['last_seen'] = $ts;
            }
            $fpHistoryMap[$normHash]['rtt_sum'] += $rtt;

            foreach ($hops as $h) {
                $hn = (int) ($h['hop'] ?? 0);
                $ip = strtolower(trim((string) ($h['ip'] ?? '')));
                if ($hn <= 0 || ! empty($h['is_timeout']) || $ip === '' || $ip === '???') {
                    continue;
                }
                $hopIpCounts[$hn][$ip] = ($hopIpCounts[$hn][$ip] ?? 0) + 1;
                $hopIpHosts[$hn][$ip] = (string) ($h['host'] ?? $ip);
            }
        }

        // ECMP hops: >= 2 distinct IPs at the same TTL; expected ECMP suppression activates once >=3 runs establish recurrence
        $expectedEcmpMap = [];
        $expectedEcmpHops = [];
        foreach ($hopIpCounts as $hn => $ipFreqs) {
            if (count($ipFreqs) >= 2) {
                $recurring = array_filter($ipFreqs, static fn (int $c): bool => $c >= 2);
                if ($n >= 3) {
                    $expectedEcmpMap[$hn] = $ipFreqs;
                }
                $expectedEcmpHops[] = [
                    'hop' => $hn,
                    'path_count' => count($ipFreqs),
                    'ips' => array_keys($ipFreqs),
                    'hosts' => array_values($hopIpHosts[$hn] ?? []),
                    'recurring_alternatives' => count($recurring),
                ];
            }
        }

        // 2. Detect and classify transitions between consecutive runs
        $events = [];
        $realChangeCount = 0;
        $transientIgnored = 0;

        for ($i = 1; $i < $n; $i++) {
            $prevRun = $chronologicalRuns[$i - 1];
            $currRun = $chronologicalRuns[$i];
            $prevFp = $fingerprints[$i - 1];
            $currFp = $fingerprints[$i];

            if ($prevFp['strict_hash'] === $currFp['strict_hash']) {
                continue;
            }

            // Suppress transient `???` timeout changes where normalized path is identical
            if ($prevFp['normalized_hash'] === $currFp['normalized_hash']) {
                $transientIgnored++;
                continue;
            }

            $prevHops = is_array($prevRun['hops'] ?? null) ? $prevRun['hops'] : [];
            $currHops = is_array($currRun['hops'] ?? null) ? $currRun['hops'] : [];
            $changedHops = self::diffHops($prevHops, $currHops);

            $providerChanged = ($prevFp['asn_path_hash'] !== $currFp['asn_path_hash']);
            $routerChanged = ($prevFp['router_identity_hash'] !== $currFp['router_identity_hash']);

            // Check if all changed hops are expected ECMP alternatives or same router different interface
            $allExpectedEcmp = $changedHops !== [];
            foreach ($changedHops as $ch) {
                $hn = (int) ($ch['hop'] ?? 0);
                if (! isset($expectedEcmpMap[$hn])) {
                    $allExpectedEcmp = false;
                    break;
                }
            }
            $isEcmpOnly = ! $providerChanged && (! $routerChanged || $allExpectedEcmp);

            if ($providerChanged) {
                $classification = 'provider_change';
            } elseif ($isEcmpOnly) {
                $classification = 'expected_ecmp';
            } else {
                $classification = 'route_change';
            }

            // Confirm persistence across repeated traces (look ahead to i+1)
            $persistence = 'unconfirmed';
            if ($i + 1 < $n) {
                $nextFp = $fingerprints[$i + 1];
                if ($nextFp['normalized_hash'] === $currFp['normalized_hash']) {
                    $persistence = 'persistent';
                } elseif ($nextFp['normalized_hash'] === $prevFp['normalized_hash']) {
                    $persistence = 'temporary';
                }
            }

            if ($classification !== 'expected_ecmp') {
                $realChangeCount++;
            }

            $events[] = [
                'timestamp' => (string) ($currRun['created_at'] ?? ''),
                'vantage_id' => (string) ($currRun['vantage_id'] ?? 'local'),
                'vantage_name' => (string) ($currRun['vantage_name'] ?? 'Local Poller'),
                'prev_snapshot_id' => (int) ($prevRun['id'] ?? 0),
                'snapshot_id' => (int) ($currRun['id'] ?? 0),
                'classification' => $classification,
                'persistence' => $persistence,
                'is_ecmp_only' => $isEcmpOnly,
                'provider_changed' => $providerChanged,
                'prev_asn_path' => $prevFp['asn_sequence'] !== [] ? implode(' → ', $prevFp['asn_sequence']) : 'Internal',
                'curr_asn_path' => $currFp['asn_sequence'] !== [] ? implode(' → ', $currFp['asn_sequence']) : 'Internal',
                'prev_rtt_ms' => round((float) ($prevRun['avg_rtt'] ?? 0.0), 1),
                'curr_rtt_ms' => round((float) ($currRun['avg_rtt'] ?? 0.0), 1),
                'rtt_delta_ms' => round(((float) ($currRun['avg_rtt'] ?? 0.0)) - ((float) ($prevRun['avg_rtt'] ?? 0.0)), 1),
                'changed_hops' => array_slice($changedHops, 0, 5),
            ];
        }

        // 3. Finalize fingerprint history sorted by occurrences desc
        $fpHistory = [];
        $maxOcc = 0;
        foreach ($fpHistoryMap as $entry) {
            $maxOcc = max($maxOcc, (int) $entry['occurrences']);
        }
        foreach ($fpHistoryMap as $entry) {
            $occ = max(1, (int) $entry['occurrences']);
            $fpHistory[] = [
                'normalized_hash' => $entry['normalized_hash'],
                'router_identity_hash' => $entry['router_identity_hash'],
                'asn_path_hash' => $entry['asn_path_hash'],
                'asn_path_label' => $entry['asn_path_label'],
                'first_seen' => $entry['first_seen'],
                'last_seen' => $entry['last_seen'],
                'occurrences' => $occ,
                'avg_rtt_ms' => round($entry['rtt_sum'] / $occ, 1),
                'is_dominant' => $occ === $maxOcc && $occ >= 2,
            ];
        }
        usort($fpHistory, static fn (array $a, array $b): int => $b['occurrences'] <=> $a['occurrences']);

        return [
            'events' => array_reverse($events),
            'real_change_count' => $realChangeCount,
            'transient_ignored_count' => $transientIgnored,
            'expected_ecmp_hops' => $expectedEcmpHops,
            'fingerprint_history' => array_slice($fpHistory, 0, 12),
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $prevHops
     * @param array<int, array<string, mixed>> $currHops
     * @return array<int, array{hop: int, from_host: string, to_host: string}>
     */
    private static function diffHops(array $prevHops, array $currHops): array
    {
        $prevByHop = [];
        foreach ($prevHops as $ph) {
            $prevByHop[(int) ($ph['hop'] ?? 0)] = $ph;
        }
        $currByHop = [];
        foreach ($currHops as $ch) {
            $currByHop[(int) ($ch['hop'] ?? 0)] = $ch;
        }
        $maxH = max(
            $prevByHop !== [] ? max(array_keys($prevByHop)) : 0,
            $currByHop !== [] ? max(array_keys($currByHop)) : 0
        );
        $changed = [];
        for ($hi = 1; $hi <= $maxH; $hi++) {
            $pIp = strtolower(trim((string) ($prevByHop[$hi]['ip'] ?? '')));
            $cIp = strtolower(trim((string) ($currByHop[$hi]['ip'] ?? '')));
            if ($pIp === '' || $cIp === '' || $pIp === '???' || $cIp === '???') {
                continue;
            }
            if ($pIp !== $cIp) {
                $changed[] = [
                    'hop' => $hi,
                    'from_host' => (string) ($prevByHop[$hi]['host'] ?? $pIp),
                    'to_host' => (string) ($currByHop[$hi]['host'] ?? $cIp),
                ];
            }
        }

        return $changed;
    }

    /**
     * @param array<string, mixed> $hop
     */
    private static function extractAsnLabel(array $hop): string
    {
        $asn = trim((string) ($hop['asn'] ?? ''));
        if ($asn !== '') {
            return str_starts_with(strtoupper($asn), 'AS') ? strtoupper($asn) : 'AS'.$asn;
        }
        $owner = (string) ($hop['owner_label'] ?? '');
        if (preg_match('/\b(AS\d{2,10})\b/i', $owner, $m)) {
            return strtoupper($m[1]);
        }
        $kind = strtolower((string) ($hop['kind'] ?? ''));
        if (in_array($kind, ['internal', 'private', 'librenms'], true)) {
            return 'Corporate WAN';
        }

        return '';
    }
}

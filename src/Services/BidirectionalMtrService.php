<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use RuntimeException;

/**
 * Coordinated Bidirectional MTR runner & side-by-side asymmetry analyzer.
 *
 * Runs Forward (Probe A -> Probe B) and Reverse (Probe B -> Probe A) MTR traces
 * and compares both paths to detect:
 *  - Asymmetric routing (diverging intermediate hops)
 *  - Different ISP transit providers / ASNs
 *  - Different hop counts
 *  - Latency asymmetry (e.g. Forward 24 ms vs Reverse 70 ms)
 *  - One-way degradation (forward-only or reverse-only loss/degradation)
 */
final class BidirectionalMtrService
{
    /**
     * Execute coordinated forward & reverse MTR traces between two probes.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function run(
        MtrDataService $service,
        string $sourceVantageId,
        string $remoteVantageId,
        string $triggeredBy,
        array $options = []
    ): array {
        $srcId = trim($sourceVantageId);
        $dstId = trim($remoteVantageId);
        if ($srcId === '' || $dstId === '' || $srcId === $dstId) {
            throw new RuntimeException('Select two distinct probes for Bidirectional MTR.');
        }

        $nodes = $service->meshNodes();
        $byId = [];
        foreach ($nodes as $n) {
            $byId[$n['id']] = $n;
        }
        if (! isset($byId[$srcId], $byId[$dstId])) {
            throw new RuntimeException('Both source and remote probes must be enabled and have a reachable host.');
        }

        $srcNode = $byId[$srcId];
        $dstNode = $byId[$dstId];

        $forward = $service->runMeshPair($srcId, $dstId, $triggeredBy, $options);
        $reverse = $service->runMeshPair($dstId, $srcId, $triggeredBy, $options);
        $comparison = self::compare($forward, $reverse);

        return [
            'ok' => true,
            'source_node' => $srcNode,
            'remote_node' => $dstNode,
            'forward' => $forward,
            'reverse' => $reverse,
            'comparison' => $comparison,
        ];
    }

    /**
     * Compare forward and reverse MTR traces side by side to detect routing & performance asymmetry.
     *
     * @param array<string, mixed> $forwardTrace
     * @param array<string, mixed> $reverseTrace
     * @return array<string, mixed>
     */
    public static function compare(array $forwardTrace, array $reverseTrace): array
    {
        $fwdHops = is_array($forwardTrace['hops'] ?? null) ? $forwardTrace['hops'] : [];
        $revHops = is_array($reverseTrace['hops'] ?? null) ? $reverseTrace['hops'] : [];
        $fwdSum = is_array($forwardTrace['summary'] ?? null) ? $forwardTrace['summary'] : [];
        $revSum = is_array($reverseTrace['summary'] ?? null) ? $reverseTrace['summary'] : [];

        $fwdRtt = round((float) ($fwdSum['avg_rtt'] ?? 0.0), 1);
        $revRtt = round((float) ($revSum['avg_rtt'] ?? 0.0), 1);
        $rttDiff = round(abs($fwdRtt - $revRtt), 1);

        $fwdLoss = round((float) ($fwdSum['end_to_end_loss'] ?? 0.0), 1);
        $revLoss = round((float) ($revSum['end_to_end_loss'] ?? 0.0), 1);

        $fwdStatus = strtolower((string) ($fwdSum['status'] ?? 'healthy'));
        $revStatus = strtolower((string) ($revSum['status'] ?? 'healthy'));

        $fwdCount = count($fwdHops);
        $revCount = count($revHops);
        $hopCountDiff = abs($fwdCount - $revCount);

        // Extract intermediate hop IPs (excluding final destination hop)
        $fwdMidIps = self::extractIntermediateIps($fwdHops);
        $revMidIps = self::extractIntermediateIps($revHops);

        $sharedIps = array_values(array_intersect($fwdMidIps, $revMidIps));
        $fwdOnlyIps = array_values(array_diff($fwdMidIps, $revMidIps));
        $revOnlyIps = array_values(array_diff($revMidIps, $fwdMidIps));
        $unionCount = count(array_unique(array_merge($fwdMidIps, $revMidIps)));
        $symmetryPct = $unionCount > 0 ? round((count($sharedIps) / $unionCount) * 100.0, 1) : 100.0;

        $asymmetricRouting = ($unionCount > 0 && ($fwdOnlyIps !== [] || $revOnlyIps !== [])) || $hopCountDiff >= 2;

        // Extract transit ASNs / ISPs
        $fwdAsns = self::extractAsns($fwdHops);
        $revAsns = self::extractAsns($revHops);
        $fwdAsnKeys = array_keys($fwdAsns);
        $revAsnKeys = array_keys($revAsns);
        $asymmetricAsns = array_values(array_unique(array_merge(
            array_diff($fwdAsnKeys, $revAsnKeys),
            array_diff($revAsnKeys, $fwdAsnKeys)
        )));
        $differentIsps = $asymmetricAsns !== [];

        // One-way degradation classification
        $fwdBad = $fwdStatus !== 'healthy' || $fwdLoss >= 1.0;
        $revBad = $revStatus !== 'healthy' || $revLoss >= 1.0;
        if ($fwdBad && ! $revBad) {
            $degDir = 'forward_only';
        } elseif ($revBad && ! $fwdBad) {
            $degDir = 'reverse_only';
        } elseif ($fwdBad && $revBad) {
            $degDir = 'both';
        } else {
            $degDir = 'none';
        }

        // Build human-readable diagnostic findings
        $findings = [];
        if ($asymmetricRouting) {
            $findings[] = sprintf(
                'Asymmetric forwarding path detected (%.0f%% intermediate hop overlap; %d forward-only, %d reverse-only hop(s)).',
                $symmetryPct,
                count($fwdOnlyIps),
                count($revOnlyIps)
            );
        }
        if ($differentIsps) {
            $findings[] = sprintf(
                'Different ISP transit providers: Forward [%s] vs Reverse [%s].',
                $fwdAsns !== [] ? implode(', ', $fwdAsnKeys) : 'Internal',
                $revAsns !== [] ? implode(', ', $revAsnKeys) : 'Internal'
            );
        }
        if ($hopCountDiff > 0) {
            $findings[] = sprintf('Different hop counts: Forward %d hops vs Reverse %d hops (%d hop difference).', $fwdCount, $revCount, $hopCountDiff);
        }
        if ($rttDiff >= 10.0) {
            $slower = $revRtt > $fwdRtt ? 'Reverse' : 'Forward';
            $findings[] = sprintf('Latency asymmetry: %s path is %.1f ms slower (Forward %.1f ms vs Reverse %.1f ms).', $slower, $rttDiff, $fwdRtt, $revRtt);
        }
        if ($degDir === 'forward_only') {
            $findings[] = sprintf('One-way degradation on FORWARD path only (Forward %.1f%% loss / %s vs Reverse %.1f%% loss / %s).', $fwdLoss, strtoupper($fwdStatus), $revLoss, strtoupper($revStatus));
        } elseif ($degDir === 'reverse_only') {
            $findings[] = sprintf('One-way degradation on REVERSE path only (Reverse %.1f%% loss / %s vs Forward %.1f%% loss / %s).', $revLoss, strtoupper($revStatus), $fwdLoss, strtoupper($fwdStatus));
        } elseif ($degDir === 'both') {
            $findings[] = sprintf('Bidirectional degradation observed in both directions (Forward %.1f%% loss, Reverse %.1f%% loss).', $fwdLoss, $revLoss);
        }

        $summary = $findings !== []
            ? implode(' ', array_slice($findings, 0, 2))
            : sprintf('Symmetric healthy path in both directions (Forward %.1f ms, Reverse %.1f ms, %d hops).', $fwdRtt, $revRtt, $fwdCount);

        return [
            'asymmetric_routing' => $asymmetricRouting,
            'symmetry_pct' => $symmetryPct,
            'different_isps' => $differentIsps,
            'forward_asns' => $fwdAsns,
            'reverse_asns' => $revAsns,
            'asymmetric_asns' => $asymmetricAsns,
            'forward_hop_count' => $fwdCount,
            'reverse_hop_count' => $revCount,
            'hop_count_diff' => $hopCountDiff,
            'forward_rtt_ms' => $fwdRtt,
            'reverse_rtt_ms' => $revRtt,
            'rtt_diff_ms' => $rttDiff,
            'forward_loss_pct' => $fwdLoss,
            'reverse_loss_pct' => $revLoss,
            'forward_status' => $fwdStatus,
            'reverse_status' => $revStatus,
            'degradation_direction' => $degDir,
            'one_way_degradation' => in_array($degDir, ['forward_only', 'reverse_only'], true),
            'shared_hops' => $sharedIps,
            'forward_only_hops' => $fwdOnlyIps,
            'reverse_only_hops' => $revOnlyIps,
            'findings' => $findings,
            'summary' => $summary,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $hops
     * @return array<int, string>
     */
    private static function extractIntermediateIps(array $hops): array
    {
        $n = count($hops);
        $ips = [];
        for ($i = 0; $i < max(0, $n - 1); $i++) {
            $h = $hops[$i];
            if (! is_array($h) || ! empty($h['is_timeout'])) {
                continue;
            }
            $ip = strtolower(trim((string) ($h['ip'] ?? '')));
            if ($ip !== '' && $ip !== '???') {
                $ips[] = $ip;
            }
        }

        return array_values(array_unique($ips));
    }

    /**
     * @param array<int, array<string, mixed>> $hops
     * @return array<string, string>
     */
    private static function extractAsns(array $hops): array
    {
        $out = [];
        foreach ($hops as $h) {
            if (! is_array($h) || ! empty($h['is_timeout'])) {
                continue;
            }
            $asn = trim((string) ($h['asn'] ?? ''));
            $owner = trim((string) ($h['owner_label'] ?? ''));
            if ($asn === '' && preg_match('/\b(AS\d{2,10})\b/i', $owner, $m)) {
                $asn = strtoupper($m[1]);
            }
            if ($asn !== '') {
                $key = str_starts_with(strtoupper($asn), 'AS') ? strtoupper($asn) : 'AS'.$asn;
                $out[$key] = $owner !== '' ? $owner : $key;
            }
        }

        return $out;
    }
}

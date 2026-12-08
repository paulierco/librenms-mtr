<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

/**
 * Pure statistical Adaptive Baseline & Anomaly Detection Engine (no ML/LLM needed).
 *
 * Computes automatic baselines per combination of:
 *   (target, probe/vantage, protocol, port, ip_version, DSCP class, packet_size, time-of-day hour)
 *
 * Detection methods:
 *  - Rolling median & Median Absolute Deviation (MAD)
 *  - Historical P95 & P99 RTT
 *  - Time-of-day (diurnal ±1h UTC) baselines
 *  - Sudden route-length changes (hop count jump/drop)
 *  - Unexpected ASN changes (new transit provider)
 *  - Sustained latency increases (>=3 consecutive elevated samples)
 *  - Persistent packet loss (>=3 consecutive lossy samples)
 */
final class AdaptiveBaselineEngine
{
    /**
     * Build a canonical profile key covering target, probe, protocol, port, IP version, DSCP, and packet size.
     *
     * @param array<string, mixed> $profile
     */
    public static function buildProfileKey(array $profile): string
    {
        $target = strtolower(trim((string) ($profile['target'] ?? '')));
        $vantage = strtolower(trim((string) ($profile['vantage_id'] ?? $profile['vantage'] ?? 'local')));
        $proto = SettingsStore::normalizeProtocol((string) ($profile['protocol'] ?? 'icmp'));
        $port = in_array($proto, ['tcp', 'udp'], true) ? (int) ($profile['port'] ?? 443) : 0;
        $ipVer = strtolower(trim((string) ($profile['ip_version'] ?? 'auto'))) ?: 'auto';
        $tos = (int) ($profile['tos'] ?? 0);
        $psize = isset($profile['packet_size']) && is_numeric($profile['packet_size']) ? (int) $profile['packet_size'] : 64;

        return sprintf('%s|%s|%s:%d|v:%s|dscp:%d|sz:%d', $target, $vantage, $proto, $port, $ipVer, $tos, $psize);
    }

    /**
     * Compute statistical baseline (global + time-of-day) for a specific probe profile.
     *
     * @param array<int, array<string, mixed>> $historySnapshots Historical snapshots (newest or oldest first)
     * @param array<string, mixed> $profile Current trace profile (target, vantage_id, protocol, port, ip_version, tos, packet_size)
     * @param int|null $hourUtc Target hour of day (0-23 UTC); defaults to current UTC hour
     * @return array<string, mixed>
     */
    public static function computeBaseline(array $historySnapshots, array $profile = [], ?int $hourUtc = null): array
    {
        $targetHour = $hourUtc !== null ? (($hourUtc % 24) + 24) % 24 : (int) gmdate('G');
        $wantProfileKey = $profile !== [] ? self::buildProfileKey($profile) : null;

        // Sort newest-first so trailing streaks reflect most recent samples
        $ordered = $historySnapshots;
        usort($ordered, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        $allHealthyRtts = [];
        $todHealthyRtts = [];
        $hopCounts = [];
        $knownAsns = [];
        $hopDeltaSamples = [];
        $recentRtts = [];
        $recentLosses = [];

        foreach ($ordered as $snap) {
            if (! is_array($snap)) {
                continue;
            }
            if ($wantProfileKey !== null && ! self::matchesProfile($snap, $profile)) {
                continue;
            }

            $avgRtt = (float) ($snap['avg_rtt'] ?? ($snap['payload']['summary']['avg_rtt'] ?? 0.0));
            $loss = (float) ($snap['end_to_end_loss'] ?? ($snap['payload']['summary']['end_to_end_loss'] ?? 0.0));
            $createdAt = (string) ($snap['created_at'] ?? ($snap['captured_at'] ?? ''));

            if (count($recentRtts) < 5) {
                $recentRtts[] = $avgRtt;
                $recentLosses[] = $loss;
            }

            $hops = self::extractHops($snap);
            if ($hops !== []) {
                $hopCounts[] = count($hops);
                foreach ($hops as $h) {
                    $hn = (int) ($h['hop'] ?? 0);
                    if ($hn > 0 && empty($h['is_timeout']) && count($hopDeltaSamples[$hn] ?? []) < 15) {
                        $hopDeltaSamples[$hn][] = (float) ($h['delta_ms'] ?? 0.0);
                    }
                    $asn = self::extractAsn($h);
                    if ($asn !== '') {
                        $knownAsns[$asn] = true;
                    }
                }
            }

            if ($loss > 0.0 || $avgRtt <= 0.0) {
                continue;
            }

            $allHealthyRtts[] = $avgRtt;

            $snapHour = self::extractHourUtc($createdAt);
            if ($snapHour !== null && self::hourDistance($snapHour, $targetHour) <= 1) {
                $todHealthyRtts[] = $avgRtt;
            }
        }

        $n = count($allHealthyRtts);
        if ($n < 5) {
            return [
                'profile_key' => $wantProfileKey ?? '',
                'samples' => $n,
                'tod_samples' => count($todHealthyRtts),
                'time_of_day_active' => false,
                'hour_utc' => $targetHour,
                'baseline_rtt_ms' => null,
                'baseline_rtt_stdev' => null,
                'mad_ms' => null,
                'p95_rtt_ms' => null,
                'p99_rtt_ms' => null,
                'band_low_ms' => null,
                'band_high_ms' => null,
                'dynamic_warn_rtt_ms' => null,
                'median_hop_count' => $hopCounts !== [] ? (int) round(self::median($hopCounts)) : null,
                'known_asns' => array_keys($knownAsns),
                'hop_deltas' => [],
                'recent_rtts' => $recentRtts,
                'recent_losses' => $recentLosses,
            ];
        }

        // Prefer time-of-day bucket when >= 4 diurnal samples exist; otherwise use full profile history
        $todActive = count($todHealthyRtts) >= 4;
        $activeSample = $todActive ? $todHealthyRtts : $allHealthyRtts;

        $median = self::median($activeSample);
        $mad = self::mad($activeSample, $median);
        $robustSigma = max(0.5, 1.4826 * $mad);
        $stdev = self::stdev($activeSample);

        $sortedAll = $allHealthyRtts;
        sort($sortedAll);
        $p95 = SnapshotStore::percentile($sortedAll, 95);
        $p99 = SnapshotStore::percentile($sortedAll, 99);

        $bandLow = round(max(0.0, $median - max(3.0, 2.5 * $robustSigma)), 1);
        $bandHigh = round(max($median + max(10.0, 3.5 * $robustSigma), $p95 * 1.15, $median * 1.35), 1);

        $hopBaselines = [];
        foreach ($hopDeltaSamples as $hn => $vals) {
            $hopBaselines[$hn] = round(self::median($vals), 1);
        }

        return [
            'profile_key' => $wantProfileKey ?? '',
            'samples' => $n,
            'tod_samples' => count($todHealthyRtts),
            'time_of_day_active' => $todActive,
            'hour_utc' => $targetHour,
            'baseline_rtt_ms' => round($median, 1),
            'baseline_rtt_stdev' => round($stdev, 2),
            'mad_ms' => round($mad, 2),
            'p95_rtt_ms' => round($p95, 1),
            'p99_rtt_ms' => round($p99, 1),
            'band_low_ms' => $bandLow,
            'band_high_ms' => $bandHigh,
            'dynamic_warn_rtt_ms' => $bandHigh,
            'median_hop_count' => $hopCounts !== [] ? (int) round(self::median($hopCounts)) : null,
            'known_asns' => array_keys($knownAsns),
            'hop_deltas' => $hopBaselines,
            'recent_rtts' => $recentRtts,
            'recent_losses' => $recentLosses,
        ];
    }

    /**
     * Evaluate a current MTR trace against its computed statistical baseline and return detected anomalies.
     *
     * @param array<string, mixed> $trace
     * @param array<string, mixed> $baseline
     * @return array<string, mixed>
     */
    public static function detectAnomalies(array $trace, array $baseline): array
    {
        $anomalies = [];
        $summary = is_array($trace['summary'] ?? null) ? $trace['summary'] : [];
        $hops = is_array($trace['hops'] ?? null) ? $trace['hops'] : [];
        $avgRtt = (float) ($summary['avg_rtt'] ?? 0.0);
        $loss = (float) ($summary['end_to_end_loss'] ?? 0.0);

        $median = isset($baseline['baseline_rtt_ms']) && is_numeric($baseline['baseline_rtt_ms']) ? (float) $baseline['baseline_rtt_ms'] : null;
        $mad = isset($baseline['mad_ms']) && is_numeric($baseline['mad_ms']) ? (float) $baseline['mad_ms'] : null;
        $bandHigh = isset($baseline['band_high_ms']) && is_numeric($baseline['band_high_ms']) ? (float) $baseline['band_high_ms'] : null;
        $p99 = isset($baseline['p99_rtt_ms']) && is_numeric($baseline['p99_rtt_ms']) ? (float) $baseline['p99_rtt_ms'] : null;

        // 1. MAD / P99 Latency Anomaly (and Time-of-Day deviation)
        if ($median !== null && $bandHigh !== null && $avgRtt > $bandHigh) {
            $zScore = ($mad !== null && $mad > 0.1) ? round(0.6745 * ($avgRtt - $median) / $mad, 1) : null;
            $todActive = ! empty($baseline['time_of_day_active']);
            $anomalies[] = [
                'type' => $todActive ? 'time_of_day_deviation' : 'mad_latency_anomaly',
                'severity' => ($p99 !== null && $avgRtt > $p99 * 1.2) ? 'critical' : 'warning',
                'title' => $todActive ? 'Time-of-day latency deviation' : 'Statistical latency anomaly (MAD/P95)',
                'detail' => sprintf(
                    'Observed %.1f ms exceeds adaptive %s upper band %.1f ms (median %.1f ms, P99 %.1f ms%s).',
                    $avgRtt,
                    $todActive ? sprintf('%02d:00 UTC', (int) ($baseline['hour_utc'] ?? 0)) : 'profile',
                    $bandHigh,
                    $median,
                    $p99 ?? $bandHigh,
                    $zScore !== null ? ", modified Z={$zScore}" : ''
                ),
            ];
        }

        // 2. Sustained Latency Increase (>=3 consecutive samples above expected upper band)
        if ($bandHigh !== null && $avgRtt > $bandHigh) {
            $recentRtts = (array) ($baseline['recent_rtts'] ?? []);
            $streak = 1;
            foreach ($recentRtts as $r) {
                if ((float) $r > $bandHigh) {
                    $streak++;
                } else {
                    break;
                }
            }
            if ($streak >= 3) {
                $anomalies[] = [
                    'type' => 'sustained_latency_increase',
                    'severity' => 'critical',
                    'title' => 'Sustained latency increase',
                    'detail' => sprintf('Latency has remained above the %.1f ms adaptive baseline for %d consecutive measurements.', $bandHigh, $streak),
                ];
            }
        }

        // 3. Persistent Packet Loss (>=3 consecutive samples with >=1% end-to-end loss)
        if ($loss >= 1.0) {
            $recentLosses = (array) ($baseline['recent_losses'] ?? []);
            $lossStreak = 1;
            foreach ($recentLosses as $rl) {
                if ((float) $rl >= 1.0) {
                    $lossStreak++;
                } else {
                    break;
                }
            }
            if ($lossStreak >= 3) {
                $anomalies[] = [
                    'type' => 'persistent_packet_loss',
                    'severity' => 'critical',
                    'title' => 'Persistent packet loss',
                    'detail' => sprintf('End-to-end packet loss (>=1%%) has persisted across %d consecutive measurements (current: %.1f%%).', $lossStreak, $loss),
                ];
            }
        }

        // 4. Sudden Route-Length Change (|hop_count - median_hop_count| >= 3)
        $medianHops = isset($baseline['median_hop_count']) && is_numeric($baseline['median_hop_count']) ? (int) $baseline['median_hop_count'] : null;
        $curHops = count($hops);
        if ($medianHops !== null && $medianHops > 0 && $curHops > 0 && abs($curHops - $medianHops) >= 3) {
            $diff = $curHops - $medianHops;
            $anomalies[] = [
                'type' => 'route_length_change',
                'severity' => 'warning',
                'title' => 'Sudden route-length change',
                'detail' => sprintf('Hop count changed from baseline %d to %d (%+d hops).', $medianHops, $curHops, $diff),
            ];
        }

        // 5. Unexpected ASN Change (new ASN not seen in historical profile)
        $knownAsns = array_flip((array) ($baseline['known_asns'] ?? []));
        if ($knownAsns !== []) {
            $newAsns = [];
            foreach ($hops as $h) {
                $asn = self::extractAsn($h);
                if ($asn !== '' && ! isset($knownAsns[$asn])) {
                    $newAsns[$asn] = (string) ($h['owner_label'] ?? $asn);
                }
            }
            if ($newAsns !== []) {
                $anomalies[] = [
                    'type' => 'unexpected_asn_change',
                    'severity' => 'warning',
                    'title' => 'Unexpected ASN / transit change',
                    'detail' => 'New transit ASN(s) not present in historical baseline: '.implode(', ', array_values($newAsns)).'.',
                ];
            }
        }

        return [
            'profile_key' => (string) ($baseline['profile_key'] ?? ''),
            'samples' => (int) ($baseline['samples'] ?? 0),
            'time_of_day_active' => ! empty($baseline['time_of_day_active']),
            'expected_rtt_ms' => $median,
            'mad_ms' => $mad,
            'p95_rtt_ms' => $baseline['p95_rtt_ms'] ?? null,
            'p99_rtt_ms' => $p99,
            'band_low_ms' => $baseline['band_low_ms'] ?? null,
            'band_high_ms' => $bandHigh,
            'median_hop_count' => $medianHops,
            'anomaly_count' => count($anomalies),
            'anomalies' => $anomalies,
        ];
    }

    /**
     * Build a rolling Adaptive Latency Baseline time-series (Observed RTT vs Expected RTT + MAD band)
     * for SVG visualization.
     *
     * @param array<int, array<string, mixed>> $snapshots Chronological or reverse-chronological snapshots
     * @return array<int, array{timestamp: string, observed_rtt: float, expected_rtt: float, band_low: float, band_high: float, loss: float, is_anomaly: bool}>
     */
    public static function buildAdaptiveSeries(array $snapshots, int $windowSize = 10): array
    {
        $ordered = $snapshots;
        usort($ordered, static fn (array $a, array $b): int => strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? '')));

        $series = [];
        $rollingWindow = [];

        foreach ($ordered as $snap) {
            if (! is_array($snap)) {
                continue;
            }
            $obs = round((float) ($snap['avg_rtt'] ?? 0.0), 1);
            $loss = round((float) ($snap['end_to_end_loss'] ?? 0.0), 1);
            $ts = (string) ($snap['created_at'] ?? '');

            if ($rollingWindow !== []) {
                $exp = round(self::median($rollingWindow), 1);
                $mad = self::mad($rollingWindow, $exp);
                $sigma = max(1.0, 1.4826 * $mad);
                $bLow = round(max(0.0, $exp - max(3.0, 2.5 * $sigma)), 1);
                $bHigh = round(max($exp + max(8.0, 3.0 * $sigma), $exp * 1.30), 1);
            } else {
                $exp = $obs;
                $bLow = round(max(0.0, $obs * 0.8), 1);
                $bHigh = round(max($obs + 8.0, $obs * 1.3), 1);
            }

            $isAnom = (count($rollingWindow) >= 3 && $obs > $bHigh) || $loss >= 1.0;

            $series[] = [
                'timestamp' => $ts,
                'observed_rtt' => $obs,
                'expected_rtt' => $exp,
                'band_low' => $bLow,
                'band_high' => $bHigh,
                'loss' => $loss,
                'is_anomaly' => $isAnom,
            ];

            // Only feed healthy non-extreme samples into the rolling baseline so anomalies don't poison the baseline
            if ($loss <= 0.0 && $obs > 0.0 && (count($rollingWindow) < 3 || $obs <= $bHigh * 1.5)) {
                $rollingWindow[] = $obs;
                if (count($rollingWindow) > $windowSize) {
                    array_shift($rollingWindow);
                }
            }
        }

        return array_slice($series, -30);
    }

    /**
     * @param array<int, float|int> $values
     */
    public static function median(array $values): float
    {
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        $sorted = array_map('floatval', $values);
        sort($sorted);
        $mid = intdiv($n, 2);
        if ($n % 2 === 1) {
            return $sorted[$mid];
        }

        return ($sorted[$mid - 1] + $sorted[$mid]) / 2.0;
    }

    /**
     * Median Absolute Deviation: median(|x_i - median(x)|).
     *
     * @param array<int, float|int> $values
     */
    public static function mad(array $values, ?float $med = null): float
    {
        if ($values === []) {
            return 0.0;
        }
        $m = $med ?? self::median($values);
        $devs = [];
        foreach ($values as $v) {
            $devs[] = abs(((float) $v) - $m);
        }

        return self::median($devs);
    }

    /**
     * @param array<int, float|int> $values
     */
    private static function stdev(array $values): float
    {
        $n = count($values);
        if ($n === 0) {
            return 0.0;
        }
        $mean = array_sum($values) / $n;
        $var = 0.0;
        foreach ($values as $v) {
            $var += (((float) $v) - $mean) ** 2;
        }

        return sqrt($var / $n);
    }

    /**
     * @param array<string, mixed> $snap
     * @param array<string, mixed> $profile
     */
    private static function matchesProfile(array $snap, array $profile): bool
    {
        if (! empty($profile['vantage_id']) && (string) ($snap['vantage_id'] ?? 'local') !== (string) $profile['vantage_id']) {
            return false;
        }
        if (! empty($profile['protocol'])) {
            $snapProto = strtolower((string) ($snap['protocol'] ?? ($snap['payload']['protocol'] ?? 'icmp')));
            if ($snapProto !== strtolower((string) $profile['protocol'])) {
                return false;
            }
        }
        if (! empty($profile['port']) && in_array(strtolower((string) ($profile['protocol'] ?? 'icmp')), ['tcp', 'udp'], true)) {
            $snapPort = (int) ($snap['port'] ?? ($snap['payload']['port'] ?? 0));
            if ($snapPort > 0 && $snapPort !== (int) $profile['port']) {
                return false;
            }
        }
        if (isset($profile['tos']) && is_numeric($profile['tos'])) {
            $snapTos = isset($snap['payload']['tos']) ? (int) $snap['payload']['tos'] : (isset($snap['tos']) ? (int) $snap['tos'] : 0);
            if ($snapTos !== (int) $profile['tos']) {
                return false;
            }
        }
        if (isset($profile['packet_size']) && is_numeric($profile['packet_size'])) {
            $snapSz = isset($snap['payload']['packet_size']) && is_numeric($snap['payload']['packet_size'])
                ? (int) $snap['payload']['packet_size']
                : (isset($snap['packet_size']) && is_numeric($snap['packet_size']) ? (int) $snap['packet_size'] : 64);
            if ($snapSz !== (int) $profile['packet_size']) {
                return false;
            }
        }
        if (! empty($profile['ip_version']) && strtolower((string) $profile['ip_version']) !== 'auto') {
            $snapVer = strtolower((string) ($snap['payload']['ip_version'] ?? ($snap['ip_version'] ?? 'auto')));
            if ($snapVer !== 'auto' && $snapVer !== strtolower((string) $profile['ip_version'])) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $snap
     * @return array<int, array<string, mixed>>
     */
    private static function extractHops(array $snap): array
    {
        if (isset($snap['payload']['hops']) && is_array($snap['payload']['hops'])) {
            return $snap['payload']['hops'];
        }
        if (isset($snap['hops']) && is_array($snap['hops'])) {
            return $snap['hops'];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $hop
     */
    private static function extractAsn(array $hop): string
    {
        $asn = trim((string) ($hop['asn'] ?? ''));
        if ($asn !== '') {
            return str_starts_with(strtoupper($asn), 'AS') ? strtoupper($asn) : 'AS'.$asn;
        }
        $owner = (string) ($hop['owner_label'] ?? '');
        if (preg_match('/\b(AS\d{2,10})\b/i', $owner, $m)) {
            return strtoupper($m[1]);
        }

        return '';
    }

    private static function extractHourUtc(string $timestamp): ?int
    {
        $ts = strtotime($timestamp);
        if ($ts === false) {
            return null;
        }

        return (int) gmdate('G', $ts);
    }

    private static function hourDistance(int $a, int $b): int
    {
        $diff = abs($a - $b);

        return min($diff, 24 - $diff);
    }
}

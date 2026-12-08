<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Analysis;

/**
 * Deterministic latency and path-specific spike analyzer.
 *
 * Replaces static 25 ms hop latency spike thresholds with path-specific
 * historical baselines whenever historical telemetry is available.
 */
final class LatencyAnalyzer
{
    public const DEFAULT_SPIKE_THRESHOLD_MS = 25.0;

    /**
     * Compute a path-specific hop latency spike threshold from historical baseline stats.
     *
     * @param array<string, mixed>|null $historicalBaseline
     */
    public static function spikeThresholdMs(?array $historicalBaseline = null, ?float $explicitWarnRttMs = null): float
    {
        if ($historicalBaseline !== null) {
            $median = isset($historicalBaseline['median_rtt']) && is_numeric($historicalBaseline['median_rtt'])
                ? (float) $historicalBaseline['median_rtt']
                : 0.0;
            $p95 = isset($historicalBaseline['p95_rtt']) && is_numeric($historicalBaseline['p95_rtt'])
                ? (float) $historicalBaseline['p95_rtt']
                : 0.0;
            $mad = isset($historicalBaseline['mad_rtt']) && is_numeric($historicalBaseline['mad_rtt'])
                ? (float) $historicalBaseline['mad_rtt']
                : 0.0;

            if ($median > 0.0) {
                // Path-specific dynamic threshold: max(15ms, 3*MAD, 35% of baseline median)
                $dynamic = max(15.0, $mad * 3.5, $median * 0.35);
                if ($p95 > $median) {
                    $dynamic = max($dynamic, ($p95 - $median) * 1.25);
                }

                return round($dynamic, 2);
            }
        }

        if ($explicitWarnRttMs !== null && $explicitWarnRttMs > 0.0) {
            return round(max(15.0, $explicitWarnRttMs * 0.25), 2);
        }

        return self::DEFAULT_SPIKE_THRESHOLD_MS;
    }

    /**
     * Identify hops with abnormal RTT jumps using the path-specific threshold.
     *
     * @param array<int, array<string, mixed>> $hops
     * @param array<string, mixed>|null $historicalBaseline
     * @return array{
     *   threshold_ms: float,
     *   spike_hops: array<int, array{hop: int, ip: string, delta_ms: float, avg_ms: float}>,
     *   max_delta_ms: float
     * }
     */
    public static function detectSpikes(array $hops, ?array $historicalBaseline = null, ?float $explicitWarnRttMs = null): array
    {
        $threshold = self::spikeThresholdMs($historicalBaseline, $explicitWarnRttMs);
        $spikes = [];
        $maxDelta = 0.0;

        foreach ($hops as $h) {
            if (! empty($h['is_timeout']) || (array_key_exists('metrics_available', $h) && ! $h['metrics_available'])) {
                continue;
            }
            $delta = (float) ($h['delta_ms'] ?? 0.0);
            if ($delta > $maxDelta) {
                $maxDelta = $delta;
            }
            if ($delta >= $threshold) {
                $spikes[] = [
                    'hop' => (int) ($h['hop'] ?? 0),
                    'ip' => (string) ($h['ip'] ?? ''),
                    'delta_ms' => round($delta, 2),
                    'avg_ms' => round((float) ($h['avg'] ?? 0.0), 2),
                ];
            }
        }

        return [
            'threshold_ms' => $threshold,
            'spike_hops' => $spikes,
            'max_delta_ms' => round($maxDelta, 2),
        ];
    }
}

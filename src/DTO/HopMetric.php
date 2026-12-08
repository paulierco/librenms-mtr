<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\DTO;

/**
 * Typed Data Transfer Object for a single MTR hop measurement.
 * Explicitly distinguishes unavailable/missing measurements (null) from 0.0.
 */
final readonly class HopMetric
{
    /**
     * @param array<int, string> $mplsLabels
     * @param array<int, string> $ecmpIps
     */
    public function __construct(
        public int $hop,
        public string $host,
        public string $ip,
        public ?float $lossPct,
        public int $sent,
        public ?float $lastMs,
        public ?float $avgMs,
        public ?float $bestMs,
        public ?float $worstMs,
        public ?float $stdevMs,
        public float $deltaMs,
        public bool $isTimeout,
        public bool $metricsAvailable,
        public bool $isEcmp = false,
        public array $ecmpIps = [],
        public array $mplsLabels = [],
        public bool $isRoutingLoop = false,
    ) {
    }

    /**
     * Convert to the canonical associative array used by views, JSON snapshots, and API v1.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $row = [
            'hop' => $this->hop,
            'host' => $this->host,
            'ip' => $this->ip,
            'loss' => $this->lossPct ?? 100.0,
            'loss_pct' => $this->lossPct,
            'snt' => $this->sent,
            'last' => $this->lastMs ?? 0.0,
            'last_ms' => $this->lastMs,
            'avg' => $this->avgMs ?? 0.0,
            'avg_ms' => $this->avgMs,
            'best' => $this->bestMs ?? 0.0,
            'best_ms' => $this->bestMs,
            'wrst' => $this->worstMs ?? 0.0,
            'wrst_ms' => $this->worstMs,
            'stdev' => $this->stdevMs ?? 0.0,
            'stdev_ms' => $this->stdevMs,
            'delta_ms' => $this->deltaMs,
            'is_timeout' => $this->isTimeout,
            'metrics_available' => $this->metricsAvailable,
            'is_ecmp' => $this->isEcmp,
        ];
        if ($this->ecmpIps !== []) {
            $row['ecmp_ips'] = $this->ecmpIps;
        }
        if ($this->mplsLabels !== []) {
            $row['mpls_labels'] = $this->mplsLabels;
        }
        if ($this->isRoutingLoop) {
            $row['is_routing_loop'] = true;
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function fromArray(array $row): self
    {
        $metricsAvailable = array_key_exists('metrics_available', $row)
            ? (bool) $row['metrics_available']
            : empty($row['is_timeout']);

        return new self(
            hop: (int) ($row['hop'] ?? 0),
            host: (string) ($row['host'] ?? '???'),
            ip: (string) ($row['ip'] ?? ''),
            lossPct: isset($row['loss_pct']) ? (float) $row['loss_pct'] : (isset($row['loss']) ? (float) $row['loss'] : null),
            sent: (int) ($row['snt'] ?? 0),
            lastMs: isset($row['last_ms']) ? (float) $row['last_ms'] : ($metricsAvailable && isset($row['last']) ? (float) $row['last'] : null),
            avgMs: isset($row['avg_ms']) ? (float) $row['avg_ms'] : ($metricsAvailable && isset($row['avg']) ? (float) $row['avg'] : null),
            bestMs: isset($row['best_ms']) ? (float) $row['best_ms'] : ($metricsAvailable && isset($row['best']) ? (float) $row['best'] : null),
            worstMs: isset($row['wrst_ms']) ? (float) $row['wrst_ms'] : ($metricsAvailable && isset($row['wrst']) ? (float) $row['wrst'] : null),
            stdevMs: isset($row['stdev_ms']) ? (float) $row['stdev_ms'] : ($metricsAvailable && isset($row['stdev']) ? (float) $row['stdev'] : null),
            deltaMs: (float) ($row['delta_ms'] ?? 0.0),
            isTimeout: ! empty($row['is_timeout']),
            metricsAvailable: $metricsAvailable,
            isEcmp: ! empty($row['is_ecmp']),
            ecmpIps: is_array($row['ecmp_ips'] ?? null) ? array_values(array_map('strval', $row['ecmp_ips'])) : [],
            mplsLabels: is_array($row['mpls_labels'] ?? null) ? array_values(array_map('strval', $row['mpls_labels'])) : [],
            isRoutingLoop: ! empty($row['is_routing_loop']),
        );
    }
}

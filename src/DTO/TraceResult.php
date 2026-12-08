<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\DTO;

/**
 * Typed Data Transfer Object for a completed MTR trace result.
 */
final readonly class TraceResult
{
    /**
     * @param array<int, HopMetric> $hops
     * @param array<string, mixed> $summary
     */
    public function __construct(
        public bool $ok,
        public string $target,
        public string $vantageId,
        public string $vantageName,
        public string $protocol,
        public ?int $port,
        public ?int $packetSize,
        public string $ipVersion,
        public int $tos,
        public string $dscpLabel,
        public int $count,
        public int $maxHops,
        public bool $resolveDns,
        public int $durationMs,
        public string $sourceHost,
        public string $pathHash,
        public array $hops,
        public array $summary,
        public string $capturedAt,
        public ?string $error = null,
        public ?string $errorCode = null,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [
            'ok' => $this->ok,
            'target' => $this->target,
            'vantage_id' => $this->vantageId,
            'vantage_name' => $this->vantageName,
            'protocol' => $this->protocol,
            'port' => $this->port,
            'packet_size' => $this->packetSize,
            'ip_version' => $this->ipVersion,
            'tos' => $this->tos,
            'dscp_label' => $this->dscpLabel,
            'count' => $this->count,
            'max_hops' => $this->maxHops,
            'resolve_dns' => $this->resolveDns,
            'duration_ms' => $this->durationMs,
            'source_host' => $this->sourceHost,
            'path_hash' => $this->pathHash,
            'hops' => array_map(static fn (HopMetric $h): array => $h->toArray(), $this->hops),
            'summary' => $this->summary,
            'captured_at' => $this->capturedAt,
        ];
        if ($this->error !== null) {
            $out['error'] = $this->error;
        }
        if ($this->errorCode !== null) {
            $out['error_code'] = $this->errorCode;
        }

        return $out;
    }

    /**
     * @param array<string, mixed> $arr
     */
    public static function fromArray(array $arr): self
    {
        $hops = [];
        foreach ((array) ($arr['hops'] ?? []) as $h) {
            if (is_array($h)) {
                $hops[] = HopMetric::fromArray($h);
            }
        }

        return new self(
            ok: ! empty($arr['ok']),
            target: (string) ($arr['target'] ?? ''),
            vantageId: (string) ($arr['vantage_id'] ?? 'local'),
            vantageName: (string) ($arr['vantage_name'] ?? 'local'),
            protocol: (string) ($arr['protocol'] ?? 'icmp'),
            port: isset($arr['port']) && is_numeric($arr['port']) ? (int) $arr['port'] : null,
            packetSize: isset($arr['packet_size']) && is_numeric($arr['packet_size']) ? (int) $arr['packet_size'] : null,
            ipVersion: (string) ($arr['ip_version'] ?? 'auto'),
            tos: (int) ($arr['tos'] ?? 0),
            dscpLabel: (string) ($arr['dscp_label'] ?? 'BE (CS0)'),
            count: (int) ($arr['count'] ?? 10),
            maxHops: (int) ($arr['max_hops'] ?? 30),
            resolveDns: (bool) ($arr['resolve_dns'] ?? true),
            durationMs: (int) ($arr['duration_ms'] ?? 0),
            sourceHost: (string) ($arr['source_host'] ?? ''),
            pathHash: (string) ($arr['path_hash'] ?? ''),
            hops: $hops,
            summary: is_array($arr['summary'] ?? null) ? $arr['summary'] : [],
            capturedAt: (string) ($arr['captured_at'] ?? gmdate('c')),
            error: isset($arr['error']) ? (string) $arr['error'] : null,
            errorCode: isset($arr['error_code']) ? (string) $arr['error_code'] : null,
        );
    }
}

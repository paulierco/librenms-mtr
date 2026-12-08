<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Analysis;

use LibreNMS\Plugins\Mtr\Contracts\ErrorCode;
use LibreNMS\Plugins\Mtr\Contracts\MtrException;
use LibreNMS\Plugins\Mtr\DTO\HopMetric;

/**
 * Strict, resilient parser for `mtr --json` output.
 *
 * Improvements over naive array casting:
 *  - Enforces maximum payload size to guard against memory exhaustion
 *  - Rejects incomplete/truncated JSON with structured ErrorCode::PARSE_FAILED
 *  - Distinguishes missing/non-numeric measurements (null, metrics_available=false) from 0.0
 *  - Extracts MPLS label stacks (e.g. "MPLS: L=24001 E=0 S=1 T=1") and IPv6 addresses
 *  - Merges multi-host ECMP entries sharing the same hop number into ecmp_ips
 *  - Detects Layer 3 routing loops (same router IP repeating across hops)
 */
final class MtrOutputParser
{
    public const MAX_JSON_BYTES = 2097152; // 2 MiB

    /**
     * @return array{src: string, dst: string, hops: array<int, array<string, mixed>>, has_routing_loop: bool, loop_ips: array<int, string>, mpls_detected: bool}
     */
    public static function parseJson(string $rawJson): array
    {
        if (strlen($rawJson) > self::MAX_JSON_BYTES) {
            throw new MtrException(
                ErrorCode::OUTPUT_TRUNCATED,
                'MTR output exceeded maximum allowed size ('.self::MAX_JSON_BYTES.' bytes).'
            );
        }

        $trimmed = trim($rawJson);
        if ($trimmed === '') {
            throw new MtrException(ErrorCode::PARSE_FAILED, 'Empty MTR JSON output.');
        }

        $decoded = json_decode($trimmed, true);
        if (json_last_error() !== JSON_ERROR_NONE || ! is_array($decoded)) {
            throw new MtrException(
                ErrorCode::PARSE_FAILED,
                'Incomplete or invalid MTR JSON output: '.json_last_error_msg()
            );
        }

        if (! isset($decoded['report']['hubs']) || ! is_array($decoded['report']['hubs'])) {
            throw new MtrException(
                ErrorCode::PARSE_FAILED,
                'Failed to parse MTR JSON output (missing report.hubs; ensure mtr >= 0.92 with --json support).'
            );
        }

        $mtrMeta = is_array($decoded['report']['mtr'] ?? null) ? $decoded['report']['mtr'] : [];
        $hubs = $decoded['report']['hubs'];

        // Group hubs by hop number to capture ECMP multi-IP rows cleanly
        $grouped = [];
        foreach ($hubs as $index => $hub) {
            if (! is_array($hub)) {
                continue;
            }
            $hopNum = isset($hub['count']) && is_numeric($hub['count']) ? (int) $hub['count'] : ($index + 1);
            if ($hopNum <= 0) {
                continue;
            }
            $grouped[$hopNum][] = $hub;
        }
        ksort($grouped, SORT_NUMERIC);

        $hops = [];
        $prevAvg = 0.0;
        $seenIps = [];
        $loopIps = [];
        $mplsDetected = false;

        foreach ($grouped as $hopNum => $entries) {
            $primary = $entries[0];
            $rawHost = trim((string) ($primary['host'] ?? '???'));
            [$host, $ip] = self::splitHostAndIp($rawHost);

            $ecmpIps = [];
            if ($ip !== '') {
                $ecmpIps[] = $ip;
            }
            for ($i = 1, $n = count($entries); $i < $n; $i++) {
                $altRaw = trim((string) ($entries[$i]['host'] ?? ''));
                [, $altIp] = self::splitHostAndIp($altRaw);
                if ($altIp !== '' && ! in_array($altIp, $ecmpIps, true)) {
                    $ecmpIps[] = $altIp;
                }
            }
            // Also check explicit mtr JSON `ecmp` / `ips` arrays if provided by newer mtr or probes
            if (is_array($primary['ecmp_ips'] ?? null)) {
                foreach ($primary['ecmp_ips'] as $eip) {
                    $s = trim((string) $eip);
                    if ($s !== '' && ! in_array($s, $ecmpIps, true)) {
                        $ecmpIps[] = $s;
                    }
                }
            }
            $isEcmp = count($ecmpIps) > 1;

            // Extract MPLS label extensions if present in `mpls`, `MPLS`, or `extensions`
            $mplsLabels = self::extractMplsLabels($primary);
            if ($mplsLabels !== []) {
                $mplsDetected = true;
            }

            $lossPct = self::parseOptionalFloat($primary['Loss%'] ?? null, 1, 0.0, 100.0);
            $snt = isset($primary['Snt']) && is_numeric($primary['Snt']) ? max(0, (int) $primary['Snt']) : 0;
            $lastMs = self::parseOptionalFloat($primary['Last'] ?? null, 2, 0.0, 600000.0);
            $avgMs = self::parseOptionalFloat($primary['Avg'] ?? null, 2, 0.0, 600000.0);
            $bestMs = self::parseOptionalFloat($primary['Best'] ?? null, 2, 0.0, 600000.0);
            $wrstMs = self::parseOptionalFloat($primary['Wrst'] ?? null, 2, 0.0, 600000.0);
            $stdevMs = self::parseOptionalFloat($primary['StDev'] ?? null, 2, 0.0, 600000.0);

            $isTimeout = ($rawHost === '???' || $rawHost === '' || ($lossPct !== null && $lossPct >= 100.0 && ($avgMs === null || $avgMs <= 0.0)));
            $metricsAvailable = ! $isTimeout && $avgMs !== null && $lossPct !== null;

            $delta = ($metricsAvailable && $avgMs !== null)
                ? round(max(0.0, $avgMs - $prevAvg), 2)
                : 0.0;
            if ($metricsAvailable && $avgMs !== null && $avgMs > 0.0) {
                $prevAvg = $avgMs;
            }

            $isLoop = false;
            if ($ip !== '' && ! $isTimeout) {
                if (isset($seenIps[$ip])) {
                    $isLoop = true;
                    $loopIps[$ip] = true;
                }
                $seenIps[$ip] = $hopNum;
            }

            $dto = new HopMetric(
                hop: $hopNum,
                host: $host,
                ip: $ip,
                lossPct: $lossPct,
                sent: $snt,
                lastMs: $lastMs,
                avgMs: $avgMs,
                bestMs: $bestMs,
                worstMs: $wrstMs,
                stdevMs: $stdevMs,
                deltaMs: $delta,
                isTimeout: $isTimeout,
                metricsAvailable: $metricsAvailable,
                isEcmp: $isEcmp,
                ecmpIps: $isEcmp ? $ecmpIps : [],
                mplsLabels: $mplsLabels,
                isRoutingLoop: $isLoop,
            );

            $hops[] = $dto->toArray();
        }

        return [
            'src' => (string) ($mtrMeta['src'] ?? ''),
            'dst' => (string) ($mtrMeta['dst'] ?? ''),
            'resolved_target' => isset($decoded['resolved_target']) && is_string($decoded['resolved_target'])
                ? trim($decoded['resolved_target'])
                : (isset($mtrMeta['resolved_target']) && is_string($mtrMeta['resolved_target']) ? trim($mtrMeta['resolved_target']) : null),
            'hops' => $hops,
            'has_routing_loop' => $loopIps !== [],
            'loop_ips' => array_values(array_keys($loopIps)),
            'mpls_detected' => $mplsDetected,
        ];
    }

    /**
     * Parse an optional numeric field; returns null for missing, empty, NaN, INF, or non-numeric strings
     * instead of silently defaulting to 0.0.
     */
    public static function parseOptionalFloat(mixed $value, int $precision = 2, ?float $min = null, ?float $max = null): ?float
    {
        if ($value === null || $value === '' || is_bool($value) || is_array($value)) {
            return null;
        }
        if (! is_numeric($value)) {
            return null;
        }
        $f = (float) $value;
        if (! is_finite($f)) {
            return null;
        }
        if ($min !== null && $f < $min) {
            return null;
        }
        if ($max !== null && $f > $max) {
            return null;
        }

        return round($f, $precision);
    }

    /**
     * Split `mtr -b` host format `"edge1.corp.net (10.10.0.1)"`, IPv6 `"dns.google (2001:4860:4860::8888)"`,
     * or plain IP `"10.10.0.1"`.
     *
     * @return array{0: string, 1: string}
     */
    public static function splitHostAndIp(string $raw): array
    {
        if ($raw === '' || $raw === '???') {
            return ['???', ''];
        }
        if (preg_match('/^(.+?)\s+\(([0-9a-fA-F:.]+)\)$/', $raw, $m)) {
            return [trim($m[1]), trim($m[2])];
        }
        if (filter_var($raw, FILTER_VALIDATE_IP) !== false) {
            return [$raw, $raw];
        }

        return [$raw, ''];
    }

    /**
     * @param array<string, mixed> $hub
     * @return array<int, string>
     */
    private static function extractMplsLabels(array $hub): array
    {
        $labels = [];
        foreach (['mpls', 'MPLS', 'extensions'] as $key) {
            if (! isset($hub[$key])) {
                continue;
            }
            $val = $hub[$key];
            if (is_string($val) && trim($val) !== '') {
                $labels[] = trim($val);
            } elseif (is_array($val)) {
                foreach ($val as $item) {
                    if (is_string($item) && trim($item) !== '') {
                        $labels[] = trim($item);
                    } elseif (is_array($item) && isset($item['label'])) {
                        $labels[] = sprintf(
                            'L=%s E=%s S=%s T=%s',
                            (string) ($item['label'] ?? ''),
                            (string) ($item['exp'] ?? '0'),
                            (string) ($item['s'] ?? '1'),
                            (string) ($item['ttl'] ?? '1')
                        );
                    }
                }
            }
        }

        return array_values(array_unique($labels));
    }
}

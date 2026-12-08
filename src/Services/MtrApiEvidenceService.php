<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

/**
 * Deterministic evidence collection & aggregation helpers for the versioned
 * REST API v1 and on-premises MCP server.
 *
 * Ensures that all fault detection, ISP/ASN health scoring, affected-device
 * filtering, and baseline comparisons are computed deterministically before
 * any LLM interprets or summarizes the evidence.
 */
final class MtrApiEvidenceService
{
    /**
     * Aggregate ISP / ASN transit performance across recent hydrated snapshots.
     *
     * @param array<int, array<string, mixed>> $snapshots Hydrated snapshots (with payload.hops)
     * @param array<int, string> $deviceLocations Optional map of device_id => location name
     * @param string|null $asnFilter Optional ASN filter (e.g. "AS3320" or "3320")
     * @param string|null $ispFilter Optional case-insensitive ISP/owner substring filter
     * @return array{
     *   summary: array<string, mixed>,
     *   providers: array<int, array<string, mixed>>
     * }
     */
    public static function buildProviderHealth(
        array $snapshots,
        array $deviceLocations = [],
        ?string $asnFilter = null,
        ?string $ispFilter = null
    ): array {
        $normAsnFilter = self::normalizeAsn($asnFilter ?? '');
        $normIspFilter = strtolower(trim((string) ($ispFilter ?? '')));

        $providers = [];

        foreach ($snapshots as $snap) {
            if (! is_array($snap)) {
                continue;
            }
            $hops = self::extractHops($snap);
            if ($hops === []) {
                continue;
            }

            $status = strtolower((string) ($snap['status'] ?? 'healthy'));
            $isUnhealthy = in_array($status, ['degraded', 'unreachable', 'warning'], true);
            $avgRtt = (float) ($snap['avg_rtt'] ?? ($snap['payload']['summary']['avg_rtt'] ?? 0.0));
            $loss = (float) ($snap['end_to_end_loss'] ?? ($snap['payload']['summary']['end_to_end_loss'] ?? 0.0));
            $devId = isset($snap['device_id']) && is_numeric($snap['device_id']) ? (int) $snap['device_id'] : null;
            $site = ($devId !== null && isset($deviceLocations[$devId])) ? $deviceLocations[$devId] : '';
            $pathLabel = trim((string) ($snap['device_hostname'] ?? '')) !== ''
                ? (string) $snap['device_hostname']
                : (string) ($snap['target'] ?? 'unknown');

            // Deduplicate ASNs per snapshot so one multi-hop transit provider counts once per path
            $seenInSnap = [];
            foreach ($hops as $h) {
                $asn = self::normalizeAsn((string) ($h['asn'] ?? ($h['as'] ?? '')));
                if ($asn === '') {
                    continue;
                }
                if (isset($seenInSnap[$asn])) {
                    continue;
                }
                $seenInSnap[$asn] = true;

                $owner = trim((string) ($h['owner_label'] ?? ($h['isp'] ?? ($h['org'] ?? ''))));
                if ($normAsnFilter !== '' && $asn !== $normAsnFilter) {
                    continue;
                }
                if ($normIspFilter !== '' && ! str_contains(strtolower($owner.' '.$asn), $normIspFilter)) {
                    continue;
                }

                if (! isset($providers[$asn])) {
                    $providers[$asn] = [
                        'asn' => $asn,
                        'isp' => $owner !== '' ? $owner : $asn,
                        'total_paths' => 0,
                        'healthy_paths' => 0,
                        'warning_paths' => 0,
                        'degraded_paths' => 0,
                        'unreachable_paths' => 0,
                        'rtts' => [],
                        'losses' => [],
                        'sites' => [],
                        'affected_sites' => [],
                        'affected_devices' => [],
                        'worst_paths' => [],
                    ];
                } elseif ($providers[$asn]['isp'] === $asn && $owner !== '') {
                    $providers[$asn]['isp'] = $owner;
                }

                $p = &$providers[$asn];
                $p['total_paths']++;
                if ($status === 'unreachable') {
                    $p['unreachable_paths']++;
                } elseif ($status === 'degraded') {
                    $p['degraded_paths']++;
                } elseif ($status === 'warning') {
                    $p['warning_paths']++;
                } else {
                    $p['healthy_paths']++;
                }

                if ($avgRtt > 0.0) {
                    $p['rtts'][] = $avgRtt;
                }
                $p['losses'][] = $loss;

                if ($site !== '') {
                    $p['sites'][$site] = true;
                    if ($isUnhealthy) {
                        $p['affected_sites'][$site] = true;
                    }
                }
                if ($isUnhealthy) {
                    $p['affected_devices'][$pathLabel] = true;
                    $p['worst_paths'][] = [
                        'snapshot_id' => isset($snap['id']) ? (int) $snap['id'] : null,
                        'device_id' => $devId,
                        'target' => (string) ($snap['target'] ?? ''),
                        'label' => $pathLabel,
                        'vantage_id' => (string) ($snap['vantage_id'] ?? 'local'),
                        'status' => $status,
                        'avg_rtt' => round($avgRtt, 2),
                        'loss_pct' => round($loss, 2),
                        'captured_at' => (string) ($snap['created_at'] ?? ''),
                    ];
                }
                unset($p);
            }
        }

        $rows = [];
        $degradedProviders = 0;

        foreach ($providers as $p) {
            $total = max(1, (int) $p['total_paths']);
            $unhealthy = (int) $p['warning_paths'] + (int) $p['degraded_paths'] + (int) $p['unreachable_paths'];
            $availPct = round((($total - (int) $p['unreachable_paths']) / $total) * 100.0, 2);
            $healthPct = round(((int) $p['healthy_paths'] / $total) * 100.0, 2);

            $rtts = $p['rtts'];
            sort($rtts, SORT_NUMERIC);
            $avgRtt = $rtts !== [] ? round(array_sum($rtts) / count($rtts), 2) : 0.0;
            $p95Rtt = $rtts !== [] ? round(SnapshotStore::percentile($rtts, 95.0), 2) : 0.0;
            $avgLoss = $p['losses'] !== [] ? round(array_sum($p['losses']) / count($p['losses']), 2) : 0.0;

            $providerStatus = 'healthy';
            if ($p['unreachable_paths'] > 0 || $healthPct < 80.0 || $avgLoss >= 5.0) {
                $providerStatus = 'degraded';
                $degradedProviders++;
            } elseif ($unhealthy > 0 || $avgLoss >= 1.0) {
                $providerStatus = 'warning';
                $degradedProviders++;
            }

            usort($p['worst_paths'], static function (array $a, array $b): int {
                return ($b['loss_pct'] <=> $a['loss_pct']) ?: ($b['avg_rtt'] <=> $a['avg_rtt']);
            });

            $rows[] = [
                'asn' => $p['asn'],
                'isp' => $p['isp'],
                'status' => $providerStatus,
                'total_paths' => $p['total_paths'],
                'healthy_paths' => $p['healthy_paths'],
                'warning_paths' => $p['warning_paths'],
                'degraded_paths' => $p['degraded_paths'],
                'unreachable_paths' => $p['unreachable_paths'],
                'availability_pct' => $availPct,
                'healthy_pct' => $healthPct,
                'avg_rtt_ms' => $avgRtt,
                'p95_rtt_ms' => $p95Rtt,
                'avg_loss_pct' => $avgLoss,
                'sites_count' => count($p['sites']),
                'affected_sites' => array_values(array_keys($p['affected_sites'])),
                'affected_devices' => array_values(array_keys($p['affected_devices'])),
                'worst_paths' => array_slice($p['worst_paths'], 0, 5),
            ];
        }

        // Worst / most-degraded providers first, then highest path volume
        $rank = ['degraded' => 0, 'warning' => 1, 'healthy' => 2];
        usort($rows, static function (array $a, array $b) use ($rank): int {
            return (($rank[$a['status']] ?? 3) <=> ($rank[$b['status']] ?? 3))
                ?: ($b['avg_loss_pct'] <=> $a['avg_loss_pct'])
                ?: ($b['total_paths'] <=> $a['total_paths']);
        });

        return [
            'summary' => [
                'snapshots_analyzed' => count($snapshots),
                'providers_total' => count($rows),
                'providers_degraded_or_warning' => $degradedProviders,
            ],
            'providers' => $rows,
        ];
    }

    /**
     * Filter latest per-device snapshots to identify impacted devices/targets.
     *
     * @param array<int, array<string, mixed>> $snapshots Hydrated latest snapshots
     * @param array<int, string> $deviceLocations Map of device_id => LibreNMS location name
     * @param array<string, mixed> $filters Optional: status, location, vantage, asn, hop_ip, include_healthy
     * @return array{
     *   summary: array<string, mixed>,
     *   devices: array<int, array<string, mixed>>
     * }
     */
    public static function filterAffectedDevices(
        array $snapshots,
        array $deviceLocations = [],
        array $filters = []
    ): array {
        $statusFilter = strtolower(trim((string) ($filters['status'] ?? '')));
        $locationFilter = strtolower(trim((string) ($filters['location'] ?? '')));
        $vantageFilter = strtolower(trim((string) ($filters['vantage'] ?? '')));
        $asnFilter = self::normalizeAsn((string) ($filters['asn'] ?? ''));
        $hopIpFilter = trim((string) ($filters['hop_ip'] ?? ''));
        $includeHealthy = ! empty($filters['include_healthy']);

        $items = [];
        $sitesAffected = [];
        $statusCounts = ['unreachable' => 0, 'degraded' => 0, 'warning' => 0, 'healthy' => 0];

        foreach ($snapshots as $snap) {
            if (! is_array($snap)) {
                continue;
            }
            $status = strtolower((string) ($snap['status'] ?? 'healthy'));
            if ($statusFilter !== '') {
                if ($status !== $statusFilter) {
                    continue;
                }
            } elseif (! $includeHealthy && ! in_array($status, ['degraded', 'unreachable', 'warning'], true)) {
                continue;
            }

            $vid = strtolower((string) ($snap['vantage_id'] ?? 'local'));
            if ($vantageFilter !== '' && $vid !== $vantageFilter) {
                continue;
            }

            $devId = isset($snap['device_id']) && is_numeric($snap['device_id']) ? (int) $snap['device_id'] : null;
            $location = ($devId !== null && isset($deviceLocations[$devId])) ? $deviceLocations[$devId] : '';
            if ($locationFilter !== '' && ! str_contains(strtolower($location), $locationFilter)) {
                continue;
            }

            $hops = self::extractHops($snap);
            $matchedAsn = $asnFilter === '';
            $matchedHop = $hopIpFilter === '';
            $asns = [];
            $worstHop = null;

            foreach ($hops as $h) {
                $hAsn = self::normalizeAsn((string) ($h['asn'] ?? ($h['as'] ?? '')));
                if ($hAsn !== '') {
                    $asns[$hAsn] = true;
                    if ($hAsn === $asnFilter) {
                        $matchedAsn = true;
                    }
                }
                $hIp = trim((string) ($h['ip'] ?? ($h['host'] ?? '')));
                if ($hopIpFilter !== '' && $hIp === $hopIpFilter) {
                    $matchedHop = true;
                }
                if (empty($h['is_timeout'])) {
                    $hLoss = (float) ($h['loss'] ?? 0.0);
                    $hDelta = (float) ($h['delta_ms'] ?? 0.0);
                    if ($worstHop === null || $hLoss > $worstHop['loss_pct'] || ($hLoss === $worstHop['loss_pct'] && $hDelta > $worstHop['delta_ms'])) {
                        $worstHop = [
                            'hop' => (int) ($h['hop'] ?? 0),
                            'ip' => $hIp,
                            'host' => (string) ($h['host'] ?? $hIp),
                            'asn' => $hAsn,
                            'loss_pct' => round($hLoss, 2),
                            'avg_ms' => round((float) ($h['avg'] ?? 0.0), 2),
                            'delta_ms' => round($hDelta, 2),
                        ];
                    }
                }
            }

            if (! $matchedAsn || ! $matchedHop) {
                continue;
            }

            $statusCounts[$status] = ($statusCounts[$status] ?? 0) + 1;
            if ($location !== '') {
                $sitesAffected[$location] = true;
            }

            $items[] = [
                'snapshot_id' => isset($snap['id']) ? (int) $snap['id'] : null,
                'device_id' => $devId,
                'hostname' => (string) ($snap['device_hostname'] ?? ''),
                'target' => (string) ($snap['target'] ?? ''),
                'location' => $location,
                'vantage_id' => (string) ($snap['vantage_id'] ?? 'local'),
                'vantage_label' => (string) ($snap['vantage_label'] ?? ($snap['vantage_id'] ?? 'local')),
                'status' => $status,
                'avg_rtt_ms' => round((float) ($snap['avg_rtt'] ?? 0.0), 2),
                'loss_pct' => round((float) ($snap['end_to_end_loss'] ?? 0.0), 2),
                'hop_count' => (int) ($snap['hop_count'] ?? count($hops)),
                'asns' => array_values(array_keys($asns)),
                'worst_hop' => $worstHop,
                'captured_at' => (string) ($snap['created_at'] ?? ''),
            ];
        }

        $sevRank = ['unreachable' => 0, 'degraded' => 1, 'warning' => 2, 'healthy' => 3];
        usort($items, static function (array $a, array $b) use ($sevRank): int {
            return (($sevRank[$a['status']] ?? 4) <=> ($sevRank[$b['status']] ?? 4))
                ?: ($b['loss_pct'] <=> $a['loss_pct'])
                ?: ($b['avg_rtt_ms'] <=> $a['avg_rtt_ms']);
        });

        return [
            'summary' => [
                'affected_count' => count($items),
                'affected_sites_count' => count($sitesAffected),
                'affected_sites' => array_values(array_keys($sitesAffected)),
                'by_status' => $statusCounts,
            ],
            'devices' => $items,
        ];
    }

    /**
     * Normalize an ASN string to canonical "AS<digits>" form.
     */
    public static function normalizeAsn(string $asn): string
    {
        $asn = strtoupper(trim($asn));
        if ($asn === '') {
            return '';
        }
        if (preg_match('/^(?:AS)?(\d+)$/', $asn, $m)) {
            return 'AS'.$m[1];
        }

        return '';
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
}

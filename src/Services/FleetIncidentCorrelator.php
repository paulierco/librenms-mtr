<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Automatic multi-device Root Cause Analysis (RCA) & Fleet Incident Correlator.
 *
 * Correlates degraded/warning/unreachable MTR snapshots across the entire fleet to:
 *  - Identify common hops across affected paths
 *  - Identify common ASNs / transit providers
 *  - Pinpoint the first shared degraded network segment
 *  - Calculate impacted devices and LibreNMS locations/sites
 *  - Group multiple alerts/degradations into consolidated incidents
 *  - Detect whether a fault is isolated to a single probe location
 *  - Generate a consolidated ServiceNow incident report per incident
 */
final class FleetIncidentCorrelator
{
    /**
     * Resolve LibreNMS location names for a list of device IDs (safe no-op outside Laravel/DB).
     *
     * @param array<int, int> $deviceIds
     * @return array<int, string> Map of device_id => location name
     */
    public static function resolveDeviceLocations(array $deviceIds): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $deviceIds), static fn (int $id): bool => $id > 0)));
        if ($ids === [] || ! class_exists(DB::class)) {
            return [];
        }

        try {
            $rows = DB::table('devices')
                ->leftJoin('locations', 'locations.id', '=', 'devices.location_id')
                ->whereIn('devices.device_id', $ids)
                ->get(['devices.device_id', 'locations.location']);

            $map = [];
            foreach ($rows as $r) {
                $loc = trim((string) ($r->location ?? ''));
                if ($loc !== '') {
                    $map[(int) $r->device_id] = $loc;
                }
            }

            return $map;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Correlate latest fleet snapshots into consolidated incidents with root-cause attribution.
     *
     * @param array<int, array<string, mixed>> $snapshots Hydrated snapshots (including payload.hops)
     * @param array<int, string> $deviceLocations Optional map of device_id => LibreNMS location name
     * @return array{
     *   summary: array<string, mixed>,
     *   incidents: array<int, array<string, mixed>>,
     *   generated_at: string
     * }
     */
    public static function correlate(array $snapshots, array $deviceLocations = []): array
    {
        $affected = [];
        $healthy = [];
        $healthyTargetsByProbe = [];
        $healthyProbesByTarget = [];
        $healthyHopCounts = [];
        $totalByProbe = [];

        foreach ($snapshots as $snap) {
            if (! is_array($snap)) {
                continue;
            }
            $status = strtolower((string) ($snap['status'] ?? 'healthy'));
            $vid = (string) ($snap['vantage_id'] ?? 'local');
            $tgtKey = self::targetKey($snap);
            $totalByProbe[$vid] = ($totalByProbe[$vid] ?? 0) + 1;

            if (in_array($status, ['degraded', 'unreachable', 'warning'], true)) {
                $affected[] = $snap;
            } else {
                $healthy[] = $snap;
                $healthyTargetsByProbe[$vid][$tgtKey] = true;
                $healthyProbesByTarget[$tgtKey][$vid] = true;
                foreach (self::extractHops($snap) as $h) {
                    $hk = self::hopKey($h);
                    if ($hk !== '') {
                        $healthyHopCounts[$hk] = ($healthyHopCounts[$hk] ?? 0) + 1;
                    }
                }
            }
        }

        if ($affected === []) {
            return [
                'summary' => [
                    'total_snapshots' => count($snapshots),
                    'healthy_paths' => count($healthy),
                    'affected_paths' => 0,
                    'active_incidents' => 0,
                    'affected_devices' => 0,
                    'affected_sites' => 0,
                ],
                'incidents' => [],
                'generated_at' => gmdate('c'),
            ];
        }

        // 1. Check per-probe isolation: is a probe failing targets that OTHER probes reach cleanly?
        $affectedByProbe = [];
        foreach ($affected as $snap) {
            $vid = (string) ($snap['vantage_id'] ?? 'local');
            $affectedByProbe[$vid][] = $snap;
        }

        $isolatedProbes = [];
        foreach ($affectedByProbe as $vid => $pSnaps) {
            $otherProbesHealthyForSameTarget = 0;
            foreach ($pSnaps as $ps) {
                $tk = self::targetKey($ps);
                $healthyOtherProbes = array_diff(array_keys($healthyProbesByTarget[$tk] ?? []), [$vid]);
                if ($healthyOtherProbes !== []) {
                    $otherProbesHealthyForSameTarget++;
                }
            }
            // Isolated probe if: another probe sees >=1 of its affected targets healthy AND this probe has >=2 affected paths (or all its affected targets are healthy elsewhere)
            if ($otherProbesHealthyForSameTarget > 0 && $otherProbesHealthyForSameTarget >= ceil(count($pSnaps) * 0.5)) {
                $isolatedProbes[$vid] = true;
            }
        }

        // 2. Analyze shared hops & shared ASNs across non-isolated affected traces
        $hopStats = [];
        $asnStats = [];
        $traceMeta = [];

        foreach ($affected as $idx => $snap) {
            $vid = (string) ($snap['vantage_id'] ?? 'local');
            $hops = self::extractHops($snap);
            $firstDegradedHop = self::findFirstDegradedHop($hops);
            $devId = isset($snap['device_id']) && is_numeric($snap['device_id']) ? (int) $snap['device_id'] : null;
            $site = self::resolveSiteLabel($snap, $devId, $deviceLocations);

            $traceMeta[$idx] = [
                'snap' => $snap,
                'vantage_id' => $vid,
                'site' => $site,
                'hops' => $hops,
                'first_degraded' => $firstDegradedHop,
                'isolated_probe' => isset($isolatedProbes[$vid]),
            ];

            if (isset($isolatedProbes[$vid])) {
                continue;
            }

            $seenHopInTrace = [];
            $seenAsnInTrace = [];
            foreach ($hops as $h) {
                $hk = self::hopKey($h);
                if ($hk === '' || isset($seenHopInTrace[$hk])) {
                    continue;
                }
                $seenHopInTrace[$hk] = true;

                $isFirstDeg = ($firstDegradedHop !== null && self::hopKey($firstDegradedHop) === $hk);
                $hLoss = (float) ($h['loss'] ?? 0.0);
                $hAvg = (float) ($h['avg'] ?? 0.0);
                $hIdx = (int) ($h['hop'] ?? 0);
                $isDegradedHop = $isFirstDeg
                    || ! empty($h['latency_spike'])
                    || in_array((string) ($h['loss_classification'] ?? ''), ['suspected_forwarding_loss_origin', 'loss_origin', 'mixed_forwarding_and_icmp_loss', 'loss_propagated'], true)
                    || $hLoss >= 5.0;

                if (! isset($hopStats[$hk])) {
                    $hopStats[$hk] = [
                        'key' => $hk,
                        'ip' => (string) ($h['ip'] ?? $hk),
                        'host' => (string) ($h['host'] ?? $hk),
                        'owner_label' => (string) ($h['owner_label'] ?? ''),
                        'asn' => self::extractAsn($h),
                        'kind' => (string) ($h['kind'] ?? 'unknown'),
                        'trace_indices' => [],
                        'sites' => [],
                        'first_degraded_count' => 0,
                        'degraded_count' => 0,
                        'loss_sum' => 0.0,
                        'max_loss' => 0.0,
                        'rtt_sum' => 0.0,
                        'min_hop_index' => $hIdx > 0 ? $hIdx : 99,
                    ];
                }
                $hopStats[$hk]['trace_indices'][] = $idx;
                $hopStats[$hk]['sites'][$site] = true;
                if ($isFirstDeg) {
                    $hopStats[$hk]['first_degraded_count']++;
                }
                if ($isDegradedHop) {
                    $hopStats[$hk]['degraded_count']++;
                }
                $hopStats[$hk]['loss_sum'] += $hLoss;
                $hopStats[$hk]['max_loss'] = max($hopStats[$hk]['max_loss'], $hLoss);
                $hopStats[$hk]['rtt_sum'] += $hAvg;
                if ($hIdx > 0 && $hIdx < $hopStats[$hk]['min_hop_index']) {
                    $hopStats[$hk]['min_hop_index'] = $hIdx;
                }

                $asn = self::extractAsn($h);
                if ($asn !== '' && $isDegradedHop && ! isset($seenAsnInTrace[$asn])) {
                    $seenAsnInTrace[$asn] = true;
                    if (! isset($asnStats[$asn])) {
                        $asnStats[$asn] = [
                            'asn' => $asn,
                            'provider' => (string) ($h['owner_label'] ?? $asn),
                            'trace_indices' => [],
                            'sites' => [],
                        ];
                    }
                    $asnStats[$asn]['trace_indices'][] = $idx;
                    $asnStats[$asn]['sites'][$site] = true;
                }
            }
        }

        // 3. Score candidate shared degraded hops (preferring earliest shared degraded segment)
        foreach ($hopStats as $hk => &$hs) {
            $cnt = count($hs['trace_indices']);
            $healthyCnt = (int) ($healthyHopCounts[$hk] ?? 0);
            $hs['affected_count'] = $cnt;
            $hs['healthy_count'] = $healthyCnt;
            $hs['avg_loss'] = $cnt > 0 ? round($hs['loss_sum'] / $cnt, 1) : 0.0;
            $hs['avg_rtt'] = $cnt > 0 ? round($hs['rtt_sum'] / $cnt, 1) : 0.0;
            $hs['site_count'] = count($hs['sites']);

            // Composite score: rewards multiple affected paths, first-degraded-hop hits, degraded status, and penalizes hops clean on many healthy paths
            $healthyPenalty = $healthyCnt > 0 ? ($healthyCnt / ($cnt + $healthyCnt)) * 40.0 : 0.0;
            $hs['score'] = ($hs['first_degraded_count'] * 30.0)
                + ($hs['degraded_count'] * 12.0)
                + ($cnt * 5.0)
                + ($hs['site_count'] * 6.0)
                - ($hs['min_hop_index'] * 0.5)
                - $healthyPenalty;
        }
        unset($hs);

        // 4. Cluster affected traces into consolidated incidents
        $clusters = [];
        foreach ($traceMeta as $idx => $meta) {
            if ($meta['isolated_probe']) {
                $clusterKey = 'probe:'.$meta['vantage_id'];
                $clusters[$clusterKey]['type'] = 'isolated_probe_issue';
                $clusters[$clusterKey]['key_value'] = $meta['vantage_id'];
                $clusters[$clusterKey]['indices'][] = $idx;
                continue;
            }

            // Find best shared degraded hop for this trace (must be shared by >=2 traces AND degraded)
            $bestSharedHop = null;
            $bestScore = -999.0;
            foreach ($meta['hops'] as $h) {
                $hk = self::hopKey($h);
                if ($hk === '' || ! isset($hopStats[$hk])) {
                    continue;
                }
                $hs = $hopStats[$hk];
                if ($hs['affected_count'] >= 2 && ($hs['first_degraded_count'] >= 1 || $hs['degraded_count'] >= 2)) {
                    if ($hs['score'] > $bestScore) {
                        $bestScore = $hs['score'];
                        $bestSharedHop = $hs;
                    }
                }
            }

            if ($bestSharedHop !== null) {
                $clusterKey = 'hop:'.$bestSharedHop['key'];
                $isIsp = ($bestSharedHop['kind'] === 'isp' || $bestSharedHop['asn'] !== '');
                $clusters[$clusterKey]['type'] = $isIsp ? 'shared_isp_hop' : 'shared_internal_hop';
                $clusters[$clusterKey]['key_value'] = $bestSharedHop['key'];
                $clusters[$clusterKey]['hop_stat'] = $bestSharedHop;
                $clusters[$clusterKey]['indices'][] = $idx;
                continue;
            }

            // Next, check shared degraded ASN across >=2 affected traces
            $bestAsn = null;
            $bestAsnCount = 1;
            foreach ($meta['hops'] as $h) {
                $asn = self::extractAsn($h);
                if ($asn !== '' && isset($asnStats[$asn]) && count($asnStats[$asn]['trace_indices']) > $bestAsnCount) {
                    $bestAsnCount = count($asnStats[$asn]['trace_indices']);
                    $bestAsn = $asnStats[$asn];
                }
            }
            if ($bestAsn !== null) {
                $clusterKey = 'asn:'.$bestAsn['asn'];
                $clusters[$clusterKey]['type'] = 'shared_asn_provider';
                $clusters[$clusterKey]['key_value'] = $bestAsn['asn'];
                $clusters[$clusterKey]['asn_stat'] = $bestAsn;
                $clusters[$clusterKey]['indices'][] = $idx;
                continue;
            }

            // Fall back to grouping by target (e.g., multiple probes hitting the same degraded destination)
            $tk = self::targetKey($meta['snap']);
            $clusterKey = 'target:'.$tk;
            $clusters[$clusterKey]['type'] = 'single_target_fault';
            $clusters[$clusterKey]['key_value'] = (string) ($meta['snap']['target'] ?? $tk);
            $clusters[$clusterKey]['indices'][] = $idx;
        }

        // 5. Build rich incident records
        $incidents = [];
        $allAffectedDevices = [];
        $allAffectedSites = [];

        foreach ($clusters as $clusterKey => $cluster) {
            $inc = self::buildIncident($clusterKey, $cluster, $traceMeta, $hopStats, $healthyProbesByTarget);
            $incidents[] = $inc;
            foreach ($inc['affected_devices'] as $d) {
                $allAffectedDevices[$d['key']] = true;
            }
            foreach ($inc['affected_sites'] as $s) {
                $allAffectedSites[$s] = true;
            }
        }

        // Sort incidents: severity desc -> affected devices desc -> max loss desc
        $sevRank = ['critical' => 3, 'high' => 2, 'medium' => 1, 'low' => 0];
        usort($incidents, static function (array $a, array $b) use ($sevRank): int {
            $cmp = ($sevRank[$b['severity']] ?? 0) <=> ($sevRank[$a['severity']] ?? 0);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = $b['affected_devices_count'] <=> $a['affected_devices_count'];
            if ($cmp !== 0) {
                return $cmp;
            }

            return $b['max_loss_pct'] <=> $a['max_loss_pct'];
        });

        return [
            'summary' => [
                'total_snapshots' => count($snapshots),
                'healthy_paths' => count($healthy),
                'affected_paths' => count($affected),
                'active_incidents' => count($incidents),
                'affected_devices' => count($allAffectedDevices),
                'affected_sites' => count($allAffectedSites),
            ],
            'incidents' => $incidents,
            'generated_at' => gmdate('c'),
        ];
    }

    /**
     * Format a consolidated ServiceNow Incident / Work Note report for a correlated fleet incident.
     *
     * @param array<string, mixed> $incident
     */
    public static function formatServiceNowReport(array $incident): string
    {
        $lines = [
            '====================================================================',
            sprintf('CONSOLIDATED NETWORK INCIDENT REPORT — %s', (string) ($incident['incident_id'] ?? 'INC-MTR')),
            '====================================================================',
            sprintf('Short Description : %s', (string) ($incident['title'] ?? 'Correlated Network Degradation')),
            sprintf('Severity          : %s | Confidence: %d%% (%s)',
                strtoupper((string) ($incident['severity'] ?? 'medium')),
                (int) ($incident['confidence_score'] ?? 50),
                strtoupper((string) ($incident['confidence_level'] ?? 'medium'))
            ),
            sprintf('Classification    : %s', strtoupper(str_replace('_', ' ', (string) ($incident['classification'] ?? 'unknown')))),
            sprintf('Detected (UTC)    : %s', (string) ($incident['detected_at'] ?? gmdate('c'))),
            sprintf('Scope             : %d affected site(s), %d impacted device(s)/target(s), %d probe(s)',
                (int) ($incident['affected_sites_count'] ?? 0),
                (int) ($incident['affected_devices_count'] ?? 0),
                count((array) ($incident['affected_probes'] ?? []))
            ),
            sprintf('Observed Impact   : %.1f%% avg loss (%.1f%% max loss), %.1f ms avg RTT',
                (float) ($incident['avg_loss_pct'] ?? 0.0),
                (float) ($incident['max_loss_pct'] ?? 0.0),
                (float) ($incident['avg_rtt_ms'] ?? 0.0)
            ),
            sprintf('Probe Isolation   : %s', ! empty($incident['isolated_to_single_probe'])
                ? 'YES — Issue appears isolated to a single probe location'
                : 'NO — Corroborated across network paths'
            ),
            '',
            'SUSPECTED ROOT CAUSE:',
            '  '.(string) ($incident['root_cause_summary'] ?? ''),
        ];

        $hop = is_array($incident['suspected_hop'] ?? null) ? $incident['suspected_hop'] : null;
        if ($hop !== null) {
            $lines[] = '';
            $lines[] = 'FIRST SHARED DEGRADED SEGMENT / HOP:';
            $lines[] = sprintf(
                '  Hop #%d : %s (%s) | Owner: %s | Avg Loss: %.1f%% | Avg RTT: %.1f ms',
                (int) ($hop['hop_index'] ?? 0),
                (string) ($hop['host'] ?? ''),
                (string) ($hop['ip'] ?? ''),
                (string) (($hop['owner_label'] ?? '') !== '' ? $hop['owner_label'] : 'Unclassified'),
                (float) ($hop['avg_loss'] ?? 0.0),
                (float) ($hop['avg_rtt'] ?? 0.0)
            );
        }

        $asns = (array) ($incident['common_asns'] ?? []);
        if ($asns !== []) {
            $lines[] = '';
            $lines[] = 'COMMON ASNs / PROVIDERS:';
            foreach (array_slice($asns, 0, 5) as $a) {
                $lines[] = sprintf('  - %s (%d affected paths)', (string) ($a['provider'] ?? $a['asn'] ?? ''), (int) ($a['count'] ?? 0));
            }
        }

        $sites = (array) ($incident['affected_sites'] ?? []);
        if ($sites !== []) {
            $lines[] = '';
            $lines[] = 'AFFECTED SITES / LOCATIONS:';
            $lines[] = '  '.implode(', ', $sites);
        }

        $devices = (array) ($incident['affected_devices'] ?? []);
        if ($devices !== []) {
            $lines[] = '';
            $lines[] = sprintf('IMPACTED DEVICES / TARGETS (%d):', count($devices));
            $lines[] = '  Device / Hostname                Target            Site                 Probe          Status        Loss%    Avg RTT';
            foreach (array_slice($devices, 0, 30) as $d) {
                $lines[] = sprintf(
                    '  %-32s %-17s %-20s %-14s %-12s %5.1f%%  %7.1f ms',
                    substr((string) ($d['hostname'] ?? ''), 0, 32),
                    substr((string) ($d['target'] ?? ''), 0, 17),
                    substr((string) ($d['site'] ?? ''), 0, 20),
                    substr((string) ($d['vantage_name'] ?? ''), 0, 14),
                    strtoupper((string) ($d['status'] ?? '')),
                    (float) ($d['loss'] ?? 0.0),
                    (float) ($d['avg_rtt'] ?? 0.0)
                );
            }
            if (count($devices) > 30) {
                $lines[] = sprintf('  ... and %d additional impacted devices.', count($devices) - 30);
            }
        }

        $lines[] = '';
        $lines[] = 'RECOMMENDED NEXT STEPS:';
        if (! empty($incident['isolated_to_single_probe'])) {
            $lines[] = '  1. Check local uplink, firewall, and NIC/CPU health on the affected LibreNMS poller/probe.';
            $lines[] = '  2. Verify other remote probes continue to show 0% loss to the same destinations.';
        } else {
            $lines[] = '  1. Confirm with interface error/discard counters and BGP/routing telemetry on adjacent routers.';
            $lines[] = '  2. Run a repeat confirmation MTR (20+ packets) or TCP-443 trace to rule out ICMP rate-limiting.';
            if ($hop !== null && (($hop['kind'] ?? '') === 'isp' || ! empty($hop['asn']))) {
                $lines[] = '  3. Open a carrier/ISP ticket referencing the shared hop IP, ASN, timestamps, and affected sites above.';
            }
        }
        $lines[] = '====================================================================';

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $cluster
     * @param array<int, array<string, mixed>> $traceMeta
     * @param array<string, array<string, mixed>> $hopStats
     * @param array<string, array<string, bool>> $healthyProbesByTarget
     * @return array<string, mixed>
     */
    private static function buildIncident(
        string $clusterKey,
        array $cluster,
        array $traceMeta,
        array $hopStats,
        array $healthyProbesByTarget
    ): array {
        $type = (string) ($cluster['type'] ?? 'single_target_fault');
        $indices = (array) ($cluster['indices'] ?? []);
        $sites = [];
        $devices = [];
        $probes = [];
        $destinations = [];
        $alertRules = [];
        $lossSum = 0.0;
        $maxLoss = 0.0;
        $rttSum = 0.0;
        $hasUnreachable = false;
        $hasDegraded = false;
        $latestTs = '';

        $commonHopCounter = [];
        $commonAsnCounter = [];

        foreach ($indices as $idx) {
            $m = $traceMeta[$idx];
            $snap = $m['snap'];
            $site = (string) $m['site'];
            $sites[$site] = true;

            $vid = (string) ($snap['vantage_id'] ?? 'local');
            $vname = (string) ($snap['vantage_name'] ?? $vid);
            $probes[$vid] = $vname;

            $devKey = self::targetKey($snap);
            $loss = (float) ($snap['end_to_end_loss'] ?? 0.0);
            $rtt = (float) ($snap['avg_rtt'] ?? 0.0);
            $st = strtolower((string) ($snap['status'] ?? 'warning'));
            $createdAt = (string) ($snap['created_at'] ?? '');
            if ($createdAt > $latestTs) {
                $latestTs = $createdAt;
            }
            if ($st === 'unreachable') {
                $hasUnreachable = true;
            } elseif ($st === 'degraded') {
                $hasDegraded = true;
            }
            $lossSum += $loss;
            $maxLoss = max($maxLoss, $loss);
            $rttSum += $rtt;

            $rule = trim((string) ($snap['alert_rule'] ?? ''));
            if ($rule !== '') {
                $alertRules[$rule] = true;
            }

            $hostname = (string) ($snap['device_hostname'] ?? $snap['target'] ?? 'unknown');
            $target = (string) ($snap['target'] ?? '');
            $destinations[$hostname] = true;

            if (! isset($devices[$devKey]) || $loss > (float) $devices[$devKey]['loss']) {
                $devices[$devKey] = [
                    'key' => $devKey,
                    'device_id' => $snap['device_id'] ?? null,
                    'hostname' => $hostname,
                    'target' => $target,
                    'site' => $site,
                    'vantage_id' => $vid,
                    'vantage_name' => $vname,
                    'status' => $st,
                    'loss' => round($loss, 1),
                    'avg_rtt' => round($rtt, 1),
                    'snapshot_id' => (int) ($snap['id'] ?? 0),
                    'created_at' => $createdAt,
                ];
            }

            $seenH = [];
            $seenA = [];
            foreach ($m['hops'] as $h) {
                $hk = self::hopKey($h);
                if ($hk !== '' && ! isset($seenH[$hk])) {
                    $seenH[$hk] = true;
                    if (! isset($commonHopCounter[$hk])) {
                        $commonHopCounter[$hk] = [
                            'ip' => (string) ($h['ip'] ?? $hk),
                            'host' => (string) ($h['host'] ?? $hk),
                            'owner_label' => (string) ($h['owner_label'] ?? ''),
                            'asn' => self::extractAsn($h),
                            'kind' => (string) ($h['kind'] ?? 'unknown'),
                            'hop_index' => (int) ($h['hop'] ?? 0),
                            'count' => 0,
                            'loss_sum' => 0.0,
                            'rtt_sum' => 0.0,
                        ];
                    }
                    $commonHopCounter[$hk]['count']++;
                    $commonHopCounter[$hk]['loss_sum'] += (float) ($h['loss'] ?? 0.0);
                    $commonHopCounter[$hk]['rtt_sum'] += (float) ($h['avg'] ?? 0.0);
                }

                $asn = self::extractAsn($h);
                if ($asn !== '' && ! isset($seenA[$asn])) {
                    $seenA[$asn] = true;
                    if (! isset($commonAsnCounter[$asn])) {
                        $commonAsnCounter[$asn] = [
                            'asn' => $asn,
                            'provider' => (string) ($h['owner_label'] ?? $asn),
                            'count' => 0,
                        ];
                    }
                    $commonAsnCounter[$asn]['count']++;
                }
            }
        }

        $traceCount = max(1, count($indices));
        $avgLoss = round($lossSum / $traceCount, 1);
        $avgRtt = round($rttSum / $traceCount, 1);
        $siteList = array_keys($sites);
        $deviceList = array_values($devices);
        $probeList = array_values($probes);

        $commonHops = [];
        foreach ($commonHopCounter as $ch) {
            $ch['avg_loss'] = round($ch['loss_sum'] / max(1, $ch['count']), 1);
            $ch['avg_rtt'] = round($ch['rtt_sum'] / max(1, $ch['count']), 1);
            unset($ch['loss_sum'], $ch['rtt_sum']);
            $commonHops[] = $ch;
        }
        usort($commonHops, static fn (array $a, array $b): int => ($b['count'] <=> $a['count']) ?: ($a['hop_index'] <=> $b['hop_index']));

        $commonAsns = array_values($commonAsnCounter);
        usort($commonAsns, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        $suspectedHop = null;
        if (isset($cluster['hop_stat']) && is_array($cluster['hop_stat'])) {
            $hs = $cluster['hop_stat'];
            $suspectedHop = [
                'ip' => $hs['ip'],
                'host' => $hs['host'],
                'owner_label' => $hs['owner_label'],
                'asn' => $hs['asn'],
                'kind' => $hs['kind'],
                'hop_index' => $hs['min_hop_index'],
                'avg_loss' => $hs['avg_loss'],
                'avg_rtt' => $hs['avg_rtt'],
                'affected_paths' => $hs['affected_count'],
                'healthy_paths' => $hs['healthy_count'],
            ];
        } elseif ($commonHops !== []) {
            $topH = $commonHops[0];
            $suspectedHop = [
                'ip' => $topH['ip'],
                'host' => $topH['host'],
                'owner_label' => $topH['owner_label'],
                'asn' => $topH['asn'],
                'kind' => $topH['kind'],
                'hop_index' => $topH['hop_index'],
                'avg_loss' => $topH['avg_loss'],
                'avg_rtt' => $topH['avg_rtt'],
                'affected_paths' => $topH['count'],
                'healthy_paths' => 0,
            ];
        }

        $isolatedToProbe = ($type === 'isolated_probe_issue');
        $devCount = count($deviceList);
        $siteCount = count($siteList);

        // Severity & Confidence
        if ($hasUnreachable || $maxLoss >= 15.0 || $devCount >= 5) {
            $severity = 'critical';
        } elseif ($hasDegraded || $siteCount >= 2 || $devCount >= 2) {
            $severity = 'high';
        } else {
            $severity = 'medium';
        }

        $confidence = 55;
        if ($devCount >= 3) {
            $confidence += 18;
        } elseif ($devCount >= 2) {
            $confidence += 10;
        }
        if ($siteCount >= 2) {
            $confidence += 10;
        }
        if (count($probes) >= 2 && ! $isolatedToProbe) {
            $confidence += 10;
        }
        if ($isolatedToProbe) {
            $confidence = min(92, $confidence + 20);
        }
        if ($suspectedHop !== null && ($suspectedHop['healthy_paths'] ?? 0) > ($suspectedHop['affected_paths'] ?? 1)) {
            $confidence -= 15;
        }
        $confidence = max(25, min(96, $confidence));
        $confidenceLevel = $confidence >= 75 ? 'high' : ($confidence >= 50 ? 'medium' : 'low');

        // Human-readable title & carefully worded suspected root cause
        if ($isolatedToProbe) {
            $pName = $probeList[0] ?? (string) ($cluster['key_value'] ?? 'probe');
            $title = "Isolated probe issue — {$pName}";
            $rootCause = "Suspected root cause: Degradation appears isolated to probe '{$pName}' ({$devCount} affected target(s)), while other probes reach the same destination(s) cleanly. Check the probe host's local uplink, firewall, and interface counters.";
        } elseif ($type === 'shared_isp_hop' && $suspectedHop !== null) {
            $prov = $suspectedHop['owner_label'] !== '' ? $suspectedHop['owner_label'] : $suspectedHop['ip'];
            $title = "Suspected WAN provider degradation — {$prov}";
            $rootCause = "Suspected root cause: A shared ISP router ({$suspectedHop['host']} / {$suspectedHop['ip']}, {$prov}) or adjacent transit segment is common to {$devCount} degraded path(s) across {$siteCount} site(s). Confirm using interface counters, provider telemetry, and repeated measurements.";
        } elseif ($type === 'shared_internal_hop' && $suspectedHop !== null) {
            $label = $suspectedHop['host'] !== '' ? $suspectedHop['host'] : $suspectedHop['ip'];
            $title = "Suspected internal core/WAN segment degradation — {$label}";
            $rootCause = "Suspected root cause: A shared internal hop ({$label} / {$suspectedHop['ip']}) is the first common degraded segment across {$devCount} affected device(s) in {$siteCount} site(s). Confirm with router interface errors, CPU/QoS drops, and routing logs.";
        } elseif ($type === 'shared_asn_provider') {
            $prov = (string) ($cluster['asn_stat']['provider'] ?? $cluster['key_value'] ?? 'ISP');
            $title = "Suspected WAN provider degradation — {$prov}";
            $rootCause = "Suspected root cause: Multiple degraded paths ({$devCount} devices across {$siteCount} sites) traverse provider {$prov}. Confirm using BGP telemetry, interface counters, and provider status.";
        } else {
            $tName = $deviceList[0]['hostname'] ?? (string) ($cluster['key_value'] ?? 'target');
            $title = "Degraded path to {$tName}";
            $rootCause = "Suspected root cause: Path degradation observed toward {$tName} ({$avgLoss}% avg loss, {$avgRtt} ms avg RTT). Confirm with device health metrics and repeated traces.";
        }

        $incidentId = 'INC-MTR-'.strtoupper(substr(hash('sha256', $clusterKey.'|'.implode(',', array_keys($devices))), 0, 8));

        $incident = [
            'incident_id' => $incidentId,
            'title' => $title,
            'severity' => $severity,
            'classification' => $type,
            'confidence_score' => $confidence,
            'confidence_level' => $confidenceLevel,
            'isolated_to_single_probe' => $isolatedToProbe,
            'detected_at' => $latestTs !== '' ? $latestTs : gmdate('c'),
            'affected_sites' => $siteList,
            'affected_sites_count' => $siteCount,
            'affected_devices' => $deviceList,
            'affected_devices_count' => $devCount,
            'affected_probes' => $probeList,
            'destinations' => array_slice(array_keys($destinations), 0, 6),
            'alert_rules' => array_keys($alertRules),
            'avg_loss_pct' => $avgLoss,
            'max_loss_pct' => round($maxLoss, 1),
            'avg_rtt_ms' => $avgRtt,
            'suspected_hop' => $suspectedHop,
            'common_hops' => array_slice($commonHops, 0, 8),
            'common_asns' => array_slice($commonAsns, 0, 5),
            'root_cause_summary' => $rootCause,
        ];
        $incident['servicenow_report'] = self::formatServiceNowReport($incident);

        return $incident;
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
     * @param array<int, array<string, mixed>> $hops
     * @return array<string, mixed>|null
     */
    private static function findFirstDegradedHop(array $hops): ?array
    {
        foreach ($hops as $h) {
            if (! is_array($h) || ! empty($h['is_timeout'])) {
                continue;
            }
            $cls = (string) ($h['loss_classification'] ?? 'none');
            if (in_array($cls, ['suspected_forwarding_loss_origin', 'loss_origin', 'mixed_forwarding_and_icmp_loss'], true)) {
                return $h;
            }
        }
        foreach ($hops as $h) {
            if (! is_array($h) || ! empty($h['is_timeout'])) {
                continue;
            }
            if (! empty($h['latency_spike']) || (float) ($h['loss'] ?? 0.0) >= 5.0) {
                return $h;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $hop
     */
    private static function hopKey(array $hop): string
    {
        if (! empty($hop['is_timeout'])) {
            return '';
        }
        $ip = trim((string) ($hop['ip'] ?? ''));
        if ($ip !== '' && $ip !== '???') {
            return strtolower($ip);
        }
        $host = trim((string) ($hop['host'] ?? ''));

        return ($host !== '' && $host !== '???') ? strtolower($host) : '';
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

    /**
     * @param array<string, mixed> $snap
     */
    private static function targetKey(array $snap): string
    {
        $devId = $snap['device_id'] ?? null;
        if ($devId !== null && $devId !== '' && (int) $devId > 0) {
            return 'dev:'.(int) $devId;
        }

        return 'tgt:'.strtolower(trim((string) ($snap['target'] ?? '')));
    }

    /**
     * @param array<string, mixed> $snap
     * @param array<int, string> $deviceLocations
     */
    private static function resolveSiteLabel(array $snap, ?int $devId, array $deviceLocations): string
    {
        if (! empty($snap['location']) && is_string($snap['location'])) {
            return trim($snap['location']);
        }
        if ($devId !== null && isset($deviceLocations[$devId]) && $deviceLocations[$devId] !== '') {
            return $deviceLocations[$devId];
        }
        $vname = trim((string) ($snap['vantage_name'] ?? ''));
        if ($vname !== '') {
            return $vname;
        }

        return 'Default Site';
    }
}

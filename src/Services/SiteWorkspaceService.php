<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\Mtr\Contracts\TelemetryStatus;
use Throwable;

/**
 * Site Troubleshooting Workspace Service (designed for 600+ enterprise/plant locations).
 *
 * Aggregates LibreNMS per-location inventory and live telemetry alongside MTR diagnostics:
 *  - Role-classified devices: Core switches, Distribution switches, Access switches, Firewalls, WAN handoff devices
 *  - Unreachable devices & Active LibreNMS alerts
 *  - High-utilization interfaces (>= 75%) & Interfaces with errors/discards
 *  - Recent configuration / Oxidized / system change events (7 days)
 *  - Relevant MTR diagnostic targets & latest results
 */
final class SiteWorkspaceService
{
    /**
     * List LibreNMS locations with device counts for the searchable location selector.
     *
     * @return array<int, array{id: int, location: string, device_count: int, down_count: int}>
     */
    public static function listLocations(): array
    {
        if (! class_exists(DB::class)) {
            return [];
        }

        try {
            $rows = DB::table('locations as l')
                ->leftJoin('devices as d', 'd.location_id', '=', 'l.id')
                ->selectRaw('l.id, l.location, COUNT(d.device_id) as device_count, SUM(CASE WHEN d.status = 0 AND d.disabled = 0 AND d.ignore = 0 THEN 1 ELSE 0 END) as down_count')
                ->groupBy('l.id', 'l.location')
                ->orderBy('l.location')
                ->limit(1000)
                ->get();

            $out = [];
            foreach ($rows as $r) {
                $name = trim((string) ($r->location ?? ''));
                if ($name === '') {
                    continue;
                }
                $out[] = [
                    'id' => (int) $r->id,
                    'location' => $name,
                    'device_count' => (int) ($r->device_count ?? 0),
                    'down_count' => (int) ($r->down_count ?? 0),
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Build the full troubleshooting workspace payload for a LibreNMS location ID.
     *
     * @return array<string, mixed>|null
     */
    public static function buildWorkspace(int $locationId, SnapshotStore $store): ?array
    {
        if ($locationId <= 0 || ! class_exists(DB::class)) {
            return null;
        }

        $telemetry = new TelemetryStatus();

        try {
            $locRow = DB::table('locations')->where('id', $locationId)->first(['id', 'location']);
            if ($locRow === null) {
                return null;
            }
            $locationName = (string) ($locRow->location ?? "Location #{$locationId}");

            $devRows = DB::table('devices')
                ->where('location_id', $locationId)
                ->where('disabled', 0)
                ->orderBy('hostname')
                ->limit(500)
                ->get(['device_id', 'hostname', 'sysName', 'ip', 'os', 'hardware', 'type', 'status', 'uptime', 'last_ping_timetaken']);

            $devices = [];
            $deviceIds = [];
            foreach ($devRows as $d) {
                $did = (int) $d->device_id;
                $deviceIds[] = $did;
                $devices[] = [
                    'device_id' => $did,
                    'hostname' => (string) ($d->hostname ?? ''),
                    'sysName' => (string) ($d->sysName ?? ''),
                    'ip' => (string) ($d->ip ?? ''),
                    'os' => (string) ($d->os ?? ''),
                    'hardware' => (string) ($d->hardware ?? ''),
                    'type' => (string) ($d->type ?? 'network'),
                    'status' => (int) ($d->status ?? 1),
                    'uptime' => (int) ($d->uptime ?? 0),
                    'ping_ms' => is_numeric($d->last_ping_timetaken ?? null) ? round((float) $d->last_ping_timetaken, 1) : null,
                ];
            }

            $ports = [];
            $alerts = [];
            $configEvents = [];
            $mtrSnapshots = [];

            if ($deviceIds !== []) {
                // High-utilization or erroring interfaces in this location
                try {
                    $portRows = DB::table('ports as p')
                        ->leftJoin('ports_statistics as ps', 'ps.port_id', '=', 'p.port_id')
                        ->whereIn('p.device_id', $deviceIds)
                        ->where('p.deleted', 0)
                        ->where('p.ifOperStatus', 'up')
                        ->limit(2000)
                        ->get([
                            'p.port_id', 'p.device_id', 'p.ifName', 'p.ifDescr', 'p.ifAlias', 'p.ifSpeed', 'p.ifHighSpeed',
                            'p.ifInOctets_rate', 'p.ifOutOctets_rate',
                            'p.ifInErrors_delta', 'p.ifOutErrors_delta', 'ps.ifInDiscards_delta', 'ps.ifOutDiscards_delta',
                        ]);
                    foreach ($portRows as $p) {
                        $speed = (float) ($p->ifSpeed ?? 0);
                        if ($speed <= 0 && ! empty($p->ifHighSpeed)) {
                            $speed = ((float) $p->ifHighSpeed) * 1_000_000.0;
                        }
                        $inPct = $speed > 0 ? round(min(100.0, (((float) ($p->ifInOctets_rate ?? 0)) * 8.0 / $speed) * 100.0), 1) : 0.0;
                        $outPct = $speed > 0 ? round(min(100.0, (((float) ($p->ifOutOctets_rate ?? 0)) * 8.0 / $speed) * 100.0), 1) : 0.0;
                        $errs = (int) ($p->ifInErrors_delta ?? 0) + (int) ($p->ifOutErrors_delta ?? 0);
                        $discs = (int) ($p->ifInDiscards_delta ?? 0) + (int) ($p->ifOutDiscards_delta ?? 0);

                        if (max($inPct, $outPct) >= 75.0 || $errs > 0 || $discs > 0) {
                            $ports[] = [
                                'port_id' => (int) $p->port_id,
                                'device_id' => (int) $p->device_id,
                                'ifName' => (string) ($p->ifName ?: ($p->ifDescr ?? '')),
                                'ifAlias' => (string) ($p->ifAlias ?? ''),
                                'max_util_pct' => max($inPct, $outPct),
                                'in_util_pct' => $inPct,
                                'out_util_pct' => $outPct,
                                'errors_delta' => $errs,
                                'discards_delta' => $discs,
                            ];
                        }
                    }
                } catch (Throwable $e) {
                    $telemetry->recordFailure('ports', 'Site interface utilization/error telemetry could not be retrieved', $e);
                }

                // Active alerts for devices in this location
                try {
                    $alertRows = DB::table('alerts as a')
                        ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
                        ->whereIn('a.device_id', $deviceIds)
                        ->where('a.state', 1)
                        ->orderByDesc('a.timestamp')
                        ->limit(50)
                        ->get(['a.device_id', 'r.name', 'r.severity', 'a.timestamp']);
                    foreach ($alertRows as $a) {
                        $alerts[] = [
                            'device_id' => (int) $a->device_id,
                            'rule' => (string) ($a->name ?? 'Active Alert'),
                            'severity' => (string) ($a->severity ?? 'warning'),
                            'timestamp' => (string) ($a->timestamp ?? ''),
                        ];
                    }
                } catch (Throwable $e) {
                    $telemetry->recordFailure('alerts', 'Site active alerts could not be retrieved', $e);
                }

                // Recent configuration / Oxidized / reboot changes (last 7 days)
                try {
                    $since = gmdate('Y-m-d H:i:s', time() - 7 * 86400);
                    $evRows = DB::table('eventlog')
                        ->whereIn('device_id', $deviceIds)
                        ->where('datetime', '>=', $since)
                        ->where(static function ($q): void {
                            $q->where('type', 'like', '%config%')
                                ->orWhere('type', 'like', '%oxidized%')
                                ->orWhere('type', '=', 'reboot')
                                ->orWhere('message', 'like', '%config%')
                                ->orWhere('message', 'like', '%changed%')
                                ->orWhere('message', 'like', '%reboot%');
                        })
                        ->orderByDesc('datetime')
                        ->limit(25)
                        ->get(['device_id', 'datetime', 'type', 'message']);
                    foreach ($evRows as $ev) {
                        $configEvents[] = [
                            'device_id' => (int) $ev->device_id,
                            'datetime' => (string) ($ev->datetime ?? ''),
                            'type' => (string) ($ev->type ?? ''),
                            'message' => mb_strimwidth((string) ($ev->message ?? ''), 0, 150, '…'),
                        ];
                    }
                } catch (Throwable $e) {
                    $telemetry->recordFailure('eventlog', 'Recent configuration change events could not be retrieved', $e);
                }

                // Latest MTR snapshots matching devices in this location
                $idSet = array_fill_keys($deviceIds, true);
                foreach ($store->listLatestPerDevice(500) as $snap) {
                    $sdid = isset($snap['device_id']) && is_numeric($snap['device_id']) ? (int) $snap['device_id'] : 0;
                    if ($sdid > 0 && isset($idSet[$sdid])) {
                        $mtrSnapshots[] = $snap;
                    }
                }
            }

            $report = self::assembleSiteReport($locationName, $devices, $ports, $alerts, $configEvents, $mtrSnapshots);
            $report['location_id'] = $locationId;
            $report['telemetry_status'] = $telemetry->toArray();

            return $report;
        } catch (Throwable $e) {
            $telemetry->recordFailure('site_db', 'Site inventory could not be queried from LibreNMS', $e);

            return null;
        }
    }

    /**
     * Pure deterministic site troubleshooting report assembler (unit-testable without DB).
     *
     * @param array<int, array<string, mixed>> $devices
     * @param array<int, array<string, mixed>> $ports
     * @param array<int, array<string, mixed>> $alerts
     * @param array<int, array<string, mixed>> $configEvents
     * @param array<int, array<string, mixed>> $mtrSnapshots
     * @return array<string, mixed>
     */
    public static function assembleSiteReport(
        string $locationName,
        array $devices,
        array $ports = [],
        array $alerts = [],
        array $configEvents = [],
        array $mtrSnapshots = []
    ): array {
        $devById = [];
        $roles = [
            'core' => [],
            'distribution' => [],
            'access' => [],
            'firewall' => [],
            'wan' => [],
            'other' => [],
        ];
        $unreachable = [];
        $lanCount = 0;

        foreach ($devices as $d) {
            $did = (int) ($d['device_id'] ?? 0);
            $role = self::classifyDeviceRole($d);
            $d['role'] = $role;
            $devById[$did] = $d;
            $roles[$role][] = $d;

            if (in_array($role, ['core', 'distribution', 'access'], true)) {
                $lanCount++;
            }
            if (isset($d['status']) && (int) $d['status'] === 0) {
                $unreachable[] = $d;
            }
        }

        $highUtilPorts = [];
        $errorPorts = [];
        foreach ($ports as $p) {
            $did = (int) ($p['device_id'] ?? 0);
            $p['hostname'] = $devById[$did]['hostname'] ?? "Device #{$did}";
            if ((float) ($p['max_util_pct'] ?? 0.0) >= 75.0) {
                $highUtilPorts[] = $p;
            }
            if (((int) ($p['errors_delta'] ?? 0) + (int) ($p['discards_delta'] ?? 0)) > 0) {
                $errorPorts[] = $p;
            }
        }

        usort($highUtilPorts, static fn (array $a, array $b): int => ($b['max_util_pct'] <=> $a['max_util_pct']));
        usort($errorPorts, static fn (array $a, array $b): int => (($b['errors_delta'] + $b['discards_delta']) <=> ($a['errors_delta'] + $a['discards_delta'])));

        foreach ($alerts as &$a) {
            $did = (int) ($a['device_id'] ?? 0);
            $a['hostname'] = $devById[$did]['hostname'] ?? "Device #{$did}";
        }
        unset($a);

        foreach ($configEvents as &$ev) {
            $did = (int) ($ev['device_id'] ?? 0);
            $ev['hostname'] = $devById[$did]['hostname'] ?? "Device #{$did}";
        }
        unset($ev);

        // Build Diagnostic Target -> Result summary rows (matching site triage card)
        $mtrByDevice = [];
        foreach ($mtrSnapshots as $s) {
            $sdid = isset($s['device_id']) && is_numeric($s['device_id']) ? (int) $s['device_id'] : 0;
            if ($sdid > 0 && ! isset($mtrByDevice[$sdid])) {
                $mtrByDevice[$sdid] = $s;
            }
        }

        $diagnosticTargets = [];
        $roleDisplay = [
            'core' => 'Local core',
            'distribution' => 'Distribution switch',
            'firewall' => 'Site / OT firewall',
            'wan' => 'WAN edge',
        ];
        foreach ($roleDisplay as $rKey => $rLabel) {
            if ($roles[$rKey] === []) {
                continue;
            }
            $rep = $roles[$rKey][0];
            $repId = (int) $rep['device_id'];
            $snap = $mtrByDevice[$repId] ?? null;
            $isDown = (int) ($rep['status'] ?? 1) === 0;
            if ($isDown) {
                $resultStr = 'Unreachable';
                $rowStatus = 'degraded';
            } elseif ($snap !== null) {
                $loss = (float) ($snap['end_to_end_loss'] ?? 0.0);
                $rtt = round((float) ($snap['avg_rtt'] ?? 0.0), 1);
                $resultStr = $loss >= 5.0 ? sprintf('%.0f%% loss (%.1f ms)', $loss, $rtt) : "{$rtt} ms";
                $rowStatus = strtolower((string) ($snap['status'] ?? 'healthy'));
            } elseif (isset($rep['ping_ms']) && is_numeric($rep['ping_ms'])) {
                $resultStr = round((float) $rep['ping_ms'], 1).' ms';
                $rowStatus = 'healthy';
            } else {
                $resultStr = 'Reachable';
                $rowStatus = 'healthy';
            }
            $diagnosticTargets[] = [
                'label' => $rLabel,
                'hostname' => (string) ($rep['hostname'] ?? ''),
                'device_id' => $repId,
                'result' => $resultStr,
                'status' => $rowStatus,
            ];
        }

        // Append any non-device / external MTR snapshots included in $mtrSnapshots
        foreach ($mtrSnapshots as $s) {
            $sdid = isset($s['device_id']) && is_numeric($s['device_id']) ? (int) $s['device_id'] : 0;
            if ($sdid === 0) {
                $loss = (float) ($s['end_to_end_loss'] ?? 0.0);
                $rtt = round((float) ($s['avg_rtt'] ?? 0.0), 1);
                $diagnosticTargets[] = [
                    'label' => (string) ($s['label'] ?? ($s['target'] ?? 'External target')),
                    'hostname' => (string) ($s['target'] ?? ''),
                    'device_id' => null,
                    'result' => $loss >= 5.0 ? sprintf('%.0f%% loss (%.1f ms)', $loss, $rtt) : "{$rtt} ms",
                    'status' => strtolower((string) ($s['status'] ?? 'healthy')),
                ];
            }
        }

        // Compute overall site health status
        $siteStatus = 'healthy';
        $unhealthyMtr = count(array_filter($mtrSnapshots, static fn (array $s): bool => in_array(strtolower((string) ($s['status'] ?? 'healthy')), ['degraded', 'unreachable'], true)));
        if (count($unreachable) > 0 || $unhealthyMtr > 0) {
            $siteStatus = 'critical';
        } elseif (count($errorPorts) > 0 || count($alerts) > 0 || count($highUtilPorts) > 0) {
            $siteStatus = 'degraded';
        }

        return [
            'location' => $locationName,
            'status' => $siteStatus,
            'summary' => [
                'total_devices' => count($devices),
                'lan_devices' => $lanCount > 0 ? $lanCount : count($devices),
                'unreachable_count' => count($unreachable),
                'interfaces_with_errors' => count($errorPorts),
                'high_util_interfaces' => count($highUtilPorts),
                'active_alerts_count' => count($alerts),
                'config_changes_7d' => count($configEvents),
                'mtr_results_count' => count($mtrSnapshots),
            ],
            'diagnostic_targets' => $diagnosticTargets,
            'roles' => $roles,
            'unreachable_devices' => $unreachable,
            'active_alerts' => $alerts,
            'high_util_interfaces' => array_slice($highUtilPorts, 0, 20),
            'error_interfaces' => array_slice($errorPorts, 0, 20),
            'config_changes' => $configEvents,
            'mtr_results' => $mtrSnapshots,
        ];
    }

    /**
     * Classify a LibreNMS device into a site architectural role.
     *
     * @param array<string, mixed> $device
     */
    public static function classifyDeviceRole(array $device): string
    {
        $type = strtolower(trim((string) ($device['type'] ?? '')));
        $os = strtolower(trim((string) ($device['os'] ?? '')));
        $text = strtolower(
            (string) ($device['hostname'] ?? '').' '.
            (string) ($device['sysName'] ?? '').' '.
            (string) ($device['hardware'] ?? '').' '.
            $os
        );

        if ($type === 'firewall' || preg_match('/forti|fg-|fw-|firewall|palo|panos|asa|checkpoint/', $text)) {
            return 'firewall';
        }
        if (preg_match('/velo|vce|wan|sdwan|edge|mpls|router|isr|asr|csr/', $text)) {
            return 'wan';
        }
        if (preg_match('/core|os9900|nexus|n9k|cat9500|c9500/', $text)) {
            return 'core';
        }
        if (preg_match('/dist|agg|os6900|cat9300|c9300/', $text)) {
            return 'distribution';
        }
        if ($type === 'network' || preg_match('/acc|sw-|os6860|os6450|os6560|switch|cat2960|c9200/', $text)) {
            return 'access';
        }

        return 'other';
    }
}

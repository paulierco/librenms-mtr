<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\Mtr\Contracts\TelemetryStatus;
use Throwable;

/**
 * Correlates degraded MTR hops with native LibreNMS interface & device telemetry:
 *  - Interface utilization (%), speed, inbound/outbound errors, discards, CRC errors
 *  - Optical RX/TX power (dBm sensors)
 *  - Device CPU utilization & uptime
 *  - Interface status changes & historical eventlog entries
 *  - BGP neighbor status & active LibreNMS alerts
 *  - Explicit `confirmed` vs `inferred` interface-to-hop mapping indicator
 *  - Automated root-cause diagnosis & natural-language troubleshooting narrative
 */
final class LibreNmsMetricsCorrelator
{
    /**
     * Collect live LibreNMS metrics for a device (and optional confirmed port_id)
     * and correlate them against the observed MTR hop metrics.
     *
     * @param array<string, mixed> $hop
     * @return array<string, mixed>|null
     */
    public static function correlateForDevice(int $deviceId, ?int $confirmedPortId = null, array $hop = []): ?array
    {
        if ($deviceId <= 0 || ! class_exists(DB::class)) {
            return null;
        }

        $telemetry = new TelemetryStatus();

        try {
            $device = DB::table('devices')
                ->where('device_id', $deviceId)
                ->first(['device_id', 'hostname', 'uptime', 'status', 'os', 'sysName', 'last_polled']);
            if ($device === null) {
                return null;
            }

            $mapping = 'device_only';
            $portRow = null;

            if ($confirmedPortId !== null && $confirmedPortId > 0) {
                $portRow = DB::table('ports')
                    ->where('port_id', $confirmedPortId)
                    ->where('device_id', $deviceId)
                    ->first();
                if ($portRow !== null) {
                    $mapping = 'confirmed';
                }
            }

            // Fallback: infer busiest active non-loopback transit interface on the device
            if ($portRow === null) {
                $candidates = DB::table('ports')
                    ->where('device_id', $deviceId)
                    ->where('deleted', 0)
                    ->where('ifOperStatus', 'up')
                    ->where('ifSpeed', '>', 0)
                    ->limit(40)
                    ->get();

                $bestScore = -1.0;
                foreach ($candidates as $cand) {
                    $name = strtolower((string) ($cand->ifName ?? ''));
                    if (str_starts_with($name, 'lo') || str_starts_with($name, 'null')) {
                        continue;
                    }
                    $speed = max(1.0, (float) ($cand->ifSpeed ?? 0));
                    $inPct = (((float) ($cand->ifInOctets_rate ?? 0)) * 8.0 / $speed) * 100.0;
                    $outPct = (((float) ($cand->ifOutOctets_rate ?? 0)) * 8.0 / $speed) * 100.0;
                    $errs = (float) ($cand->ifInErrors_delta ?? 0) + (float) ($cand->ifOutErrors_delta ?? 0);
                    $discs = (float) ($cand->ifInDiscards_delta ?? 0) + (float) ($cand->ifOutDiscards_delta ?? 0);
                    $score = max($inPct, $outPct) + ($errs * 10.0) + ($discs * 5.0);
                    if ($score > $bestScore) {
                        $bestScore = $score;
                        $portRow = $cand;
                    }
                }
                if ($portRow !== null) {
                    $mapping = 'inferred';
                }
            }

            $interface = null;
            if ($portRow !== null) {
                $speedBps = (float) ($portRow->ifSpeed ?? 0);
                if ($speedBps <= 0 && ! empty($portRow->ifHighSpeed)) {
                    $speedBps = ((float) $portRow->ifHighSpeed) * 1_000_000.0;
                }
                $inUtil = $speedBps > 0 ? round(min(100.0, (((float) ($portRow->ifInOctets_rate ?? 0)) * 8.0 / $speedBps) * 100.0), 1) : 0.0;
                $outUtil = $speedBps > 0 ? round(min(100.0, (((float) ($portRow->ifOutOctets_rate ?? 0)) * 8.0 / $speedBps) * 100.0), 1) : 0.0;

                // Optional CRC / FCS errors & discard deltas from ports_statistics
                $crcErrors = 0;
                $inDiscardsDelta = 0;
                $outDiscardsDelta = 0;
                try {
                    $stats = DB::table('ports_statistics')->where('port_id', (int) $portRow->port_id)->first();
                    if ($stats !== null) {
                        $crcErrors = (int) ($stats->dot3StatsFCSErrors_delta ?? $stats->dot3StatsFCSErrors ?? 0);
                        $inDiscardsDelta = (int) ($stats->ifInDiscards_delta ?? 0);
                        $outDiscardsDelta = (int) ($stats->ifOutDiscards_delta ?? 0);
                    }
                } catch (Throwable $e) {
                    $telemetry->recordFailure('ports_statistics', 'CRC / FCS error & discard counters could not be retrieved', $e);
                }

                $duplexRaw = strtolower(trim((string) ($portRow->ifDuplex ?? '')));
                $duplexHuman = match (true) {
                    str_contains($duplexRaw, 'full') => 'Full',
                    str_contains($duplexRaw, 'half') => 'Half',
                    $duplexRaw !== '' && $duplexRaw !== 'unknown' => ucfirst($duplexRaw),
                    default => '',
                };
                $speedHuman = self::formatSpeed((int) $speedBps);
                $shortSpeed = str_replace([' Gbps', ' Mbps'], ['G', 'M'], $speedHuman);
                $speedDuplex = $shortSpeed !== ''
                    ? ($duplexHuman !== '' ? "{$shortSpeed} / {$duplexHuman}" : $shortSpeed)
                    : $duplexHuman;

                $interface = [
                    'port_id' => (int) $portRow->port_id,
                    'ifName' => (string) ($portRow->ifName ?? ''),
                    'ifAlias' => (string) ($portRow->ifAlias ?? ''),
                    'oper_status' => (string) ($portRow->ifOperStatus ?? 'unknown'),
                    'admin_status' => (string) ($portRow->ifAdminStatus ?? 'unknown'),
                    'speed_bps' => (int) $speedBps,
                    'speed_human' => $speedHuman,
                    'duplex' => $duplexHuman,
                    'speed_duplex_human' => $speedDuplex,
                    'in_util_pct' => $inUtil,
                    'out_util_pct' => $outUtil,
                    'max_util_pct' => max($inUtil, $outUtil),
                    'in_errors_delta' => (int) ($portRow->ifInErrors_delta ?? 0),
                    'out_errors_delta' => (int) ($portRow->ifOutErrors_delta ?? 0),
                    'in_discards_delta' => $inDiscardsDelta,
                    'out_discards_delta' => $outDiscardsDelta,
                    'crc_errors' => $crcErrors,
                ];
            }

            // Optical RX / TX power (dBm sensors evaluated against applicable LibreNMS sensor limits)
            $optical = self::queryOpticalSensors($deviceId, $interface['ifName'] ?? '');

            // CPU & Memory utilization
            $cpuPct = self::queryCpuUtilization($deviceId);
            $memoryPct = self::queryMemoryUtilization($deviceId);

            // LACP LAG member status & STP topology changes
            $lacp = self::queryLacpStatus($deviceId, $interface['port_id'] ?? null);
            $stp = self::queryStpStatus($deviceId);

            // BGP neighbor status
            $bgp = self::queryBgpStatus($deviceId);

            // Active alerts
            $alerts = self::queryActiveAlerts($deviceId);

            // Recent eventlog & interface status changes (last 24h)
            [$events, $ifChanges] = self::queryRecentEvents($deviceId, $interface['port_id'] ?? null);

            $uptimeSec = (int) ($device->uptime ?? 0);
            $metrics = [
                'device_id' => $deviceId,
                'hostname' => (string) $device->hostname,
                'mapping_confidence' => $mapping,
                'interface' => $interface,
                'optical' => $optical,
                'cpu_pct' => $cpuPct,
                'memory_pct' => $memoryPct,
                'lacp' => $lacp,
                'stp' => $stp,
                'uptime_sec' => $uptimeSec,
                'uptime_human' => self::formatUptime($uptimeSec),
                'interface_status_changes_24h' => $ifChanges,
                'flapping' => $ifChanges >= 3,
                'bgp' => $bgp,
                'active_alerts' => $alerts,
                'recent_events' => $events,
                'telemetry_status' => $telemetry->toArray(),
                'source_measurement_at' => ! empty($device->last_polled) ? (string) $device->last_polled : null,
                'collected_at' => gmdate('c'),
            ];

            $metrics['diagnosis'] = self::diagnose($metrics, $hop);

            return $metrics;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Pure diagnostic correlation engine combining MTR hop degradation with LibreNMS telemetry.
     *
     * @param array<string, mixed> $metrics
     * @param array<string, mixed> $hop
     * @return array{suspected_cause: string, severity: string, narrative: string, findings: array<int, string>}
     */
    public static function diagnose(array $metrics, array $hop = []): array
    {
        $findings = [];
        $cause = 'No local hardware or interface anomaly detected';
        $severity = 'info';

        $mapping = (string) ($metrics['mapping_confidence'] ?? 'device_only');
        $mappingNote = $mapping === 'confirmed'
            ? 'confirmed IP-to-interface mapping'
            : ($mapping === 'inferred' ? 'inferred interface mapping' : 'device-level correlation');

        $iface = is_array($metrics['interface'] ?? null) ? $metrics['interface'] : null;
        $ifLabel = $iface !== null ? ($iface['ifName'].($iface['speed_human'] !== '' ? " ({$iface['speed_human']})" : '')) : 'device';
        $hopLoss = round((float) ($hop['loss'] ?? 0.0), 1);

        // 1. WAN / Interface Congestion (high utilization + discards)
        if ($iface !== null) {
            $maxUtil = (float) ($iface['max_util_pct'] ?? 0.0);
            $outDisc = (int) ($iface['out_discards_delta'] ?? 0);
            $inDisc = (int) ($iface['in_discards_delta'] ?? 0);
            $totalDisc = $outDisc + $inDisc;
            $inErr = (int) ($iface['in_errors_delta'] ?? 0);
            $outErr = (int) ($iface['out_errors_delta'] ?? 0);
            $crc = (int) ($iface['crc_errors'] ?? 0);

            if ($maxUtil >= 85.0) {
                $findings[] = sprintf('Interface %s utilization at %.1f%% (In: %.1f%%, Out: %.1f%%)', $ifLabel, $maxUtil, (float) ($iface['in_util_pct'] ?? 0), (float) ($iface['out_util_pct'] ?? 0));
                $cause = 'WAN / interface congestion';
                $severity = $maxUtil >= 95.0 ? 'critical' : 'warning';
            }
            if ($totalDisc > 0) {
                $findings[] = sprintf('Interface %s discards detected (In: %d, Out: %d)', $ifLabel, $inDisc, $outDisc);
                if ($cause === 'No local hardware or interface anomaly detected') {
                    $cause = 'Interface queue discards / micro-bursts';
                    $severity = 'warning';
                }
            }
            if ($inErr > 0 || $outErr > 0 || $crc > 0) {
                $findings[] = sprintf('Interface %s errors detected (In: %d, Out: %d, CRC: %d)', $ifLabel, $inErr, $outErr, $crc);
                if ($severity !== 'critical') {
                    $cause = 'Physical layer / interface errors (CRC/framing)';
                    $severity = 'critical';
                }
            }
            if (strtolower((string) ($iface['oper_status'] ?? 'up')) !== 'up') {
                $findings[] = sprintf('Interface %s operStatus is %s', $ifLabel, (string) ($iface['oper_status'] ?? 'down'));
                $cause = 'Interface down / flapping';
                $severity = 'critical';
            }
        }

        // 2. Optical RX/TX Power degradation
        $opt = is_array($metrics['optical'] ?? null) ? $metrics['optical'] : null;
        if ($opt !== null && ($opt['status'] ?? 'ok') === 'low_optical_power') {
            $findings[] = sprintf('Low optical power detected (RX: %s dBm, TX: %s dBm)', $opt['rx_dbm'] ?? 'n/a', $opt['tx_dbm'] ?? 'n/a');
            if ($severity !== 'critical') {
                $cause = 'Optical transceiver / fiber signal degradation';
                $severity = 'critical';
            }
        }

        // 3. Router CPU saturation
        $cpu = isset($metrics['cpu_pct']) && is_numeric($metrics['cpu_pct']) ? (float) $metrics['cpu_pct'] : null;
        if ($cpu !== null && $cpu >= 85.0) {
            $findings[] = sprintf('High device CPU utilization (%.1f%%) — may cause ICMP control-plane throttling or slow forwarding', $cpu);
            if ($cause === 'No local hardware or interface anomaly detected') {
                $cause = 'Router CPU saturation';
                $severity = $cpu >= 95.0 ? 'critical' : 'warning';
            }
        }

        // 4. Recent reboot / interface flapping
        $uptime = (int) ($metrics['uptime_sec'] ?? 0);
        if ($uptime > 0 && $uptime < 3600) {
            $findings[] = sprintf('Device rebooted recently (uptime: %s)', (string) ($metrics['uptime_human'] ?? "{$uptime}s"));
            if ($cause === 'No local hardware or interface anomaly detected') {
                $cause = 'Recent device reboot / convergence';
                $severity = 'warning';
            }
        }
        $ifChanges = (int) ($metrics['interface_status_changes_24h'] ?? 0);
        if ($ifChanges >= 3) {
            $findings[] = sprintf('Interface flapping detected (%d status transitions in last 24h)', $ifChanges);
            if ($cause === 'No local hardware or interface anomaly detected') {
                $cause = 'Interface flapping / link instability';
                $severity = 'warning';
            }
        } elseif ($ifChanges >= 2) {
            $findings[] = sprintf('%d interface status change(s) logged in the last 24h', $ifChanges);
        }

        // 4b. Memory saturation, LACP degraded members, STP topology changes & Half-duplex
        $mem = isset($metrics['memory_pct']) && is_numeric($metrics['memory_pct']) ? (float) $metrics['memory_pct'] : null;
        if ($mem !== null && $mem >= 90.0) {
            $findings[] = sprintf('High device memory utilization (%.1f%%)', $mem);
            if ($cause === 'No local hardware or interface anomaly detected') {
                $cause = 'Device memory exhaustion';
                $severity = 'warning';
            }
        }
        $lacp = is_array($metrics['lacp'] ?? null) ? $metrics['lacp'] : null;
        if ($lacp !== null && ! empty($lacp['degraded'])) {
            $findings[] = sprintf('Degraded LACP bundle (%s active members)', (string) ($lacp['label'] ?? 'degraded'));
            if ($severity !== 'critical') {
                $cause = 'LACP bundle member down';
                $severity = 'warning';
            }
        }
        $stp = is_array($metrics['stp'] ?? null) ? $metrics['stp'] : null;
        if ($stp !== null && ! empty($stp['recent_tc'])) {
            $findings[] = sprintf('Recent STP topology change detected (%d total TCs, last %ds ago)', (int) ($stp['topology_changes'] ?? 0), (int) ($stp['time_since_tc_sec'] ?? 0));
            if ($cause === 'No local hardware or interface anomaly detected') {
                $cause = 'STP topology reconvergence';
                $severity = 'warning';
            }
        }
        if ($iface !== null && strtolower((string) ($iface['duplex'] ?? '')) === 'half') {
            $findings[] = sprintf('Interface %s operating at Half Duplex (potential duplex mismatch)', $ifLabel);
            if ($severity !== 'critical') {
                $cause = 'Duplex mismatch (Half Duplex)';
                $severity = 'warning';
            }
        }

        // 5. BGP neighbor instability
        $bgp = is_array($metrics['bgp'] ?? null) ? $metrics['bgp'] : null;
        if ($bgp !== null && (int) ($bgp['down_count'] ?? 0) > 0) {
            $findings[] = sprintf('%d of %d BGP neighbor(s) not established', (int) $bgp['down_count'], (int) ($bgp['total'] ?? 0));
            if ($cause === 'No local hardware or interface anomaly detected') {
                $cause = 'BGP routing instability';
                $severity = 'warning';
            }
        }

        // 6. Active LibreNMS alerts
        $alerts = (array) ($metrics['active_alerts'] ?? []);
        if ($alerts !== []) {
            $ruleNames = array_slice(array_map(static fn (array $a): string => (string) ($a['rule'] ?? 'Alert'), $alerts), 0, 3);
            $findings[] = sprintf('%d active LibreNMS alert(s): %s', count($alerts), implode(', ', $ruleNames));
            if ($cause === 'No local hardware or interface anomaly detected') {
                $cause = 'Active LibreNMS device alert';
                $severity = 'warning';
            }
        }

        // Build concise narrative
        if ($findings === []) {
            $narrative = sprintf(
                'No local interface congestion, errors, optical degradation, or CPU saturation detected on %s (%s). Degradation may originate downstream or on an adjacent carrier segment.',
                (string) ($metrics['hostname'] ?? 'device'),
                $mappingNote
            );
        } else {
            $prefix = $hopLoss > 0
                ? sprintf('MTR packet loss (%.1f%%) coincides with: ', $hopLoss)
                : 'Observed MTR latency/degradation coincides with: ';
            $narrative = $prefix.implode('; ', array_slice($findings, 0, 3)).sprintf(' (%s). %s is a likely cause.', $mappingNote, $cause);
        }

        return [
            'suspected_cause' => $cause,
            'severity' => $severity,
            'narrative' => $narrative,
            'findings' => $findings,
        ];
    }

    public static function formatSpeed(int $bps): string
    {
        if ($bps <= 0) {
            return '';
        }
        if ($bps >= 1_000_000_000) {
            $gbps = $bps / 1_000_000_000;

            return rtrim(rtrim(number_format($gbps, 1), '0'), '.').' Gbps';
        }
        if ($bps >= 1_000_000) {
            return round($bps / 1_000_000).' Mbps';
        }

        return round($bps / 1000).' Kbps';
    }

    public static function formatUptime(int $seconds): string
    {
        if ($seconds <= 0) {
            return 'unknown';
        }
        $days = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $mins = intdiv($seconds % 3600, 60);
        if ($days > 0) {
            return "{$days}d {$hours}h {$mins}m";
        }
        if ($hours > 0) {
            return "{$hours}h {$mins}m";
        }

        return "{$mins}m";
    }

    /** @return array<string, mixed>|null */
    private static function queryOpticalSensors(int $deviceId, string $ifName): ?array
    {
        try {
            $rows = DB::table('sensors')
                ->where('device_id', $deviceId)
                ->where('sensor_class', 'dbm')
                ->limit(20)
                ->get(['sensor_descr', 'sensor_current', 'sensor_limit_low', 'sensor_limit_low_warn']);

            if ($rows->isEmpty()) {
                return null;
            }

            $rx = null;
            $tx = null;
            $low = false;
            $ifNeedle = strtolower(trim($ifName));

            foreach ($rows as $r) {
                $descr = strtolower((string) ($r->sensor_descr ?? ''));
                if ($ifNeedle !== '' && ! str_contains($descr, $ifNeedle) && ($rx !== null && $tx !== null)) {
                    continue;
                }
                $val = is_numeric($r->sensor_current ?? null) ? round((float) $r->sensor_current, 2) : null;
                if ($val === null) {
                    continue;
                }
                if (str_contains($descr, 'rx') || str_contains($descr, 'receive')) {
                    $rx = $val;
                } elseif (str_contains($descr, 'tx') || str_contains($descr, 'transmit')) {
                    $tx = $val;
                }
                $limitLow = is_numeric($r->sensor_limit_low_warn ?? null)
                    ? (float) $r->sensor_limit_low_warn
                    : (is_numeric($r->sensor_limit_low ?? null) ? (float) $r->sensor_limit_low : -22.0);
                if ($val <= $limitLow) {
                    $low = true;
                }
            }

            if ($rx === null && $tx === null) {
                return null;
            }

            return [
                'rx_dbm' => $rx,
                'tx_dbm' => $tx,
                'status' => $low ? 'low_optical_power' : 'ok',
            ];
        } catch (Throwable) {
            return null;
        }
    }

    private static function queryCpuUtilization(int $deviceId): ?float
    {
        try {
            $avg = DB::table('processors')
                ->where('device_id', $deviceId)
                ->avg('processor_usage');

            return is_numeric($avg) ? round((float) $avg, 1) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function queryMemoryUtilization(int $deviceId): ?float
    {
        try {
            $avg = DB::table('mempools')
                ->where('device_id', $deviceId)
                ->avg('mempool_perc');

            return is_numeric($avg) ? round((float) $avg, 1) : null;
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{active_members: int, total_members: int, label: string, degraded: bool}|null */
    private static function queryLacpStatus(int $deviceId, ?int $portId): ?array
    {
        if ($portId === null || $portId <= 0) {
            return null;
        }
        try {
            // Check if portId is itself a LAG (high_port_id) or a member of a LAG (low_port_id)
            $lagId = $portId;
            $parent = DB::table('ports_stack')
                ->where('device_id', $deviceId)
                ->where('low_port_id', $portId)
                ->where('ifStackStatus', 'active')
                ->first(['high_port_id']);
            if ($parent !== null && (int) ($parent->high_port_id ?? 0) > 0) {
                $lagId = (int) $parent->high_port_id;
            }

            $memberIds = DB::table('ports_stack')
                ->where('device_id', $deviceId)
                ->where('high_port_id', $lagId)
                ->where('ifStackStatus', 'active')
                ->pluck('low_port_id')
                ->map(static fn ($id): int => (int) $id)
                ->filter(static fn (int $id): bool => $id > 0)
                ->unique()
                ->values()
                ->all();

            if ($memberIds === []) {
                return null;
            }

            $upCount = DB::table('ports')
                ->whereIn('port_id', $memberIds)
                ->where('ifOperStatus', 'up')
                ->count();
            $total = count($memberIds);

            return [
                'active_members' => (int) $upCount,
                'total_members' => $total,
                'label' => "{$upCount} / {$total}",
                'degraded' => $upCount < $total,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{topology_changes: int, time_since_tc_sec: int, recent_tc: bool}|null */
    private static function queryStpStatus(int $deviceId): ?array
    {
        try {
            $row = DB::table('stp')
                ->where('device_id', $deviceId)
                ->first(['topChanges', 'timeSinceTopologyChange']);
            if ($row === null) {
                return null;
            }
            $tcs = (int) ($row->topChanges ?? 0);
            $since = (int) ($row->timeSinceTopologyChange ?? 0);

            return [
                'topology_changes' => $tcs,
                'time_since_tc_sec' => $since,
                'recent_tc' => $tcs > 0 && $since > 0 && $since <= 3600,
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<string, mixed>|null */
    private static function queryBgpStatus(int $deviceId): ?array
    {
        try {
            $peers = DB::table('bgpPeers')
                ->where('device_id', $deviceId)
                ->limit(50)
                ->get(['bgpPeerIdentifier', 'bgpPeerRemoteAs', 'bgpPeerState']);

            if ($peers->isEmpty()) {
                return null;
            }

            $est = 0;
            $down = [];
            foreach ($peers as $p) {
                $st = strtolower((string) ($p->bgpPeerState ?? ''));
                if ($st === 'established') {
                    $est++;
                } else {
                    $down[] = [
                        'peer' => (string) ($p->bgpPeerIdentifier ?? ''),
                        'asn' => (string) ($p->bgpPeerRemoteAs ?? ''),
                        'state' => (string) ($p->bgpPeerState ?? 'unknown'),
                    ];
                }
            }

            return [
                'total' => $peers->count(),
                'established' => $est,
                'down_count' => count($down),
                'down_peers' => array_slice($down, 0, 5),
            ];
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array<int, array{rule: string, severity: string, timestamp: string}> */
    private static function queryActiveAlerts(int $deviceId): array
    {
        try {
            $rows = DB::table('alerts as a')
                ->leftJoin('alert_rules as r', 'r.id', '=', 'a.rule_id')
                ->where('a.device_id', $deviceId)
                ->where('a.state', 1)
                ->orderByDesc('a.timestamp')
                ->limit(10)
                ->get(['r.name', 'r.severity', 'a.timestamp']);

            $out = [];
            foreach ($rows as $r) {
                $out[] = [
                    'rule' => (string) ($r->name ?? 'Active Alert'),
                    'severity' => (string) ($r->severity ?? 'warning'),
                    'timestamp' => (string) ($r->timestamp ?? ''),
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /** @return array{0: array<int, array{datetime: string, type: string, message: string}>, 1: int} */
    private static function queryRecentEvents(int $deviceId, ?int $portId): array
    {
        try {
            $since = gmdate('Y-m-d H:i:s', time() - 86400);
            $rows = DB::table('eventlog')
                ->where('device_id', $deviceId)
                ->where('datetime', '>=', $since)
                ->orderByDesc('datetime')
                ->limit(10)
                ->get(['datetime', 'type', 'message', 'reference']);

            $events = [];
            $ifChanges = 0;
            foreach ($rows as $r) {
                $type = strtolower((string) ($r->type ?? ''));
                $msg = (string) ($r->message ?? '');
                if ($type === 'interface' || ($portId !== null && (int) ($r->reference ?? 0) === $portId) || str_contains(strtolower($msg), 'ifoperstatus')) {
                    $ifChanges++;
                }
                $events[] = [
                    'datetime' => (string) ($r->datetime ?? ''),
                    'type' => (string) ($r->type ?? ''),
                    'message' => mb_strimwidth($msg, 0, 140, '…'),
                ];
            }

            return [array_slice($events, 0, 6), $ifChanges];
        } catch (Throwable) {
            return [[], 0];
        }
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Zero-migration snapshot store for manual, alert-triggered, and baseline MTR captures.
 * Uses SQLite WAL when `pdo_sqlite` is installed, and automatically falls back to a
 * flock()-protected JSON file store (`storage/app/librenms-mtr/snapshots.json`) on
 * standard LibreNMS servers that only have `pdo_mysql` installed.
 */
final class SnapshotStore
{
    private ?PDO $pdo = null;
    private string $dbPath;
    private string $driver;

    public function __construct(?string $dbPath = null, ?string $forceDriver = null)
    {
        $configured = $dbPath ?? (string) SettingsStore::get('snapshot_db', '');
        if ($configured === '') {
            $base = function_exists('storage_path')
                ? storage_path('app/librenms-mtr')
                : sys_get_temp_dir().'/librenms-mtr';
            $configured = rtrim($base, '/').'/snapshots.sqlite';
        }
        $this->dbPath = $configured;

        if ($forceDriver === 'json') {
            $this->driver = 'json';
        } elseif ($forceDriver === 'sqlite') {
            $this->driver = 'sqlite';
        } else {
            $this->driver = self::hasSqliteDriver() ? 'sqlite' : 'json';
        }
    }

    public static function hasSqliteDriver(): bool
    {
        return class_exists(PDO::class) && in_array('sqlite', PDO::getAvailableDrivers(), true);
    }

    public function activeDriver(): string
    {
        return $this->driver;
    }

    /**
     * Report active storage backend (SQLite WAL vs JSON file fallback), file path, size, and total snapshots.
     *
     * @return array{driver: string, path: string, size_bytes: int, size_human: string, count: int, pdo_sqlite_loaded: bool}
     */
    public function storageInfo(): array
    {
        $path = $this->driver === 'json' ? $this->jsonFilePath() : $this->dbPath;
        $bytes = is_file($path) ? (int) (filesize($path) ?: 0) : 0;
        if ($this->driver === 'sqlite' && is_file($path.'-wal')) {
            $bytes += (int) (filesize($path.'-wal') ?: 0);
        }
        $stats = $this->stats();

        return [
            'driver' => $this->driver,
            'path' => $path,
            'size_bytes' => $bytes,
            'size_human' => self::formatBytes($bytes),
            'count' => (int) ($stats['total'] ?? 0),
            'pdo_sqlite_loaded' => self::hasSqliteDriver(),
        ];
    }

    private static function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }
        if ($bytes < 1048576) {
            return number_format($bytes / 1024, 1).' KB';
        }

        return number_format($bytes / 1048576, 2).' MB';
    }

    /**
     * Save an enriched MTR trace snapshot and prune expired non-baseline rows.
     *
     * @param array<string, mixed> $trace
     */
    public function save(
        ?int $deviceId,
        string $deviceHostname,
        array $trace,
        string $triggerType = 'manual',
        string $triggeredBy = 'system',
        ?string $alertRule = null,
        ?string $note = null
    ): int {
        $summary = is_array($trace['summary'] ?? null) ? $trace['summary'] : [];
        $trigger = in_array($triggerType, ['manual', 'alert', 'baseline', 'scheduled', 'maintenance'], true) ? $triggerType : 'manual';

        $record = [
            'device_id' => $deviceId,
            'device_hostname' => $deviceHostname,
            'target' => (string) ($trace['target'] ?? ''),
            'vantage_id' => (string) ($trace['vantage_id'] ?? 'local'),
            'vantage_name' => (string) ($trace['vantage_name'] ?? 'Local Poller'),
            'protocol' => (string) ($trace['protocol'] ?? 'icmp'),
            'port' => isset($trace['port']) ? (int) $trace['port'] : null,
            'count' => (int) ($trace['count'] ?? 10),
            'status' => (string) ($summary['status'] ?? 'healthy'),
            'end_to_end_loss' => (float) ($summary['end_to_end_loss'] ?? 0.0),
            'avg_rtt' => (float) ($summary['avg_rtt'] ?? 0.0),
            'worst_rtt' => (float) ($summary['worst_rtt'] ?? 0.0),
            'jitter' => (float) ($summary['jitter'] ?? 0.0),
            'hop_count' => (int) ($summary['hop_count'] ?? 0),
            'internal_hops' => (int) ($trace['internal_count'] ?? 0),
            'isp_hops' => (int) ($trace['isp_count'] ?? 0),
            'anomaly_hop' => isset($summary['anomaly_hop']) ? (int) $summary['anomaly_hop'] : null,
            'anomaly_reason' => (string) ($summary['anomaly_reason'] ?? ''),
            'trigger_type' => $trigger,
            'is_baseline' => $trigger === 'baseline' ? 1 : 0,
            'alert_rule' => $alertRule,
            'triggered_by' => $triggeredBy,
            'note' => $note,
            'created_at' => (string) ($trace['captured_at'] ?? gmdate('c')),
        ];

        if ($this->driver === 'json') {
            return $this->jsonSave($record, $trace);
        }

        $pdo = $this->connect();
        $stmt = $pdo->prepare(
            'INSERT INTO mtr_snapshots (
                device_id, device_hostname, target, vantage_id, vantage_name,
                protocol, port, count, status, end_to_end_loss, avg_rtt, worst_rtt,
                jitter, hop_count, internal_hops, isp_hops, anomaly_hop, anomaly_reason,
                trigger_type, is_baseline, alert_rule, triggered_by, note, payload_json, created_at
            ) VALUES (
                :device_id, :device_hostname, :target, :vantage_id, :vantage_name,
                :protocol, :port, :count, :status, :loss, :avg_rtt, :worst_rtt,
                :jitter, :hop_count, :internal_hops, :isp_hops, :anomaly_hop, :anomaly_reason,
                :trigger_type, :is_baseline, :alert_rule, :triggered_by, :note, :payload_json, :created_at
            )'
        );

        $stmt->execute([
            ':device_id' => $record['device_id'],
            ':device_hostname' => $record['device_hostname'],
            ':target' => $record['target'],
            ':vantage_id' => $record['vantage_id'],
            ':vantage_name' => $record['vantage_name'],
            ':protocol' => $record['protocol'],
            ':port' => $record['port'],
            ':count' => $record['count'],
            ':status' => $record['status'],
            ':loss' => $record['end_to_end_loss'],
            ':avg_rtt' => $record['avg_rtt'],
            ':worst_rtt' => $record['worst_rtt'],
            ':jitter' => $record['jitter'],
            ':hop_count' => $record['hop_count'],
            ':internal_hops' => $record['internal_hops'],
            ':isp_hops' => $record['isp_hops'],
            ':anomaly_hop' => $record['anomaly_hop'],
            ':anomaly_reason' => $record['anomaly_reason'],
            ':trigger_type' => $record['trigger_type'],
            ':is_baseline' => $record['is_baseline'],
            ':alert_rule' => $record['alert_rule'],
            ':triggered_by' => $record['triggered_by'],
            ':note' => $record['note'],
            ':payload_json' => json_encode($trace, JSON_UNESCAPED_SLASHES) ?: '{}',
            ':created_at' => $record['created_at'],
        ]);

        $id = (int) $pdo->lastInsertId();
        $this->prune($deviceId);

        return $id;
    }

    /**
     * List snapshots for a specific device (most recent first).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForDevice(int $deviceId, int $limit = 30): array
    {
        $lim = max(1, min(200, $limit));
        if ($this->driver === 'json') {
            $data = $this->jsonRead();
            $rows = array_values(array_filter(
                $data['rows'],
                static fn (array $r): bool => (int) ($r['device_id'] ?? 0) === $deviceId
            ));
            usort($rows, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);

            return array_map(static fn (array $r): array => self::stripPayload($r), array_slice($rows, 0, $lim));
        }

        $pdo = $this->connect();
        $stmt = $pdo->prepare(
            'SELECT id, device_id, device_hostname, target, vantage_id, vantage_name,
                    protocol, port, count, status, end_to_end_loss, avg_rtt, worst_rtt,
                    jitter, hop_count, internal_hops, isp_hops, anomaly_hop, anomaly_reason,
                    trigger_type, is_baseline, alert_rule, triggered_by, note, created_at
             FROM mtr_snapshots
             WHERE device_id = :device_id
             ORDER BY id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':device_id', $deviceId, PDO::PARAM_INT);
        $stmt->bindValue(':limit', $lim, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * List snapshots for a non-LibreNMS external target (most recent first).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForTarget(string $target, int $limit = 50): array
    {
        $lim = max(1, min(200, $limit));
        $needle = strtolower(trim($target));
        if ($needle === '') {
            return [];
        }

        if ($this->driver === 'json') {
            $data = $this->jsonRead();
            $rows = array_values(array_filter(
                $data['rows'],
                static fn (array $r): bool => empty($r['device_id']) && strtolower(trim((string) ($r['target'] ?? ''))) === $needle
            ));
            usort($rows, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);

            return array_map(static fn (array $r): array => self::stripPayload($r), array_slice($rows, 0, $lim));
        }

        $pdo = $this->connect();
        $stmt = $pdo->prepare(
            'SELECT id, device_id, device_hostname, target, vantage_id, vantage_name,
                    protocol, port, count, status, end_to_end_loss, avg_rtt, worst_rtt,
                    jitter, hop_count, internal_hops, isp_hops, anomaly_hop, anomaly_reason,
                    trigger_type, is_baseline, alert_rule, triggered_by, note, created_at
             FROM mtr_snapshots
             WHERE device_id IS NULL AND LOWER(target) = LOWER(:target)
             ORDER BY id DESC
             LIMIT :limit'
        );
        $stmt->bindValue(':target', $target, PDO::PARAM_STR);
        $stmt->bindValue(':limit', $lim, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Latest snapshot per vantage for an external target.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listLatestByVantageForTarget(string $target): array
    {
        $rows = $this->listForTarget($target, 200);
        $byVantage = [];
        foreach ($rows as $r) {
            $vid = (string) ($r['vantage_id'] ?? 'local');
            if (! isset($byVantage[$vid])) {
                $byVantage[$vid] = $r;
            }
        }

        return self::sortRows(array_values($byVantage), 'worst_first');
    }

    /**
     * Analytics payload (Combined Topology + Hop Heatmap + Path Changes) for an external target.
     *
     * @return array{vantage_traces: array<int, array<string, mixed>>, heatmap_runs: array<int, array<string, mixed>>, path_changes: int}
     */
    public function targetAnalytics(string $target, ?string $activeVantageId = null, int $heatmapLimit = 20): array
    {
        $summaryRows = $this->listForTarget($target, 80);

        return $this->buildAnalyticsFromRows($summaryRows, $activeVantageId, $heatmapLimit);
    }

    /**
     * List recent snapshots across the entire fleet (optionally filtered by trigger/status).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRecent(int $limit = 50, ?string $triggerType = null, ?string $status = null): array
    {
        $lim = max(1, min(200, $limit));
        if ($this->driver === 'json') {
            $data = $this->jsonRead();
            $rows = array_values(array_filter($data['rows'], static function (array $r) use ($triggerType, $status): bool {
                if ($triggerType !== null && in_array($triggerType, ['manual', 'alert', 'baseline'], true) && ($r['trigger_type'] ?? '') !== $triggerType) {
                    return false;
                }
                if ($status !== null && in_array($status, ['healthy', 'warning', 'degraded', 'unreachable'], true) && ($r['status'] ?? '') !== $status) {
                    return false;
                }

                return true;
            }));
            usort($rows, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);

            return array_map(static fn (array $r): array => self::stripPayload($r), array_slice($rows, 0, $lim));
        }

        $pdo = $this->connect();
        $where = [];
        $params = [];

        if ($triggerType !== null && in_array($triggerType, ['manual', 'alert', 'baseline'], true)) {
            $where[] = 'trigger_type = :trigger_type';
            $params[':trigger_type'] = $triggerType;
        }
        if ($status !== null && in_array($status, ['healthy', 'warning', 'degraded', 'unreachable'], true)) {
            $where[] = 'status = :status';
            $params[':status'] = $status;
        }

        $sql = 'SELECT id, device_id, device_hostname, target, vantage_id, vantage_name,
                       protocol, port, count, status, end_to_end_loss, avg_rtt, worst_rtt,
                       jitter, hop_count, internal_hops, isp_hops, anomaly_hop, anomaly_reason,
                       trigger_type, is_baseline, alert_rule, triggered_by, note, created_at
                FROM mtr_snapshots';
        if ($where !== []) {
            $sql .= ' WHERE '.implode(' AND ', $where);
        }
        $sql .= ' ORDER BY id DESC LIMIT :limit';

        $stmt = $pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v, PDO::PARAM_STR);
        }
        $stmt->bindValue(':limit', $lim, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Return the latest snapshot per (device, vantage) pair for the Multi-Vantage Fleet Leaderboard.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listLatestPerDevice(int $limit = 200, ?string $status = null, ?string $vantageId = null): array
    {
        $all = $this->listRecent(500, null, null);
        $latestByKey = [];

        foreach ($all as $row) {
            $vId = (string) ($row['vantage_id'] ?? 'local');
            if ($vantageId !== null && $vantageId !== '' && $vId !== $vantageId) {
                continue;
            }
            $devId = $row['device_id'] ?? null;
            $devKey = ($devId !== null && $devId !== '')
                ? 'dev:'.((int) $devId)
                : 'tgt:'.((string) ($row['target'] ?? ''));
            $key = $devKey.'|v:'.$vId;

            // listRecent() is ordered newest-first, so first occurrence wins.
            if (! isset($latestByKey[$key])) {
                $latestByKey[$key] = $row;
            }
        }

        $rows = array_values($latestByKey);
        if ($status !== null && in_array($status, ['healthy', 'warning', 'degraded', 'unreachable'], true)) {
            $rows = array_values(array_filter($rows, static fn (array $r): bool => ($r['status'] ?? '') === $status));
        }

        return array_slice($rows, 0, max(1, min(500, $limit)));
    }

    /**
     * Return the latest snapshot per vantage for a single device (for the Multi-Vantage Summary Strip).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listLatestByVantageForDevice(int $deviceId): array
    {
        $rows = $this->listForDevice($deviceId, 200);
        $byVantage = [];
        foreach ($rows as $r) {
            $vid = (string) ($r['vantage_id'] ?? 'local');
            if (! isset($byVantage[$vid])) {
                $byVantage[$vid] = $r;
            }
        }

        return self::sortRows(array_values($byVantage), 'worst_first');
    }

    /**
     * Pivot latest (device x vantage) snapshots into a single-row-per-device Matrix
     * with one cell per vantage and worst-case aggregate metrics for Worst->Best sorting.
     *
     * @param array<int, array<string, mixed>> $perDeviceVantageRows
     * @return array<int, array<string, mixed>>
     */
    public static function buildDeviceMatrix(array $perDeviceVantageRows): array
    {
        $rank = static fn (string $st): int => match ($st) {
            'unreachable' => 4,
            'degraded' => 3,
            'warning' => 2,
            default => 1,
        };

        $byDevice = [];
        foreach ($perDeviceVantageRows as $r) {
            $devId = $r['device_id'] ?? null;
            $key = ($devId !== null && $devId !== '')
                ? 'dev:'.((int) $devId)
                : 'tgt:'.((string) ($r['target'] ?? ''));

            if (! isset($byDevice[$key])) {
                $byDevice[$key] = [
                    'id' => (int) ($r['id'] ?? 0),
                    'device_id' => $devId !== null && $devId !== '' ? (int) $devId : null,
                    'device_hostname' => (string) ($r['device_hostname'] ?? $r['target'] ?? ''),
                    'target' => (string) ($r['target'] ?? ''),
                    'protocol' => (string) ($r['protocol'] ?? 'icmp'),
                    'status' => (string) ($r['status'] ?? 'healthy'),
                    'end_to_end_loss' => (float) ($r['end_to_end_loss'] ?? 0.0),
                    'avg_rtt' => (float) ($r['avg_rtt'] ?? 0.0),
                    'jitter' => (float) ($r['jitter'] ?? 0.0),
                    'created_at' => (string) ($r['created_at'] ?? ''),
                    'anomaly_reason' => (string) ($r['anomaly_reason'] ?? ''),
                    'cells' => [],
                ];
            }

            $vid = (string) ($r['vantage_id'] ?? 'local');
            $byDevice[$key]['cells'][$vid] = $r;

            // Track worst status & peak metrics across pollers for accurate Worst->Best sorting
            $cur = &$byDevice[$key];
            if ($rank((string) ($r['status'] ?? 'healthy')) > $rank($cur['status'])) {
                $cur['status'] = (string) ($r['status'] ?? 'healthy');
                $cur['anomaly_reason'] = (string) ($r['anomaly_reason'] ?? '');
            }
            $cur['end_to_end_loss'] = max($cur['end_to_end_loss'], (float) ($r['end_to_end_loss'] ?? 0.0));
            $cur['avg_rtt'] = max($cur['avg_rtt'], (float) ($r['avg_rtt'] ?? 0.0));
            $cur['jitter'] = max($cur['jitter'], (float) ($r['jitter'] ?? 0.0));
            if ((int) ($r['id'] ?? 0) > $cur['id']) {
                $cur['id'] = (int) ($r['id'] ?? 0);
                $cur['created_at'] = (string) ($r['created_at'] ?? '');
            }
            unset($cur);
        }

        return array_values($byDevice);
    }

    /**
     * Build device analytics payload for the Combined Multi-Vantage Topology Graph
     * and the PingPlotter-style Hop x Time Heatmap.
     *
     * @return array{vantage_traces: array<int, array<string, mixed>>, heatmap_runs: array<int, array<string, mixed>>, path_changes: int}
     */
    public function deviceAnalytics(int $deviceId, ?string $activeVantageId = null, int $heatmapLimit = 20): array
    {
        $summaryRows = $this->listForDevice($deviceId, 80);

        return $this->buildAnalyticsFromRows($summaryRows, $activeVantageId, $heatmapLimit);
    }

    /**
     * @param array<int, array<string, mixed>> $summaryRows
     * @return array{vantage_traces: array<int, array<string, mixed>>, heatmap_runs: array<int, array<string, mixed>>, path_changes: int}
     */
    private function buildAnalyticsFromRows(array $summaryRows, ?string $activeVantageId, int $heatmapLimit): array
    {
        $latestByVantage = [];
        $heatmapIds = [];

        foreach ($summaryRows as $r) {
            $vid = (string) ($r['vantage_id'] ?? 'local');
            $id = (int) ($r['id'] ?? 0);
            if (! isset($latestByVantage[$vid])) {
                $latestByVantage[$vid] = $id;
            }
            if (($activeVantageId === null || $activeVantageId === '' || $vid === $activeVantageId) && count($heatmapIds) < $heatmapLimit) {
                $heatmapIds[] = $id;
            }
        }

        $vantageTraces = [];
        foreach ($latestByVantage as $id) {
            $full = $this->find($id);
            if ($full !== null && is_array($full['payload']['hops'] ?? null)) {
                $vantageTraces[] = [
                    'snapshot_id' => $id,
                    'vantage_id' => (string) ($full['vantage_id'] ?? 'local'),
                    'vantage_name' => (string) ($full['vantage_name'] ?? 'Local Poller'),
                    'status' => (string) ($full['status'] ?? 'healthy'),
                    'avg_rtt' => (float) ($full['avg_rtt'] ?? 0.0),
                    'end_to_end_loss' => (float) ($full['end_to_end_loss'] ?? 0.0),
                    'captured_at' => (string) ($full['created_at'] ?? ''),
                    'hops' => $full['payload']['hops'],
                ];
            }
        }

        $heatmapRuns = [];
        $pathChangeEvents = [];
        $prevHash = null;
        $prevFull = null;
        $pathChanges = 0;
        // Chronological order (oldest -> newest) for heatmap & path-change counting
        foreach (array_reverse($heatmapIds) as $id) {
            $full = $this->find($id);
            if ($full === null || ! is_array($full['payload']['hops'] ?? null)) {
                continue;
            }
            $hops = $full['payload']['hops'];
            $hash = (string) ($full['payload']['path_hash'] ?? MtrRunner::computePathHash($hops));
            $changed = ($prevHash !== null && $hash !== $prevHash);
            if ($changed && $prevFull !== null) {
                $pathChanges++;
                $prevHops = is_array($prevFull['payload']['hops'] ?? null) ? $prevFull['payload']['hops'] : [];
                $prevByHop = [];
                foreach ($prevHops as $ph) {
                    $prevByHop[(int) ($ph['hop'] ?? 0)] = $ph;
                }
                $currByHop = [];
                foreach ($hops as $ch) {
                    $currByHop[(int) ($ch['hop'] ?? 0)] = $ch;
                }
                $maxH = max(
                    $prevByHop !== [] ? max(array_keys($prevByHop)) : 0,
                    $currByHop !== [] ? max(array_keys($currByHop)) : 0
                );
                $changedHops = [];
                for ($hi = 1; $hi <= $maxH; $hi++) {
                    $pIp = (string) ($prevByHop[$hi]['ip'] ?? '');
                    $cIp = (string) ($currByHop[$hi]['ip'] ?? '');
                    if ($pIp !== $cIp) {
                        $changedHops[] = [
                            'hop' => $hi,
                            'from_host' => (string) ($prevByHop[$hi]['host'] ?? '—'),
                            'to_host' => (string) ($currByHop[$hi]['host'] ?? '—'),
                        ];
                    }
                }
                $pathChangeEvents[] = [
                    'timestamp' => (string) ($full['created_at'] ?? ''),
                    'vantage_id' => (string) ($full['vantage_id'] ?? 'local'),
                    'vantage_name' => (string) ($full['vantage_name'] ?? 'Local Poller'),
                    'prev_snapshot_id' => (int) ($prevFull['id'] ?? 0),
                    'snapshot_id' => $id,
                    'rtt_delta_ms' => round(((float) ($full['avg_rtt'] ?? 0.0)) - ((float) ($prevFull['avg_rtt'] ?? 0.0)), 1),
                    'changed_hops' => array_slice($changedHops, 0, 5),
                ];
            }
            $prevHash = $hash;
            $prevFull = $full;

            $heatmapRuns[] = [
                'id' => $id,
                'created_at' => (string) ($full['created_at'] ?? ''),
                'status' => (string) ($full['status'] ?? 'healthy'),
                'path_hash' => $hash,
                'path_changed' => $changed,
                'hops' => array_map(static fn (array $h): array => [
                    'hop' => (int) ($h['hop'] ?? 0),
                    'host' => (string) ($h['host'] ?? '???'),
                    'ip' => (string) ($h['ip'] ?? ''),
                    'avg' => (float) ($h['avg'] ?? 0.0),
                    'loss' => (float) ($h['loss'] ?? 0.0),
                    'is_timeout' => ! empty($h['is_timeout']),
                ], $hops),
            ];
        }

        // ECMP / Multi-Path Flow Variance detection across runs
        $ipsPerHop = [];
        $hostsPerHop = [];
        foreach ($heatmapRuns as $run) {
            foreach ((array) ($run['hops'] ?? []) as $h) {
                $hn = (int) ($h['hop'] ?? 0);
                $ip = trim((string) ($h['ip'] ?? ''));
                if ($hn <= 0 || $ip === '') {
                    continue;
                }
                $ipsPerHop[$hn][$ip] = true;
                $hostsPerHop[$hn][$ip] = (string) ($h['host'] ?? $ip);
            }
        }
        $ecmpHops = [];
        $ecmpHopNumbers = [];
        foreach ($ipsPerHop as $hn => $ipMap) {
            if (count($ipMap) >= 2) {
                $ecmpHopNumbers[$hn] = true;
                $ecmpHops[] = [
                    'hop' => $hn,
                    'path_count' => count($ipMap),
                    'ips' => array_keys($ipMap),
                    'hosts' => array_values($hostsPerHop[$hn]),
                ];
            }
        }
        foreach ($pathChangeEvents as &$ev) {
            $chList = (array) ($ev['changed_hops'] ?? []);
            $allEcmp = $chList !== [];
            foreach ($chList as $ch) {
                if (! isset($ecmpHopNumbers[(int) ($ch['hop'] ?? 0)])) {
                    $allEcmp = false;
                    break;
                }
            }
            $ev['is_ecmp_only'] = $allEcmp && count($heatmapRuns) >= 3;
        }
        unset($ev);

        return [
            'vantage_traces' => $vantageTraces,
            'heatmap_runs' => $heatmapRuns,
            'path_changes' => $pathChanges,
            'path_change_events' => array_reverse($pathChangeEvents),
            'ecmp_hops' => $ecmpHops,
        ];
    }

    /**
     * Build a 7d / 30d / 90d SLA & ISP Escalation report grouped by (device, vantage).
     *
     * @param array<int, int>|null $deviceIds Optional allowlist of LibreNMS device IDs (e.g., from a Device Group)
     * @return array<int, array<string, mixed>>
     */
    public function buildSlaReport(
        int $days = 7,
        ?string $vantageId = null,
        ?array $deviceIds = null,
        ?string $search = null,
        bool $onlyExternal = false
    ): array {
        $windowDays = max(1, min(365, $days));
        $cutoff = gmdate('c', time() - ($windowDays * 86400));
        $recent = $this->listRecent(500, null, null);
        $needle = strtolower(trim((string) ($search ?? '')));
        $devIdSet = $deviceIds !== null ? array_flip(array_map('intval', $deviceIds)) : null;

        $buckets = [];
        foreach (array_reverse($recent) as $r) {
            if ((string) ($r['created_at'] ?? '') < $cutoff) {
                continue;
            }
            $vid = (string) ($r['vantage_id'] ?? 'local');
            if ($vantageId !== null && $vantageId !== '' && $vid !== $vantageId) {
                continue;
            }

            $devId = $r['device_id'] ?? null;
            $hasDevId = ($devId !== null && $devId !== '');
            if ($onlyExternal) {
                if ($hasDevId) {
                    continue;
                }
            } elseif ($devIdSet !== null) {
                if (! $hasDevId || ! isset($devIdSet[(int) $devId])) {
                    continue;
                }
            }

            if ($needle !== '') {
                $hay = strtolower((string) ($r['device_hostname'] ?? '').' '.(string) ($r['target'] ?? ''));
                if (! str_contains($hay, $needle)) {
                    continue;
                }
            }

            $key = ($hasDevId ? 'dev:'.((int) $devId) : 'tgt:'.((string) ($r['target'] ?? ''))).'|v:'.$vid;

            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'device_id' => $devId !== null && $devId !== '' ? (int) $devId : null,
                    'device_hostname' => (string) ($r['device_hostname'] ?? $r['target'] ?? ''),
                    'target' => (string) ($r['target'] ?? ''),
                    'vantage_id' => $vid,
                    'vantage_name' => (string) ($r['vantage_name'] ?? $vid),
                    'rtts' => [],
                    'losses' => [],
                    'healthy_count' => 0,
                    'samples' => 0,
                    'maintenance_skipped' => 0,
                    'worst_status' => 'healthy',
                    'path_changes' => 0,
                    'prev_hash' => null,
                    'last_captured' => (string) ($r['created_at'] ?? ''),
                ];
            }

            $b = &$buckets[$key];
            if (strtolower((string) ($r['trigger_type'] ?? '')) === 'maintenance') {
                $b['maintenance_skipped']++;
                unset($b);
                continue;
            }
            $b['samples']++;
            $b['rtts'][] = (float) ($r['avg_rtt'] ?? 0.0);
            $b['losses'][] = (float) ($r['end_to_end_loss'] ?? 0.0);
            $st = (string) ($r['status'] ?? 'healthy');
            if ($st === 'healthy') {
                $b['healthy_count']++;
            }
            $rank = static fn (string $s): int => match ($s) {
                'unreachable' => 4, 'degraded' => 3, 'warning' => 2, default => 1
            };
            if ($rank($st) > $rank($b['worst_status'])) {
                $b['worst_status'] = $st;
            }
            $b['last_captured'] = (string) ($r['created_at'] ?? '');

            // Path change detection via hydrated payload hash
            $full = $this->find((int) ($r['id'] ?? 0));
            if ($full !== null && is_array($full['payload']['hops'] ?? null)) {
                $hash = (string) ($full['payload']['path_hash'] ?? MtrRunner::computePathHash($full['payload']['hops']));
                if ($b['prev_hash'] !== null && $hash !== $b['prev_hash']) {
                    $b['path_changes']++;
                }
                $b['prev_hash'] = $hash;
            }
            unset($b);
        }

        $report = [];
        foreach ($buckets as $b) {
            if ($b['samples'] === 0) {
                continue;
            }
            $rtts = $b['rtts'];
            sort($rtts);
            $n = count($rtts);
            $avgRtt = $n > 0 ? round(array_sum($rtts) / $n, 2) : 0.0;
            $p95 = self::percentile($rtts, 95);
            $p99 = self::percentile($rtts, 99);
            $avgLoss = $n > 0 ? round(array_sum($b['losses']) / $n, 2) : 0.0;
            $maxLoss = $n > 0 ? round(max($b['losses']), 1) : 0.0;
            $healthyPct = $b['samples'] > 0 ? round(($b['healthy_count'] / $b['samples']) * 100, 1) : 0.0;

            $report[] = [
                'device_id' => $b['device_id'],
                'device_hostname' => $b['device_hostname'],
                'target' => $b['target'],
                'vantage_id' => $b['vantage_id'],
                'vantage_name' => $b['vantage_name'],
                'samples' => $b['samples'],
                'maintenance_skipped' => $b['maintenance_skipped'],
                'healthy_pct' => $healthyPct,
                'avg_rtt' => $avgRtt,
                'p95_rtt' => $p95,
                'p99_rtt' => $p99,
                'avg_loss' => $avgLoss,
                'max_loss' => $maxLoss,
                'path_changes' => $b['path_changes'],
                'worst_status' => $b['worst_status'],
                'last_captured' => $b['last_captured'],
            ];
        }

        // Sort worst SLA first
        usort($report, static fn (array $a, array $b): int => ($a['healthy_pct'] <=> $b['healthy_pct'])
            ?: ($b['avg_loss'] <=> $a['avg_loss'])
            ?: ($b['p95_rtt'] <=> $a['p95_rtt']));

        return $report;
    }

    /**
     * @param array<int, float> $sorted
     */
    public static function percentile(array $sorted, float $p): float
    {
        $n = count($sorted);
        if ($n === 0) {
            return 0.0;
        }
        $idx = (int) ceil(($p / 100.0) * $n) - 1;
        $idx = max(0, min($n - 1, $idx));

        return round((float) $sorted[$idx], 2);
    }

    /**
     * Sort snapshot rows by health quality (worst_first / best_first) or metric.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    public static function sortRows(array $rows, string $sort = 'worst_first'): array
    {
        $severityRank = static function (array $r): int {
            return match ((string) ($r['status'] ?? 'healthy')) {
                'unreachable' => 4,
                'degraded' => 3,
                'warning' => 2,
                default => 1,
            };
        };

        usort($rows, static function (array $a, array $b) use ($sort, $severityRank): int {
            $sevA = $severityRank($a);
            $sevB = $severityRank($b);
            $lossA = (float) ($a['end_to_end_loss'] ?? 0.0);
            $lossB = (float) ($b['end_to_end_loss'] ?? 0.0);
            $rttA = (float) ($a['avg_rtt'] ?? 0.0);
            $rttB = (float) ($b['avg_rtt'] ?? 0.0);
            $jitA = (float) ($a['jitter'] ?? 0.0);
            $jitB = (float) ($b['jitter'] ?? 0.0);
            $idA = (int) ($a['id'] ?? 0);
            $idB = (int) ($b['id'] ?? 0);

            return match ($sort) {
                'best_first' => ($sevA <=> $sevB)
                    ?: ($lossA <=> $lossB)
                    ?: ($rttA <=> $rttB)
                    ?: ($jitA <=> $jitB)
                    ?: ($idB <=> $idA),
                'loss_desc' => ($lossB <=> $lossA) ?: ($rttB <=> $rttA) ?: ($idB <=> $idA),
                'loss_asc' => ($lossA <=> $lossB) ?: ($rttA <=> $rttB) ?: ($idB <=> $idA),
                'rtt_desc' => ($rttB <=> $rttA) ?: ($lossB <=> $lossA) ?: ($idB <=> $idA),
                'rtt_asc' => ($rttA <=> $rttB) ?: ($lossA <=> $lossB) ?: ($idB <=> $idA),
                'jitter_desc' => ($jitB <=> $jitA) ?: ($rttB <=> $rttA) ?: ($idB <=> $idA),
                'newest' => ($idB <=> $idA),
                default => ($sevB <=> $sevA) // worst_first
                    ?: ($lossB <=> $lossA)
                    ?: ($rttB <=> $rttA)
                    ?: ($jitB <=> $jitA)
                    ?: ($idB <=> $idA),
            };
        });

        return $rows;
    }

    /**
     * Fetch a single snapshot with its decoded full trace payload.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        if ($this->driver === 'json') {
            $data = $this->jsonRead();
            foreach ($data['rows'] as $row) {
                if ((int) ($row['id'] ?? 0) === $id) {
                    return $row;
                }
            }

            return null;
        }

        $pdo = $this->connect();
        $stmt = $pdo->prepare('SELECT * FROM mtr_snapshots WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (! is_array($row)) {
            return null;
        }
        $payload = json_decode((string) ($row['payload_json'] ?? '{}'), true);
        $row['payload'] = is_array($payload) ? $payload : [];
        unset($row['payload_json']);

        return $row;
    }

    public function setBaseline(int $id, bool $isBaseline, ?int $deviceId = null): bool
    {
        if ($this->driver === 'json') {
            return $this->jsonMutate(static function (array &$data) use ($id, $isBaseline, $deviceId): bool {
                foreach ($data['rows'] as &$row) {
                    if ((int) ($row['id'] ?? 0) === $id && ($deviceId === null || (int) ($row['device_id'] ?? 0) === $deviceId)) {
                        $row['is_baseline'] = $isBaseline ? 1 : 0;
                        if ($isBaseline) {
                            $row['trigger_type'] = 'baseline';
                        }

                        return true;
                    }
                }

                return false;
            });
        }

        $pdo = $this->connect();
        $sql = 'UPDATE mtr_snapshots SET is_baseline = :b, trigger_type = CASE WHEN :b2 = 1 THEN \'baseline\' ELSE trigger_type END WHERE id = :id';
        $params = [':b' => $isBaseline ? 1 : 0, ':b2' => $isBaseline ? 1 : 0, ':id' => $id];
        if ($deviceId !== null) {
            $sql .= ' AND device_id = :device_id';
            $params[':device_id'] = $deviceId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    public function delete(int $id, ?int $deviceId = null): bool
    {
        if ($this->driver === 'json') {
            return $this->jsonMutate(static function (array &$data) use ($id, $deviceId): bool {
                $before = count($data['rows']);
                $data['rows'] = array_values(array_filter(
                    $data['rows'],
                    static fn (array $r): bool => ! ((int) ($r['id'] ?? 0) === $id && ($deviceId === null || (int) ($r['device_id'] ?? 0) === $deviceId))
                ));

                return count($data['rows']) < $before;
            });
        }

        $pdo = $this->connect();
        $sql = 'DELETE FROM mtr_snapshots WHERE id = :id';
        $params = [':id' => $id];
        if ($deviceId !== null) {
            $sql .= ' AND device_id = :device_id';
            $params[':device_id'] = $deviceId;
        }
        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);

        return $stmt->rowCount() > 0;
    }

    /**
     * Purge snapshots for a specific (device or external target, vantage) scope.
     * When $onlyUnhealthy is true, removes only warning/degraded/unreachable rows.
     */
    public function purgeForScope(?int $deviceId, string $target, string $vantageId, bool $onlyUnhealthy = false): int
    {
        if ($this->driver === 'json') {
            $removed = 0;
            $this->jsonMutate(static function (array &$data) use ($deviceId, $target, $vantageId, $onlyUnhealthy, &$removed): bool {
                $before = count($data['rows']);
                $data['rows'] = array_values(array_filter($data['rows'], static function (array $r) use ($deviceId, $target, $vantageId, $onlyUnhealthy): bool {
                    $matchesVantage = (string) ($r['vantage_id'] ?? 'local') === $vantageId;
                    $matchesTarget = $deviceId !== null
                        ? (int) ($r['device_id'] ?? 0) === $deviceId
                        : (empty($r['device_id']) && strtolower((string) ($r['target'] ?? '')) === strtolower($target));
                    if (! $matchesVantage || ! $matchesTarget) {
                        return true;
                    }
                    if ($onlyUnhealthy && (string) ($r['status'] ?? 'healthy') === 'healthy') {
                        return true;
                    }

                    return false;
                }));
                $removed = $before - count($data['rows']);

                return $removed > 0;
            });

            return $removed;
        }

        $pdo = $this->connect();
        $where = ['vantage_id = :vantage'];
        $params = [':vantage' => $vantageId];

        if ($deviceId !== null) {
            $where[] = 'device_id = :device_id';
            $params[':device_id'] = $deviceId;
        } else {
            $where[] = 'device_id IS NULL';
            $where[] = 'LOWER(target) = LOWER(:target)';
            $params[':target'] = $target;
        }

        if ($onlyUnhealthy) {
            $where[] = "status != 'healthy'";
        }

        $stmt = $pdo->prepare('DELETE FROM mtr_snapshots WHERE '.implode(' AND ', $where));
        $stmt->execute($params);

        return $stmt->rowCount();
    }

    /**
     * Compare two snapshots hop-by-hop (path divergence, latency delta, loss delta).
     *
     * @param array<string, mixed> $baseSnapshot
     * @param array<string, mixed> $compareSnapshot
     * @return array<string, mixed>
     */
    public static function diff(array $baseSnapshot, array $compareSnapshot): array
    {
        $baseHops = is_array($baseSnapshot['payload']['hops'] ?? null) ? $baseSnapshot['payload']['hops'] : [];
        $cmpHops = is_array($compareSnapshot['payload']['hops'] ?? null) ? $compareSnapshot['payload']['hops'] : [];

        $maxLen = max(count($baseHops), count($cmpHops));
        $rows = [];
        $pathChanged = false;

        for ($i = 0; $i < $maxLen; $i++) {
            $a = $baseHops[$i] ?? null;
            $b = $cmpHops[$i] ?? null;
            $ipA = is_array($a) ? (string) ($a['ip'] ?? '') : '';
            $ipB = is_array($b) ? (string) ($b['ip'] ?? '') : '';
            $changed = ($ipA !== $ipB);
            if ($changed) {
                $pathChanged = true;
            }

            $avgA = is_array($a) ? (float) ($a['avg'] ?? 0.0) : null;
            $avgB = is_array($b) ? (float) ($b['avg'] ?? 0.0) : null;
            $lossA = is_array($a) ? (float) ($a['loss'] ?? 0.0) : null;
            $lossB = is_array($b) ? (float) ($b['loss'] ?? 0.0) : null;

            $rows[] = [
                'hop' => $i + 1,
                'path_changed' => $changed,
                'base_host' => is_array($a) ? (string) ($a['host'] ?? '???') : '—',
                'base_ip' => $ipA,
                'base_avg' => $avgA,
                'base_loss' => $lossA,
                'compare_host' => is_array($b) ? (string) ($b['host'] ?? '???') : '—',
                'compare_ip' => $ipB,
                'compare_avg' => $avgB,
                'compare_loss' => $lossB,
                'rtt_delta_ms' => ($avgA !== null && $avgB !== null) ? round($avgB - $avgA, 2) : null,
                'loss_delta_pct' => ($lossA !== null && $lossB !== null) ? round($lossB - $lossA, 1) : null,
            ];
        }

        return [
            'base_id' => (int) ($baseSnapshot['id'] ?? 0),
            'compare_id' => (int) ($compareSnapshot['id'] ?? 0),
            'base_created_at' => (string) ($baseSnapshot['created_at'] ?? ''),
            'compare_created_at' => (string) ($compareSnapshot['created_at'] ?? ''),
            'path_changed' => $pathChanged,
            'end_to_end_rtt_delta_ms' => round((float) ($compareSnapshot['avg_rtt'] ?? 0.0) - (float) ($baseSnapshot['avg_rtt'] ?? 0.0), 2),
            'end_to_end_loss_delta_pct' => round((float) ($compareSnapshot['end_to_end_loss'] ?? 0.0) - (float) ($baseSnapshot['end_to_end_loss'] ?? 0.0), 1),
            'rows' => $rows,
        ];
    }

    /**
     * Fleet summary metrics for the Overview dashboard.
     *
     * @return array<string, int>
     */
    public function stats(): array
    {
        if ($this->driver === 'json') {
            $data = $this->jsonRead();
            $total = count($data['rows']);
            $alerts = 0;
            $baselines = 0;
            $degraded = 0;
            foreach ($data['rows'] as $r) {
                if (($r['trigger_type'] ?? '') === 'alert') {
                    $alerts++;
                }
                if (! empty($r['is_baseline'])) {
                    $baselines++;
                }
                if (in_array((string) ($r['status'] ?? ''), ['degraded', 'unreachable'], true)) {
                    $degraded++;
                }
            }

            return [
                'total' => $total,
                'alert_captures' => $alerts,
                'baselines' => $baselines,
                'degraded' => $degraded,
            ];
        }

        $pdo = $this->connect();
        $row = $pdo->query(
            "SELECT
                COUNT(*) AS total,
                SUM(CASE WHEN trigger_type = 'alert' THEN 1 ELSE 0 END) AS alert_captures,
                SUM(CASE WHEN is_baseline = 1 THEN 1 ELSE 0 END) AS baselines,
                SUM(CASE WHEN status IN ('degraded', 'unreachable') THEN 1 ELSE 0 END) AS degraded
             FROM mtr_snapshots"
        )->fetch(PDO::FETCH_ASSOC);

        return [
            'total' => (int) ($row['total'] ?? 0),
            'alert_captures' => (int) ($row['alert_captures'] ?? 0),
            'baselines' => (int) ($row['baselines'] ?? 0),
            'degraded' => (int) ($row['degraded'] ?? 0),
        ];
    }

    /**
     * Prune expired non-baseline snapshots and enforce per-device cap.
     */
    public function prune(?int $deviceId = null): void
    {
        if ($this->driver === 'json') {
            return; // Pruned atomically during jsonSave().
        }

        try {
            $pdo = $this->connect();
            $retentionDays = SettingsStore::clampInt((int) SettingsStore::get('snapshot_retention_days', 30), 1, 365);
            $cutoff = gmdate('c', time() - ($retentionDays * 86400));

            $stmt = $pdo->prepare('DELETE FROM mtr_snapshots WHERE is_baseline = 0 AND created_at < :cutoff');
            $stmt->execute([':cutoff' => $cutoff]);

            if ($deviceId !== null) {
                $maxPerDevice = SettingsStore::clampInt((int) SettingsStore::get('snapshot_max_per_device', 100), 10, 1000);
                $capStmt = $pdo->prepare(
                    'DELETE FROM mtr_snapshots
                     WHERE device_id = :dev AND is_baseline = 0
                       AND id NOT IN (
                           SELECT id FROM mtr_snapshots
                           WHERE device_id = :dev2 AND is_baseline = 0
                           ORDER BY id DESC LIMIT :lim
                       )'
                );
                $capStmt->bindValue(':dev', $deviceId, PDO::PARAM_INT);
                $capStmt->bindValue(':dev2', $deviceId, PDO::PARAM_INT);
                $capStmt->bindValue(':lim', $maxPerDevice, PDO::PARAM_INT);
                $capStmt->execute();
            }
        } catch (Throwable) {
            // Non-fatal
        }
    }

    private function jsonFilePath(): string
    {
        if ($this->dbPath === ':memory:') {
            return sys_get_temp_dir().'/librenms-mtr-mem-'.getmypid().'.json';
        }
        if (str_ends_with($this->dbPath, '.sqlite')) {
            return substr($this->dbPath, 0, -7).'.json';
        }
        if (str_ends_with($this->dbPath, '.json')) {
            return $this->dbPath;
        }

        return $this->dbPath.'.json';
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $trace
     */
    private function jsonSave(array $record, array $trace): int
    {
        $newId = 0;
        $retentionDays = SettingsStore::clampInt((int) SettingsStore::get('snapshot_retention_days', 30), 1, 365);
        $maxPerDevice = SettingsStore::clampInt((int) SettingsStore::get('snapshot_max_per_device', 100), 10, 1000);
        $cutoff = gmdate('c', time() - ($retentionDays * 86400));

        $this->jsonMutate(static function (array &$data) use ($record, $trace, &$newId, $cutoff, $maxPerDevice): bool {
            $newId = ((int) ($data['next_id'] ?? 1));
            $data['next_id'] = $newId + 1;
            $record['id'] = $newId;
            $record['payload'] = $trace;
            $data['rows'][] = $record;

            // Prune expired non-baselines
            $data['rows'] = array_values(array_filter(
                $data['rows'],
                static fn (array $r): bool => ! empty($r['is_baseline']) || (string) ($r['created_at'] ?? '') >= $cutoff
            ));

            // Cap per device (non-baselines)
            $devId = $record['device_id'];
            if ($devId !== null) {
                $devNonBaseIds = [];
                foreach ($data['rows'] as $r) {
                    if ((int) ($r['device_id'] ?? 0) === (int) $devId && empty($r['is_baseline'])) {
                        $devNonBaseIds[] = (int) $r['id'];
                    }
                }
                if (count($devNonBaseIds) > $maxPerDevice) {
                    rsort($devNonBaseIds);
                    $keep = array_flip(array_slice($devNonBaseIds, 0, $maxPerDevice));
                    $data['rows'] = array_values(array_filter(
                        $data['rows'],
                        static fn (array $r): bool => (int) ($r['device_id'] ?? 0) !== (int) $devId
                            || ! empty($r['is_baseline'])
                            || isset($keep[(int) $r['id']])
                    ));
                }
            }

            return true;
        });

        return $newId;
    }

    /** @return array{next_id: int, rows: array<int, array<string, mixed>>} */
    private function jsonRead(): array
    {
        $path = $this->jsonFilePath();
        if (! is_file($path)) {
            return ['next_id' => 1, 'rows' => []];
        }
        $fp = @fopen($path, 'rb');
        if ($fp === false) {
            return ['next_id' => 1, 'rows' => []];
        }
        flock($fp, LOCK_SH);
        $raw = stream_get_contents($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        $decoded = json_decode((string) $raw, true);
        if (! is_array($decoded) || ! isset($decoded['rows']) || ! is_array($decoded['rows'])) {
            return ['next_id' => 1, 'rows' => []];
        }

        return [
            'next_id' => max(1, (int) ($decoded['next_id'] ?? (count($decoded['rows']) + 1))),
            'rows' => $decoded['rows'],
        ];
    }

    /**
     * @param callable(array<string, mixed>&): bool $fn
     */
    private function jsonMutate(callable $fn): bool
    {
        $path = $this->jsonFilePath();
        $dir = dirname($path);
        if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
            throw new RuntimeException("Unable to create MTR snapshot directory: {$dir}");
        }

        $fp = @fopen($path, 'c+b');
        if ($fp === false) {
            throw new RuntimeException("Unable to open MTR snapshot store: {$path}");
        }

        flock($fp, LOCK_EX);
        rewind($fp);
        $raw = stream_get_contents($fp);
        $decoded = json_decode((string) $raw, true);
        $data = (is_array($decoded) && isset($decoded['rows']) && is_array($decoded['rows']))
            ? ['next_id' => max(1, (int) ($decoded['next_id'] ?? 1)), 'rows' => $decoded['rows']]
            : ['next_id' => 1, 'rows' => []];

        $changed = $fn($data);
        if ($changed) {
            rewind($fp);
            ftruncate($fp, 0);
            fwrite($fp, json_encode($data, JSON_UNESCAPED_SLASHES) ?: '{"next_id":1,"rows":[]}');
            fflush($fp);
        }
        flock($fp, LOCK_UN);
        fclose($fp);

        return $changed;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function stripPayload(array $row): array
    {
        unset($row['payload'], $row['payload_json']);

        return $row;
    }

    private function connect(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        if ($this->dbPath !== ':memory:') {
            $dir = dirname($this->dbPath);
            if (! is_dir($dir) && ! @mkdir($dir, 0775, true) && ! is_dir($dir)) {
                throw new RuntimeException("Unable to create MTR snapshot directory: {$dir}");
            }
        }

        $pdo = new PDO('sqlite:'.$this->dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec('PRAGMA synchronous = NORMAL;');
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS mtr_snapshots (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                device_id INTEGER NULL,
                device_hostname TEXT NOT NULL DEFAULT "",
                target TEXT NOT NULL,
                vantage_id TEXT NOT NULL DEFAULT "local",
                vantage_name TEXT NOT NULL DEFAULT "Local Poller",
                protocol TEXT NOT NULL DEFAULT "icmp",
                port INTEGER NULL,
                count INTEGER NOT NULL DEFAULT 10,
                status TEXT NOT NULL DEFAULT "healthy",
                end_to_end_loss REAL NOT NULL DEFAULT 0.0,
                avg_rtt REAL NOT NULL DEFAULT 0.0,
                worst_rtt REAL NOT NULL DEFAULT 0.0,
                jitter REAL NOT NULL DEFAULT 0.0,
                hop_count INTEGER NOT NULL DEFAULT 0,
                internal_hops INTEGER NOT NULL DEFAULT 0,
                isp_hops INTEGER NOT NULL DEFAULT 0,
                anomaly_hop INTEGER NULL,
                anomaly_reason TEXT NOT NULL DEFAULT "",
                trigger_type TEXT NOT NULL DEFAULT "manual",
                is_baseline INTEGER NOT NULL DEFAULT 0,
                alert_rule TEXT NULL,
                triggered_by TEXT NOT NULL DEFAULT "system",
                note TEXT NULL,
                payload_json TEXT NOT NULL,
                created_at TEXT NOT NULL
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_device_id ON mtr_snapshots (device_id, id DESC)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_trigger ON mtr_snapshots (trigger_type, id DESC)');

        return $this->pdo = $pdo;
    }
}

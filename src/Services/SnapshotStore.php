<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Multi-backend snapshot store for manual, alert-triggered, scheduled, and baseline MTR captures.
 * Supports:
 *  - SQLite WAL (default for single-server LibreNMS installs when `pdo_sqlite` is loaded)
 *  - JSON file fallback (`flock()`-protected, zero extra extensions)
 *  - MySQL / MariaDB (optional enterprise backend sharing LibreNMS's database for multi-web-node HA,
 *    indexed queries, hourly/daily aggregated rollups, baseline cleanup, and storage quotas)
 */
final class SnapshotStore
{
    private ?PDO $pdo = null;
    private ?PDO $externalPdo = null;
    private string $dbPath;
    private string $driver;
    private bool $schemaReady = false;

    public function __construct(?string $dbPath = null, ?string $forceDriver = null, ?PDO $externalPdo = null)
    {
        $this->externalPdo = $externalPdo;
        $configured = $dbPath ?? (string) SettingsStore::get('snapshot_db', '');
        if ($configured === '') {
            $base = function_exists('storage_path')
                ? storage_path('app/librenms-mtr')
                : sys_get_temp_dir().'/librenms-mtr';
            $configured = rtrim($base, '/').'/snapshots.sqlite';
        }
        $this->dbPath = $configured;

        $wanted = $forceDriver !== null
            ? strtolower(trim($forceDriver))
            : SettingsStore::normalizeStorageDriver((string) SettingsStore::get('storage_driver', 'auto'));

        if ($wanted === 'json') {
            $this->driver = 'json';
        } elseif ($wanted === 'mysql') {
            $this->driver = ($externalPdo !== null || self::hasMysqlConnection()) ? 'mysql' : (self::hasSqliteDriver() ? 'sqlite' : 'json');
        } elseif ($wanted === 'sqlite') {
            $this->driver = self::hasSqliteDriver() ? 'sqlite' : 'json';
        } else {
            $this->driver = self::hasSqliteDriver() ? 'sqlite' : 'json';
        }
    }

    public static function hasSqliteDriver(): bool
    {
        return class_exists(PDO::class) && in_array('sqlite', PDO::getAvailableDrivers(), true);
    }

    public static function hasMysqlConnection(): bool
    {
        if (! class_exists(DB::class)) {
            return false;
        }
        try {
            $pdo = DB::connection()->getPdo();

            return $pdo instanceof PDO && in_array(strtolower((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME)), ['mysql', 'mariadb'], true);
        } catch (Throwable) {
            return false;
        }
    }

    public function activeDriver(): string
    {
        return $this->driver;
    }

    /**
     * Build a compact indexed test profile key (e.g. `icmp:64B:tos0`, `tcp443:1472B:tos184`).
     *
     * @param array<string, mixed> $trace
     */
    public static function computeTestProfile(array $trace): string
    {
        $proto = strtolower((string) ($trace['protocol'] ?? 'icmp'));
        $port = ($proto === 'tcp' && ! empty($trace['port'])) ? (string) ((int) $trace['port']) : '';
        $size = ! empty($trace['packet_size']) ? ((int) $trace['packet_size']).'B' : '64B';
        $tos = (int) ($trace['tos'] ?? 0);

        return substr($proto.$port.':'.$size.':tos'.$tos, 0, 64);
    }

    /**
     * Report active storage backend (MySQL/MariaDB, SQLite WAL, or JSON file fallback),
     * path/database info, size, raw snapshot count, and rollup count.
     *
     * @return array{driver: string, path: string, size_bytes: int, size_human: string, count: int, rollup_count: int, pdo_sqlite_loaded: bool, mysql_available: bool}
     */
    public function storageInfo(): array
    {
        $stats = $this->stats();
        $rollupCount = 0;

        if ($this->driver === 'mysql') {
            $bytes = 0;
            $dbName = 'librenms';
            try {
                $pdo = $this->connect();
                $dbName = (string) ($pdo->query('SELECT DATABASE()')->fetchColumn() ?: 'librenms');
                $stmt = $pdo->prepare(
                    "SELECT COALESCE(SUM(DATA_LENGTH + INDEX_LENGTH), 0)
                     FROM information_schema.TABLES
                     WHERE TABLE_SCHEMA = :db AND TABLE_NAME IN ('mtr_snapshots', 'mtr_rollups')"
                );
                $stmt->execute([':db' => $dbName]);
                $bytes = (int) $stmt->fetchColumn();
                $rollupCount = (int) $pdo->query('SELECT COUNT(*) FROM mtr_rollups')->fetchColumn();
            } catch (Throwable) {
                // Non-fatal
            }

            return [
                'driver' => 'mysql',
                'path' => 'MySQL/MariaDB ('.$dbName.'.mtr_snapshots + mtr_rollups)',
                'size_bytes' => $bytes,
                'size_human' => self::formatBytes($bytes),
                'count' => (int) ($stats['total'] ?? 0),
                'rollup_count' => $rollupCount,
                'pdo_sqlite_loaded' => self::hasSqliteDriver(),
                'mysql_available' => true,
            ];
        }

        $path = $this->driver === 'json' ? $this->jsonFilePath() : $this->dbPath;
        $bytes = is_file($path) ? (int) (filesize($path) ?: 0) : 0;
        if ($this->driver === 'sqlite') {
            if (is_file($path.'-wal')) {
                $bytes += (int) (filesize($path.'-wal') ?: 0);
            }
            try {
                $rollupCount = (int) $this->connect()->query('SELECT COUNT(*) FROM mtr_rollups')->fetchColumn();
            } catch (Throwable) {
                $rollupCount = 0;
            }
        }

        return [
            'driver' => $this->driver,
            'path' => $path,
            'size_bytes' => $bytes,
            'size_human' => self::formatBytes($bytes),
            'count' => (int) ($stats['total'] ?? 0),
            'rollup_count' => $rollupCount,
            'pdo_sqlite_loaded' => self::hasSqliteDriver(),
            'mysql_available' => self::hasMysqlConnection(),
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
            'test_profile' => self::computeTestProfile($trace),
            'path_hash' => (string) ($trace['path_hash'] ?? MtrRunner::computePathHash((array) ($trace['hops'] ?? []))),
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
                protocol, port, test_profile, path_hash, count, status, end_to_end_loss, avg_rtt, worst_rtt,
                jitter, hop_count, internal_hops, isp_hops, anomaly_hop, anomaly_reason,
                trigger_type, is_baseline, alert_rule, triggered_by, note, payload_json, created_at
            ) VALUES (
                :device_id, :device_hostname, :target, :vantage_id, :vantage_name,
                :protocol, :port, :test_profile, :path_hash, :count, :status, :loss, :avg_rtt, :worst_rtt,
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
            ':test_profile' => $record['test_profile'],
            ':path_hash' => $record['path_hash'],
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
        $this->recordRollup($record);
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
     * Return the latest snapshot per (device/target, vantage) WITH hydrated `payload` (hops + summary)
     * for fleet-wide Root Cause Analysis & incident correlation.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listLatestDetailedPerDevice(int $limit = 250, ?int $windowMinutes = null): array
    {
        $latest = $this->listLatestPerDevice($limit, null, null);
        $cutoff = ($windowMinutes !== null && $windowMinutes > 0) ? (time() - ($windowMinutes * 60)) : null;
        $detailed = [];

        foreach ($latest as $row) {
            if ($cutoff !== null) {
                $ts = strtotime((string) ($row['created_at'] ?? ''));
                if ($ts !== false && $ts < $cutoff) {
                    continue;
                }
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $full = $this->find($id);
            if ($full !== null) {
                $detailed[] = $full;
            }
        }

        return $detailed;
    }

    /**
     * Return recent snapshots WITH hydrated `payload` (hops + summary) for Global Hop Explorer
     * and historical Layer 3 dependency analysis.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listDetailedRecent(int $limit = 400, ?int $days = null): array
    {
        $recent = $this->listRecent($limit, null, null);
        $cutoff = ($days !== null && $days > 0) ? (time() - ($days * 86400)) : null;
        $detailed = [];

        foreach ($recent as $row) {
            if ($cutoff !== null) {
                $ts = strtotime((string) ($row['created_at'] ?? ''));
                if ($ts !== false && $ts < $cutoff) {
                    continue;
                }
            }
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $full = $this->find($id);
            if ($full !== null) {
                $detailed[] = $full;
            }
        }

        return $detailed;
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
     * Compute adaptive statistical baseline (rolling median, MAD, P95/P99, time-of-day,
     * route length, known ASNs, and per-hop deltas) for a specific target + probe + protocol profile.
     *
     * @param array<string, mixed> $profile Optional protocol/port/ip_version/tos/packet_size filter
     * @return array<string, mixed>
     */
    public function historicalBaselineStats(
        ?int $deviceId,
        string $target,
        string $vantageId = 'local',
        int $sampleLimit = 30,
        array $profile = [],
        ?int $hourUtc = null
    ): array {
        $rows = ($deviceId !== null && $deviceId > 0)
            ? $this->listForDevice($deviceId, $sampleLimit * 3)
            : $this->listForTarget($target, $sampleLimit * 3);

        $detailed = [];
        foreach ($rows as $r) {
            if ((string) ($r['vantage_id'] ?? 'local') !== $vantageId) {
                continue;
            }
            $id = (int) ($r['id'] ?? 0);
            if ($id > 0 && count($detailed) < 15) {
                $full = $this->find($id);
                if ($full !== null) {
                    $detailed[] = $full;
                    continue;
                }
            }
            $detailed[] = $r;
            if (count($detailed) >= $sampleLimit * 2) {
                break;
            }
        }

        $effectiveProfile = array_merge($profile, ['target' => $target, 'vantage_id' => $vantageId]);

        return AdaptiveBaselineEngine::computeBaseline($detailed, $effectiveProfile, $hourUtc);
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
        $chronologicalRuns = [];
        // Chronological order (oldest -> newest) for heatmap & multi-level route fingerprint analysis
        foreach (array_reverse($heatmapIds) as $id) {
            $full = $this->find($id);
            if ($full === null || ! is_array($full['payload']['hops'] ?? null)) {
                continue;
            }
            $hops = $full['payload']['hops'];
            $fp = RouteFingerprintAnalyzer::fingerprint($hops);
            $chronologicalRuns[] = [
                'id' => $id,
                'created_at' => (string) ($full['created_at'] ?? ''),
                'vantage_id' => (string) ($full['vantage_id'] ?? 'local'),
                'vantage_name' => (string) ($full['vantage_name'] ?? 'Local Poller'),
                'avg_rtt' => (float) ($full['avg_rtt'] ?? 0.0),
                'hops' => $hops,
            ];
            $heatmapRuns[] = [
                'id' => $id,
                'created_at' => (string) ($full['created_at'] ?? ''),
                'status' => (string) ($full['status'] ?? 'healthy'),
                'path_hash' => $fp['strict_hash'],
                'normalized_path_hash' => $fp['normalized_hash'],
                'path_changed' => false,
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

        $routeAnalysis = RouteFingerprintAnalyzer::analyzeHistory($chronologicalRuns);
        $changedIds = [];
        foreach ($routeAnalysis['events'] as $ev) {
            if (empty($ev['is_ecmp_only'])) {
                $changedIds[(int) ($ev['snapshot_id'] ?? 0)] = true;
            }
        }
        foreach ($heatmapRuns as &$hr) {
            $hr['path_changed'] = isset($changedIds[(int) $hr['id']]);
        }
        unset($hr);

        $adaptiveRows = array_values(array_filter(
            $summaryRows,
            static fn (array $r): bool => $activeVantageId === null || $activeVantageId === '' || (string) ($r['vantage_id'] ?? 'local') === $activeVantageId
        ));

        return [
            'vantage_traces' => $vantageTraces,
            'heatmap_runs' => $heatmapRuns,
            'path_changes' => $routeAnalysis['real_change_count'],
            'transient_ignored_count' => $routeAnalysis['transient_ignored_count'],
            'path_change_events' => $routeAnalysis['events'],
            'ecmp_hops' => $routeAnalysis['expected_ecmp_hops'],
            'fingerprint_history' => $routeAnalysis['fingerprint_history'],
            'multi_vantage_correlation' => MtrRunner::correlateMultiVantage($vantageTraces),
            'adaptive_series' => AdaptiveBaselineEngine::buildAdaptiveSeries($adaptiveRows),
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

        $telemetryComparison = self::buildTelemetryComparison($baseSnapshot, $compareSnapshot);

        return [
            'base_id' => (int) ($baseSnapshot['id'] ?? 0),
            'compare_id' => (int) ($compareSnapshot['id'] ?? 0),
            'base_created_at' => (string) ($baseSnapshot['created_at'] ?? ''),
            'compare_created_at' => (string) ($compareSnapshot['created_at'] ?? ''),
            'path_changed' => $pathChanged,
            'end_to_end_rtt_delta_ms' => round((float) ($compareSnapshot['avg_rtt'] ?? 0.0) - (float) ($baseSnapshot['avg_rtt'] ?? 0.0), 2),
            'end_to_end_loss_delta_pct' => round((float) ($compareSnapshot['end_to_end_loss'] ?? 0.0) - (float) ($baseSnapshot['end_to_end_loss'] ?? 0.0), 1),
            'telemetry_comparison' => $telemetryComparison,
            'rows' => $rows,
        ];
    }

    /**
     * 3.4: Compare preserved before-incident vs during-incident telemetry across two snapshots
     * (end-to-end loss, average latency, LACP active members, CRC errors, uplink utilization,
     * STP topology changes, and optical RX power) and highlight what changed.
     *
     * @param array<string, mixed> $baseSnapshot
     * @param array<string, mixed> $compareSnapshot
     * @return array{rows: array<int, array<string, mixed>>, changed_count: int, worsened_metrics: array<int, string>}
     */
    public static function buildTelemetryComparison(array $baseSnapshot, array $compareSnapshot): array
    {
        $extract = static function (array $snap): array {
            $payload = is_array($snap['payload'] ?? null) ? $snap['payload'] : [];
            $it = is_array($payload['incident_telemetry'] ?? null) ? $payload['incident_telemetry'] : [];
            $hc = is_array($it['device_health_card'] ?? null) ? $it['device_health_card'] : [];
            $ifc = is_array($hc['interface'] ?? null) ? $hc['interface'] : [];
            $lacp = is_array($hc['lacp'] ?? null) ? $hc['lacp'] : null;
            $stp = is_array($hc['stp'] ?? null) ? $hc['stp'] : null;
            $opt = is_array($hc['optical'] ?? null) ? $hc['optical'] : null;

            return [
                'loss' => round((float) ($snap['end_to_end_loss'] ?? ($payload['summary']['end_to_end_loss'] ?? 0.0)), 1),
                'rtt' => round((float) ($snap['avg_rtt'] ?? ($payload['summary']['avg_rtt'] ?? 0.0)), 1),
                'lacp_active' => $lacp !== null && isset($lacp['active_members']) ? (int) $lacp['active_members'] : null,
                'lacp_total' => $lacp !== null && isset($lacp['total_members']) ? (int) $lacp['total_members'] : null,
                'lacp_label' => $lacp !== null && isset($lacp['label']) ? (string) $lacp['label'] : null,
                'crc' => isset($ifc['crc_errors']) && is_numeric($ifc['crc_errors']) ? (int) $ifc['crc_errors'] : null,
                'util' => isset($ifc['max_util_pct']) && is_numeric($ifc['max_util_pct']) ? round((float) $ifc['max_util_pct'], 1) : null,
                'stp_tc' => $stp !== null && isset($stp['topology_changes']) ? (int) $stp['topology_changes'] : null,
                'rx_dbm' => $opt !== null && isset($opt['rx_dbm']) && is_numeric($opt['rx_dbm']) ? round((float) $opt['rx_dbm'], 1) : null,
            ];
        };

        $a = $extract($baseSnapshot);
        $b = $extract($compareSnapshot);

        $rows = [];
        $worsened = [];

        $addRow = static function (string $metric, string $before, string $during, bool $changed, bool $isWorse) use (&$rows, &$worsened): void {
            $rows[] = [
                'metric' => $metric,
                'before' => $before,
                'during' => $during,
                'changed' => $changed,
                'worsened' => $isWorse,
            ];
            if ($isWorse) {
                $worsened[] = "{$metric}: {$before} -> {$during}";
            }
        };

        $addRow('End-to-end loss', $a['loss'].'%', $b['loss'].'%', $a['loss'] !== $b['loss'], $b['loss'] > $a['loss']);
        $addRow('Average latency', $a['rtt'].' ms', $b['rtt'].' ms', abs($b['rtt'] - $a['rtt']) >= 0.5, ($b['rtt'] - $a['rtt']) >= max(5.0, $a['rtt'] * 0.25));

        if ($a['lacp_label'] !== null || $b['lacp_label'] !== null) {
            $bLacp = $a['lacp_label'] ?? '—';
            $dLacp = $b['lacp_label'] ?? '—';
            $worse = ($a['lacp_active'] !== null && $b['lacp_active'] !== null && $b['lacp_active'] < $a['lacp_active'])
                || ($b['lacp_active'] !== null && $b['lacp_total'] !== null && $b['lacp_active'] < $b['lacp_total']);
            $addRow('LACP active members', $bLacp, $dLacp, $bLacp !== $dLacp, $worse);
        }
        if ($a['crc'] !== null || $b['crc'] !== null) {
            $addRow('CRC error delta', $a['crc'] !== null ? number_format($a['crc']) : '—', $b['crc'] !== null ? number_format($b['crc']) : '—', $a['crc'] !== $b['crc'], ($b['crc'] ?? 0) > ($a['crc'] ?? 0));
        }
        if ($a['util'] !== null || $b['util'] !== null) {
            $addRow('Uplink utilization', $a['util'] !== null ? $a['util'].'%' : '—', $b['util'] !== null ? $b['util'].'%' : '—', $a['util'] !== $b['util'], ($b['util'] ?? 0.0) >= 80.0 && ($b['util'] ?? 0.0) > ($a['util'] ?? 0.0));
        }
        if ($a['stp_tc'] !== null || $b['stp_tc'] !== null) {
            $addRow('STP topology changes', $a['stp_tc'] !== null ? (string) $a['stp_tc'] : '—', $b['stp_tc'] !== null ? (string) $b['stp_tc'] : '—', $a['stp_tc'] !== $b['stp_tc'], ($b['stp_tc'] ?? 0) > ($a['stp_tc'] ?? 0));
        }
        if ($a['rx_dbm'] !== null || $b['rx_dbm'] !== null) {
            $addRow('Optical RX power', $a['rx_dbm'] !== null ? $a['rx_dbm'].' dBm' : '—', $b['rx_dbm'] !== null ? $b['rx_dbm'].' dBm' : '—', $a['rx_dbm'] !== $b['rx_dbm'], $a['rx_dbm'] !== null && $b['rx_dbm'] !== null && ($a['rx_dbm'] - $b['rx_dbm']) >= 3.0);
        }

        return [
            'rows' => $rows,
            'changed_count' => count(array_filter($rows, static fn (array $r): bool => $r['changed'])),
            'worsened_metrics' => $worsened,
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
     * Upsert hourly and daily aggregated metrics into `mtr_rollups`.
     *
     * @param array<string, mixed> $record
     */
    private function recordRollup(array $record): void
    {
        if ($this->driver === 'json') {
            return;
        }
        try {
            $pdo = $this->connect();
            $ts = strtotime((string) ($record['created_at'] ?? '')) ?: time();
            $devId = $record['device_id'] ?? null;
            $target = (string) ($record['target'] ?? '');
            $vantageId = (string) ($record['vantage_id'] ?? 'local');
            $scopeKey = ($devId !== null && $devId !== '') ? ('dev:'.((int) $devId)) : ('tgt:'.strtolower($target));
            $isMaint = strtolower((string) ($record['trigger_type'] ?? '')) === 'maintenance';
            $isHealthy = (! $isMaint && (string) ($record['status'] ?? 'healthy') === 'healthy') ? 1 : 0;
            $sampleInc = $isMaint ? 0 : 1;
            $maintInc = $isMaint ? 1 : 0;
            $rtt = (float) ($record['avg_rtt'] ?? 0.0);
            $loss = (float) ($record['end_to_end_loss'] ?? 0.0);
            $status = $isMaint ? 'healthy' : (string) ($record['status'] ?? 'healthy');

            $buckets = [
                'hourly' => gmdate('Y-m-d H:00:00', $ts),
                'daily' => gmdate('Y-m-d 00:00:00', $ts),
            ];

            foreach ($buckets as $granularity => $bucketStart) {
                $sel = $pdo->prepare(
                    'SELECT id, samples, healthy_samples, maintenance_samples, avg_rtt, min_rtt, max_rtt, avg_loss, max_loss, worst_status
                     FROM mtr_rollups
                     WHERE granularity = :g AND bucket_start = :b AND scope_key = :sk AND vantage_id = :v
                     LIMIT 1'
                );
                $sel->execute([':g' => $granularity, ':b' => $bucketStart, ':sk' => $scopeKey, ':v' => $vantageId]);
                $existing = $sel->fetch(PDO::FETCH_ASSOC);

                if (is_array($existing)) {
                    $oldN = (int) $existing['samples'];
                    $newN = $oldN + $sampleInc;
                    $newAvgRtt = $sampleInc > 0 ? round((($oldN * (float) $existing['avg_rtt']) + $rtt) / max(1, $newN), 2) : (float) $existing['avg_rtt'];
                    $newMinRtt = $sampleInc > 0 ? ($oldN > 0 ? min((float) $existing['min_rtt'], $rtt) : $rtt) : (float) $existing['min_rtt'];
                    $newMaxRtt = $sampleInc > 0 ? max((float) $existing['max_rtt'], $rtt) : (float) $existing['max_rtt'];
                    $newAvgLoss = $sampleInc > 0 ? round((($oldN * (float) $existing['avg_loss']) + $loss) / max(1, $newN), 2) : (float) $existing['avg_loss'];
                    $newMaxLoss = $sampleInc > 0 ? max((float) $existing['max_loss'], $loss) : (float) $existing['max_loss'];
                    $newWorst = self::worseStatus((string) $existing['worst_status'], $status);

                    $upd = $pdo->prepare(
                        'UPDATE mtr_rollups SET
                            samples = :samples, healthy_samples = :healthy, maintenance_samples = :maint,
                            avg_rtt = :avg_rtt, min_rtt = :min_rtt, max_rtt = :max_rtt,
                            avg_loss = :avg_loss, max_loss = :max_loss, worst_status = :worst
                         WHERE id = :id'
                    );
                    $upd->execute([
                        ':samples' => $newN,
                        ':healthy' => ((int) $existing['healthy_samples']) + $isHealthy,
                        ':maint' => ((int) $existing['maintenance_samples']) + $maintInc,
                        ':avg_rtt' => $newAvgRtt,
                        ':min_rtt' => $newMinRtt,
                        ':max_rtt' => $newMaxRtt,
                        ':avg_loss' => $newAvgLoss,
                        ':max_loss' => $newMaxLoss,
                        ':worst' => $newWorst,
                        ':id' => (int) $existing['id'],
                    ]);
                } else {
                    $ins = $pdo->prepare(
                        'INSERT INTO mtr_rollups (
                            granularity, bucket_start, scope_key, device_id, device_hostname, target,
                            vantage_id, vantage_name, samples, healthy_samples, maintenance_samples,
                            avg_rtt, min_rtt, max_rtt, avg_loss, max_loss, worst_status
                         ) VALUES (
                            :g, :b, :sk, :dev, :host, :tgt,
                            :vid, :vname, :samples, :healthy, :maint,
                            :avg_rtt, :min_rtt, :max_rtt, :avg_loss, :max_loss, :worst
                         )'
                    );
                    $ins->execute([
                        ':g' => $granularity,
                        ':b' => $bucketStart,
                        ':sk' => $scopeKey,
                        ':dev' => $devId,
                        ':host' => (string) ($record['device_hostname'] ?? $target),
                        ':tgt' => $target,
                        ':vid' => $vantageId,
                        ':vname' => (string) ($record['vantage_name'] ?? $vantageId),
                        ':samples' => $sampleInc,
                        ':healthy' => $isHealthy,
                        ':maint' => $maintInc,
                        ':avg_rtt' => $sampleInc > 0 ? $rtt : 0.0,
                        ':min_rtt' => $sampleInc > 0 ? $rtt : 0.0,
                        ':max_rtt' => $sampleInc > 0 ? $rtt : 0.0,
                        ':avg_loss' => $sampleInc > 0 ? $loss : 0.0,
                        ':max_loss' => $sampleInc > 0 ? $loss : 0.0,
                        ':worst' => $status,
                    ]);
                }
            }
        } catch (Throwable) {
            // Non-fatal rollup failure should never break snapshot capture.
        }
    }

    private static function worseStatus(string $a, string $b): string
    {
        $rank = static fn (string $s): int => match (strtolower($s)) {
            'unreachable' => 4, 'degraded' => 3, 'warning' => 2, default => 1
        };

        return $rank($b) > $rank($a) ? $b : $a;
    }

    /**
     * Query hourly or daily aggregated metrics from `mtr_rollups`.
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRollups(
        string $granularity = 'daily',
        int $days = 90,
        ?int $deviceId = null,
        ?string $vantageId = null,
        ?string $target = null
    ): array {
        if ($this->driver === 'json') {
            return [];
        }
        $gran = $granularity === 'hourly' ? 'hourly' : 'daily';
        $cutoff = gmdate('Y-m-d H:i:s', time() - (max(1, min(1825, $days)) * 86400));
        $where = ['granularity = :g', 'bucket_start >= :cutoff'];
        $params = [':g' => $gran, ':cutoff' => $cutoff];
        if ($deviceId !== null) {
            $where[] = 'device_id = :dev';
            $params[':dev'] = $deviceId;
        }
        if ($vantageId !== null && $vantageId !== '') {
            $where[] = 'vantage_id = :vid';
            $params[':vid'] = $vantageId;
        }
        if ($target !== null && $target !== '') {
            $where[] = 'LOWER(target) = LOWER(:tgt)';
            $params[':tgt'] = $target;
        }

        $stmt = $this->connect()->prepare(
            'SELECT * FROM mtr_rollups WHERE '.implode(' AND ', $where).' ORDER BY bucket_start ASC'
        );
        $stmt->execute($params);

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Rebuild all hourly & daily rollups from stored raw snapshots.
     */
    public function rebuildRollups(): int
    {
        if ($this->driver === 'json') {
            return 0;
        }
        $pdo = $this->connect();
        $pdo->exec('DELETE FROM mtr_rollups');
        $stmt = $pdo->query(
            'SELECT device_id, device_hostname, target, vantage_id, vantage_name, status,
                    end_to_end_loss, avg_rtt, trigger_type, created_at
             FROM mtr_snapshots ORDER BY id ASC'
        );
        $count = 0;
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $this->recordRollup($row);
            $count++;
        }

        return $count;
    }

    /**
     * Export all snapshots (including full JSON payload) for storage backend migration.
     *
     * @return array<int, array<string, mixed>>
     */
    public function exportAllSnapshots(): array
    {
        if ($this->driver === 'json') {
            $data = $this->jsonRead();
            $rows = $data['rows'];
            usort($rows, static fn (array $a, array $b): int => (int) ($a['id'] ?? 0) <=> (int) ($b['id'] ?? 0));

            return $rows;
        }

        $stmt = $this->connect()->query('SELECT * FROM mtr_snapshots ORDER BY id ASC');
        $out = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            $row['payload'] = json_decode((string) ($row['payload_json'] ?? '{}'), true) ?: [];
            $out[] = $row;
        }

        return $out;
    }

    /**
     * Import a single raw snapshot row into this store without triggering pruning (used by `mtr:migrate-storage`).
     *
     * @param array<string, mixed> $row
     */
    public function importSnapshot(array $row): int
    {
        $payload = is_array($row['payload'] ?? null)
            ? $row['payload']
            : (json_decode((string) ($row['payload_json'] ?? '{}'), true) ?: []);

        $record = [
            'device_id' => isset($row['device_id']) && $row['device_id'] !== '' ? (int) $row['device_id'] : null,
            'device_hostname' => (string) ($row['device_hostname'] ?? ''),
            'target' => (string) ($row['target'] ?? ''),
            'vantage_id' => (string) ($row['vantage_id'] ?? 'local'),
            'vantage_name' => (string) ($row['vantage_name'] ?? 'Local Poller'),
            'protocol' => (string) ($row['protocol'] ?? 'icmp'),
            'port' => isset($row['port']) && $row['port'] !== '' ? (int) $row['port'] : null,
            'test_profile' => (string) ($row['test_profile'] ?? self::computeTestProfile($payload)),
            'path_hash' => (string) ($row['path_hash'] ?? ($payload['path_hash'] ?? '')),
            'count' => (int) ($row['count'] ?? 10),
            'status' => (string) ($row['status'] ?? 'healthy'),
            'end_to_end_loss' => (float) ($row['end_to_end_loss'] ?? 0.0),
            'avg_rtt' => (float) ($row['avg_rtt'] ?? 0.0),
            'worst_rtt' => (float) ($row['worst_rtt'] ?? 0.0),
            'jitter' => (float) ($row['jitter'] ?? 0.0),
            'hop_count' => (int) ($row['hop_count'] ?? 0),
            'internal_hops' => (int) ($row['internal_hops'] ?? 0),
            'isp_hops' => (int) ($row['isp_hops'] ?? 0),
            'anomaly_hop' => isset($row['anomaly_hop']) && $row['anomaly_hop'] !== '' ? (int) $row['anomaly_hop'] : null,
            'anomaly_reason' => (string) ($row['anomaly_reason'] ?? ''),
            'trigger_type' => (string) ($row['trigger_type'] ?? 'manual'),
            'is_baseline' => ! empty($row['is_baseline']) ? 1 : 0,
            'alert_rule' => $row['alert_rule'] ?? null,
            'triggered_by' => (string) ($row['triggered_by'] ?? 'migration'),
            'note' => $row['note'] ?? null,
            'created_at' => (string) ($row['created_at'] ?? gmdate('c')),
        ];

        if ($this->driver === 'json') {
            return $this->jsonSave($record, $payload);
        }

        $pdo = $this->connect();
        $stmt = $pdo->prepare(
            'INSERT INTO mtr_snapshots (
                device_id, device_hostname, target, vantage_id, vantage_name,
                protocol, port, test_profile, path_hash, count, status, end_to_end_loss, avg_rtt, worst_rtt,
                jitter, hop_count, internal_hops, isp_hops, anomaly_hop, anomaly_reason,
                trigger_type, is_baseline, alert_rule, triggered_by, note, payload_json, created_at
            ) VALUES (
                :device_id, :device_hostname, :target, :vantage_id, :vantage_name,
                :protocol, :port, :test_profile, :path_hash, :count, :status, :loss, :avg_rtt, :worst_rtt,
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
            ':test_profile' => $record['test_profile'],
            ':path_hash' => $record['path_hash'],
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
            ':payload_json' => json_encode($payload, JSON_UNESCAPED_SLASHES) ?: '{}',
            ':created_at' => $record['created_at'],
        ]);

        return (int) $pdo->lastInsertId();
    }

    /**
     * Prune expired raw snapshots, expired rollups, obsolete baselines, per-device cap, and storage quotas.
     */
    public function prune(?int $deviceId = null): void
    {
        if ($this->driver === 'json') {
            return; // Pruned atomically during jsonSave().
        }

        try {
            $pdo = $this->connect();

            // 1. Raw snapshot retention
            $retentionDays = SettingsStore::clampInt((int) SettingsStore::get('snapshot_retention_days', 30), 1, 365);
            $cutoff = gmdate('c', time() - ($retentionDays * 86400));
            $stmt = $pdo->prepare('DELETE FROM mtr_snapshots WHERE is_baseline = 0 AND created_at < :cutoff');
            $stmt->execute([':cutoff' => $cutoff]);

            // 2. Aggregated rollup retention (independent of raw retention)
            $rollupDays = SettingsStore::clampInt((int) SettingsStore::get('rollup_retention_days', 365), 30, 1825);
            $rollupCutoff = gmdate('Y-m-d H:i:s', time() - ($rollupDays * 86400));
            $rStmt = $pdo->prepare('DELETE FROM mtr_rollups WHERE bucket_start < :cutoff');
            $rStmt->execute([':cutoff' => $rollupCutoff]);

            // 3. Automatic cleanup of obsolete baselines (always keeps newest baseline per scope+vantage)
            $baseDays = SettingsStore::clampInt((int) SettingsStore::get('baseline_retention_days', 0), 0, 730);
            if ($baseDays > 0) {
                $this->pruneObsoleteBaselines($pdo, $baseDays);
            }

            // 4. Per-device raw cap (cross-DB O(log N) for both SQLite and MySQL/MariaDB)
            if ($deviceId !== null) {
                $maxPerDevice = SettingsStore::clampInt((int) SettingsStore::get('snapshot_max_per_device', 100), 10, 5000);
                $idStmt = $pdo->prepare(
                    'SELECT id FROM mtr_snapshots
                     WHERE device_id = :dev AND is_baseline = 0
                     ORDER BY id DESC LIMIT 1 OFFSET :off'
                );
                $idStmt->bindValue(':dev', $deviceId, PDO::PARAM_INT);
                $idStmt->bindValue(':off', $maxPerDevice, PDO::PARAM_INT);
                $idStmt->execute();
                $cutoffId = $idStmt->fetchColumn();
                if ($cutoffId !== false && is_numeric($cutoffId)) {
                    $delStmt = $pdo->prepare('DELETE FROM mtr_snapshots WHERE device_id = :dev AND is_baseline = 0 AND id <= :cid');
                    $delStmt->execute([':dev' => $deviceId, ':cid' => (int) $cutoffId]);
                }
            }

            // 5. Configurable storage quota (MB) — trims oldest non-baseline raw snapshots in batches
            $quotaMb = SettingsStore::clampInt((int) SettingsStore::get('storage_quota_mb', 0), 0, 10240);
            if ($quotaMb > 0) {
                $maxBytes = $quotaMb * 1048576;
                $info = $this->storageInfo();
                if ($info['size_bytes'] > $maxBytes) {
                    $qStmt = $pdo->prepare(
                        'SELECT id FROM mtr_snapshots WHERE is_baseline = 0 ORDER BY id ASC LIMIT 1 OFFSET 499'
                    );
                    $qStmt->execute();
                    $trimId = $qStmt->fetchColumn();
                    if ($trimId !== false && is_numeric($trimId)) {
                        $delQ = $pdo->prepare('DELETE FROM mtr_snapshots WHERE is_baseline = 0 AND id <= :cid');
                        $delQ->execute([':cid' => (int) $trimId]);
                    }
                }
            }
        } catch (Throwable) {
            // Non-fatal
        }
    }

    /**
     * Delete baselines older than `$retentionDays` while always preserving the latest baseline per (scope, vantage).
     */
    public function pruneObsoleteBaselines(?PDO $pdo = null, int $retentionDays = 90): int
    {
        if ($this->driver === 'json' || $retentionDays <= 0) {
            return 0;
        }
        $conn = $pdo ?? $this->connect();
        $cutoff = gmdate('c', time() - ($retentionDays * 86400));

        $rows = $conn->query(
            'SELECT id, device_id, target, vantage_id, created_at
             FROM mtr_snapshots WHERE is_baseline = 1 ORDER BY id DESC'
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $newestSeen = [];
        $toDelete = [];
        foreach ($rows as $r) {
            $dev = $r['device_id'] ?? null;
            $key = ($dev !== null && $dev !== '' ? 'dev:'.((int) $dev) : 'tgt:'.strtolower((string) ($r['target'] ?? ''))).'|'.((string) ($r['vantage_id'] ?? 'local'));
            if (! isset($newestSeen[$key])) {
                $newestSeen[$key] = true;
                continue; // Always keep the newest baseline for each scope + vantage
            }
            if ((string) ($r['created_at'] ?? '') < $cutoff) {
                $toDelete[] = (int) $r['id'];
            }
        }

        if ($toDelete === []) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($toDelete), '?'));
        $del = $conn->prepare("DELETE FROM mtr_snapshots WHERE id IN ({$placeholders})");
        $del->execute($toDelete);

        return $del->rowCount();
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

        if ($this->driver === 'mysql') {
            $pdo = $this->externalPdo ?? DB::connection()->getPdo();
            if (! $pdo instanceof PDO) {
                throw new RuntimeException('MySQL/MariaDB PDO connection is unavailable.');
            }
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            if (! $this->schemaReady) {
                $this->ensureMysqlSchema($pdo);
                $this->schemaReady = true;
            }

            return $this->pdo = $pdo;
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
                test_profile TEXT NOT NULL DEFAULT "icmp:64B:tos0",
                path_hash TEXT NOT NULL DEFAULT "",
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
        // Safe additive column upgrade for pre-v2.3.0 SQLite databases
        $cols = array_column($pdo->query('PRAGMA table_info(mtr_snapshots)')->fetchAll(PDO::FETCH_ASSOC) ?: [], 'name');
        if (! in_array('test_profile', $cols, true)) {
            $pdo->exec('ALTER TABLE mtr_snapshots ADD COLUMN test_profile TEXT NOT NULL DEFAULT "icmp:64B:tos0"');
        }
        if (! in_array('path_hash', $cols, true)) {
            $pdo->exec('ALTER TABLE mtr_snapshots ADD COLUMN path_hash TEXT NOT NULL DEFAULT ""');
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_device_id ON mtr_snapshots (device_id, id DESC)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_dev_vantage_time ON mtr_snapshots (device_id, vantage_id, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_target_vantage_time ON mtr_snapshots (target, vantage_id, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_profile_time ON mtr_snapshots (test_profile, created_at)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_trigger ON mtr_snapshots (trigger_type, id DESC)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_created ON mtr_snapshots (created_at)');

        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS mtr_rollups (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                granularity TEXT NOT NULL,
                bucket_start TEXT NOT NULL,
                scope_key TEXT NOT NULL,
                device_id INTEGER NULL,
                device_hostname TEXT NOT NULL DEFAULT "",
                target TEXT NOT NULL,
                vantage_id TEXT NOT NULL DEFAULT "local",
                vantage_name TEXT NOT NULL DEFAULT "Local Poller",
                samples INTEGER NOT NULL DEFAULT 0,
                healthy_samples INTEGER NOT NULL DEFAULT 0,
                maintenance_samples INTEGER NOT NULL DEFAULT 0,
                avg_rtt REAL NOT NULL DEFAULT 0.0,
                min_rtt REAL NOT NULL DEFAULT 0.0,
                max_rtt REAL NOT NULL DEFAULT 0.0,
                avg_loss REAL NOT NULL DEFAULT 0.0,
                max_loss REAL NOT NULL DEFAULT 0.0,
                worst_status TEXT NOT NULL DEFAULT "healthy",
                UNIQUE(granularity, bucket_start, scope_key, vantage_id)
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_rollups_lookup ON mtr_rollups (granularity, bucket_start, device_id, vantage_id)');

        return $this->pdo = $pdo;
    }

    /**
     * Create enterprise MySQL / MariaDB tables and composite indexes if they do not yet exist.
     */
    public function ensureMysqlSchema(?PDO $pdo = null): void
    {
        $conn = $pdo ?? $this->connect();
        $conn->exec(
            'CREATE TABLE IF NOT EXISTS mtr_snapshots (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                device_id INT UNSIGNED NULL,
                device_hostname VARCHAR(191) NOT NULL DEFAULT "",
                target VARCHAR(191) NOT NULL,
                vantage_id VARCHAR(64) NOT NULL DEFAULT "local",
                vantage_name VARCHAR(128) NOT NULL DEFAULT "Local Poller",
                protocol VARCHAR(16) NOT NULL DEFAULT "icmp",
                port INT UNSIGNED NULL,
                test_profile VARCHAR(64) NOT NULL DEFAULT "icmp:64B:tos0",
                path_hash VARCHAR(16) NOT NULL DEFAULT "",
                `count` SMALLINT UNSIGNED NOT NULL DEFAULT 10,
                status VARCHAR(24) NOT NULL DEFAULT "healthy",
                end_to_end_loss DOUBLE NOT NULL DEFAULT 0.0,
                avg_rtt DOUBLE NOT NULL DEFAULT 0.0,
                worst_rtt DOUBLE NOT NULL DEFAULT 0.0,
                jitter DOUBLE NOT NULL DEFAULT 0.0,
                hop_count SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                internal_hops SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                isp_hops SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                anomaly_hop SMALLINT UNSIGNED NULL,
                anomaly_reason VARCHAR(255) NOT NULL DEFAULT "",
                trigger_type VARCHAR(24) NOT NULL DEFAULT "manual",
                is_baseline TINYINT(1) NOT NULL DEFAULT 0,
                alert_rule VARCHAR(191) NULL,
                triggered_by VARCHAR(64) NOT NULL DEFAULT "system",
                note VARCHAR(255) NULL,
                payload_json LONGTEXT NOT NULL,
                created_at VARCHAR(32) NOT NULL,
                INDEX idx_mtr_dev_time (device_id, created_at),
                INDEX idx_mtr_dev_vantage_time (device_id, vantage_id, created_at),
                INDEX idx_mtr_target_vantage_time (target, vantage_id, created_at),
                INDEX idx_mtr_profile_time (test_profile, created_at),
                INDEX idx_mtr_status_time (status, created_at),
                INDEX idx_mtr_trigger_id (trigger_type, id),
                INDEX idx_mtr_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $conn->exec(
            'CREATE TABLE IF NOT EXISTS mtr_rollups (
                id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                granularity VARCHAR(16) NOT NULL,
                bucket_start VARCHAR(24) NOT NULL,
                scope_key VARCHAR(191) NOT NULL,
                device_id INT UNSIGNED NULL,
                device_hostname VARCHAR(191) NOT NULL DEFAULT "",
                target VARCHAR(191) NOT NULL,
                vantage_id VARCHAR(64) NOT NULL DEFAULT "local",
                vantage_name VARCHAR(128) NOT NULL DEFAULT "Local Poller",
                samples INT UNSIGNED NOT NULL DEFAULT 0,
                healthy_samples INT UNSIGNED NOT NULL DEFAULT 0,
                maintenance_samples INT UNSIGNED NOT NULL DEFAULT 0,
                avg_rtt DOUBLE NOT NULL DEFAULT 0.0,
                min_rtt DOUBLE NOT NULL DEFAULT 0.0,
                max_rtt DOUBLE NOT NULL DEFAULT 0.0,
                avg_loss DOUBLE NOT NULL DEFAULT 0.0,
                max_loss DOUBLE NOT NULL DEFAULT 0.0,
                worst_status VARCHAR(24) NOT NULL DEFAULT "healthy",
                UNIQUE KEY uq_mtr_rollup (granularity, bucket_start, scope_key, vantage_id),
                INDEX idx_mtr_rollups_lookup (granularity, bucket_start, device_id, vantage_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use PDO;
use RuntimeException;
use Throwable;

/**
 * Zero-migration SQLite snapshot store for manual, alert-triggered, and baseline MTR captures.
 * Defaults to `storage/app/librenms-mtr/snapshots.sqlite` (no LibreNMS MySQL schema changes needed).
 */
final class SnapshotStore
{
    private ?PDO $pdo = null;
    private string $dbPath;

    public function __construct(?string $dbPath = null)
    {
        $configured = $dbPath ?? (string) SettingsStore::get('snapshot_db', '');
        if ($configured === '') {
            $base = function_exists('storage_path')
                ? storage_path('app/librenms-mtr')
                : sys_get_temp_dir().'/librenms-mtr';
            $configured = rtrim($base, '/').'/snapshots.sqlite';
        }
        $this->dbPath = $configured;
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
        $pdo = $this->connect();
        $summary = is_array($trace['summary'] ?? null) ? $trace['summary'] : [];
        $trigger = in_array($triggerType, ['manual', 'alert', 'baseline'], true) ? $triggerType : 'manual';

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
            ':device_id' => $deviceId,
            ':device_hostname' => $deviceHostname,
            ':target' => (string) ($trace['target'] ?? ''),
            ':vantage_id' => (string) ($trace['vantage_id'] ?? 'local'),
            ':vantage_name' => (string) ($trace['vantage_name'] ?? 'Local Poller'),
            ':protocol' => (string) ($trace['protocol'] ?? 'icmp'),
            ':port' => isset($trace['port']) ? (int) $trace['port'] : null,
            ':count' => (int) ($trace['count'] ?? 10),
            ':status' => (string) ($summary['status'] ?? 'healthy'),
            ':loss' => (float) ($summary['end_to_end_loss'] ?? 0.0),
            ':avg_rtt' => (float) ($summary['avg_rtt'] ?? 0.0),
            ':worst_rtt' => (float) ($summary['worst_rtt'] ?? 0.0),
            ':jitter' => (float) ($summary['jitter'] ?? 0.0),
            ':hop_count' => (int) ($summary['hop_count'] ?? 0),
            ':internal_hops' => (int) ($trace['internal_count'] ?? 0),
            ':isp_hops' => (int) ($trace['isp_count'] ?? 0),
            ':anomaly_hop' => isset($summary['anomaly_hop']) ? (int) $summary['anomaly_hop'] : null,
            ':anomaly_reason' => (string) ($summary['anomaly_reason'] ?? ''),
            ':trigger_type' => $trigger,
            ':is_baseline' => $trigger === 'baseline' ? 1 : 0,
            ':alert_rule' => $alertRule,
            ':triggered_by' => $triggeredBy,
            ':note' => $note,
            ':payload_json' => json_encode($trace, JSON_UNESCAPED_SLASHES) ?: '{}',
            ':created_at' => (string) ($trace['captured_at'] ?? gmdate('c')),
        ]);

        $id = (int) $pdo->lastInsertId();
        $this->prune($deviceId);

        return $id;
    }

    /**
     * List snapshots for a specific device (most recent first, baselines flagged).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listForDevice(int $deviceId, int $limit = 30): array
    {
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
        $stmt->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * List recent snapshots across the entire fleet (optionally filtered by trigger/status).
     *
     * @return array<int, array<string, mixed>>
     */
    public function listRecent(int $limit = 50, ?string $triggerType = null, ?string $status = null): array
    {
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
        $stmt->bindValue(':limit', max(1, min(200, $limit)), PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Fetch a single snapshot with its decoded full trace payload.
     *
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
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

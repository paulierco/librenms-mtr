<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\Mtr\Jobs\RunMtrJob;
use PDO;
use RuntimeException;
use Throwable;

/**
 * Asynchronous MTR job queue with priority scheduling, per-probe concurrency limits,
 * automatic deduplication, exponential-backoff retries, job cancellation, and
 * shared-location / upstream-router outage storm backpressure.
 *
 * Works across SQLite WAL, MySQL/MariaDB, and JSON fallback, and optionally
 * dispatches workers over Laravel's Redis queue (`queue_driver = 'redis'`).
 */
final class MtrJobQueue
{
    public const PRIORITIES = [
        'critical' => 100,
        'high' => 50,
        'normal' => 20,
        'low' => 10,
    ];

    private ?PDO $pdo = null;
    private string $driver;
    private string $dbPath;
    private bool $schemaReady = false;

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

        $wanted = $forceDriver !== null
            ? strtolower(trim($forceDriver))
            : SettingsStore::normalizeStorageDriver((string) SettingsStore::get('storage_driver', 'auto'));

        if ($wanted === 'json') {
            $this->driver = 'json';
        } elseif ($wanted === 'mysql' && SnapshotStore::hasMysqlConnection()) {
            $this->driver = 'mysql';
        } elseif (SnapshotStore::hasSqliteDriver()) {
            $this->driver = 'sqlite';
        } else {
            $this->driver = 'json';
        }
    }

    public function activeDriver(): string
    {
        return $this->driver;
    }

    /**
     * Build a deterministic deduplication key for an MTR job request.
     *
     * @param array<string, mixed> $options
     */
    public static function buildDedupeKey(?int $deviceId, string $target, string $vantageId, array $options): string
    {
        $scope = $deviceId !== null ? ('dev:'.$deviceId) : ('tgt:'.strtolower(trim($target)));
        $proto = strtolower((string) ($options['protocol'] ?? 'icmp'));
        $port = (int) ($options['port'] ?? 443);
        $size = (int) ($options['packet_size'] ?? 64);
        $tos = (int) ($options['tos'] ?? 0);

        return sha1($scope.'|'.strtolower(trim($vantageId)).'|'.$proto.'|'.$port.'|'.$size.'|'.$tos);
    }

    /**
     * Resolve a shared failure domain (`parent:<id>` or `loc:<id>`) for outage storm backpressure.
     */
    public static function resolveStormGroup(?int $deviceId): ?string
    {
        if ($deviceId === null || $deviceId <= 0 || ! class_exists(DB::class)) {
            return null;
        }
        try {
            // 1. Prefer upstream parent router dependency from LibreNMS `device_relationships`
            $parentId = DB::table('device_relationships')
                ->where('child_device_id', $deviceId)
                ->value('parent_device_id');
            if ($parentId !== null && (int) $parentId > 0) {
                return 'parent:'.((int) $parentId);
            }

            // 2. Fall back to shared LibreNMS `location_id`
            $locId = DB::table('devices')
                ->where('device_id', $deviceId)
                ->value('location_id');
            if ($locId !== null && (int) $locId > 0) {
                return 'loc:'.((int) $locId);
            }
        } catch (Throwable) {
            return null;
        }

        return null;
    }

    /**
     * Enqueue an MTR job with automatic deduplication, queue depth backpressure,
     * and shared-location / upstream outage storm suppression.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function enqueue(
        ?int $deviceId,
        string $deviceHostname,
        string $target,
        string $vantageId,
        array $options = [],
        string $triggerType = 'manual',
        string $triggeredBy = 'user',
        ?string $alertRule = null,
        ?string $priority = null,
        ?string $explicitStormGroup = null
    ): array {
        $prioName = $priority ?? match ($triggerType) {
            'alert' => 'critical',
            'manual', 'baseline' => 'high',
            'scheduled' => 'normal',
            default => 'low',
        };
        $prioScore = self::PRIORITIES[$prioName] ?? self::PRIORITIES['normal'];
        $dedupeKey = self::buildDedupeKey($deviceId, $target, $vantageId, $options);
        $maxQueueDepth = SettingsStore::clampInt((int) SettingsStore::get('max_queue_depth', 200), 10, 5000);
        $stormLimit = SettingsStore::clampInt((int) SettingsStore::get('outage_storm_limit', 3), 1, 20);
        $maxRetries = SettingsStore::clampInt((int) SettingsStore::get('job_max_retries', 2), 0, 5);
        $now = gmdate('c');

        // 1. Automatic deduplication of identical queued/running jobs
        $existing = $this->findActiveByDedupeKey($dedupeKey);
        if ($existing !== null) {
            return [
                'ok' => true,
                'deduplicated' => true,
                'suppressed' => false,
                'job' => $existing,
            ];
        }

        // 2. Outage storm backpressure for alert-triggered jobs sharing an upstream router or location
        $stormGroup = $explicitStormGroup ?? ($triggerType === 'alert' ? self::resolveStormGroup($deviceId) : null);
        if ($triggerType === 'alert' && $stormGroup !== null) {
            $recentCount = $this->countRecentStormGroupJobs($stormGroup, 300);
            if ($recentCount >= $stormLimit) {
                $suppressed = $this->insertJob([
                    'dedupe_key' => $dedupeKey,
                    'storm_group' => $stormGroup,
                    'device_id' => $deviceId,
                    'device_hostname' => $deviceHostname,
                    'target' => $target,
                    'vantage_id' => $vantageId,
                    'priority_name' => $prioName,
                    'priority' => $prioScore,
                    'status' => 'suppressed',
                    'progress_pct' => 100,
                    'trigger_type' => $triggerType,
                    'triggered_by' => $triggeredBy,
                    'alert_rule' => $alertRule,
                    'options_json' => json_encode($options, JSON_UNESCAPED_SLASHES) ?: '{}',
                    'attempts' => 0,
                    'max_retries' => $maxRetries,
                    'snapshot_id' => null,
                    'error_message' => "Suppressed by outage storm backpressure: {$stormGroup} already has {$recentCount} representative probe(s) in last 5m.",
                    'run_after' => $now,
                    'created_at' => $now,
                    'started_at' => null,
                    'finished_at' => $now,
                ]);

                return [
                    'ok' => true,
                    'deduplicated' => false,
                    'suppressed' => true,
                    'job' => $suppressed,
                ];
            }
        }

        // 3. Queue depth backpressure (protect non-critical traffic during massive storms)
        $stats = $this->stats();
        $activeDepth = (int) ($stats['queued'] ?? 0) + (int) ($stats['running'] ?? 0);
        if ($activeDepth >= $maxQueueDepth && $prioName !== 'critical') {
            throw new RuntimeException("MTR job queue is at capacity ({$activeDepth}/{$maxQueueDepth}). Backpressure active — please retry shortly.");
        }

        $job = $this->insertJob([
            'dedupe_key' => $dedupeKey,
            'storm_group' => $stormGroup,
            'device_id' => $deviceId,
            'device_hostname' => $deviceHostname,
            'target' => $target,
            'vantage_id' => $vantageId,
            'priority_name' => $prioName,
            'priority' => $prioScore,
            'status' => 'queued',
            'progress_pct' => 0,
            'trigger_type' => $triggerType,
            'triggered_by' => $triggeredBy,
            'alert_rule' => $alertRule,
            'options_json' => json_encode($options, JSON_UNESCAPED_SLASHES) ?: '{}',
            'attempts' => 0,
            'max_retries' => $maxRetries,
            'snapshot_id' => null,
            'error_message' => null,
            'run_after' => $now,
            'created_at' => $now,
            'started_at' => null,
            'finished_at' => null,
        ]);

        // Optional Redis queue dispatch for enterprise worker pools
        if (SettingsStore::get('queue_driver', 'database') === 'redis' && class_exists(RunMtrJob::class)) {
            try {
                $redisQueue = match ($prioName) {
                    'critical' => 'mtr-critical',
                    'low' => 'mtr-low',
                    default => 'mtr-default',
                };
                RunMtrJob::dispatch((int) $job['id'])->onConnection('redis')->onQueue($redisQueue);
            } catch (Throwable) {
                // Job remains safely queued in mtr_jobs for `php artisan mtr:worker`.
            }
        }

        return [
            'ok' => true,
            'deduplicated' => false,
            'suppressed' => false,
            'job' => $job,
        ];
    }

    /**
     * Claim the highest-priority runnable job respecting per-probe concurrency limits.
     *
     * @return array<string, mixed>|null
     */
    public function claimNext(?int $maxPerProbe = null): ?array
    {
        $limit = $maxPerProbe ?? SettingsStore::clampInt((int) SettingsStore::get('max_concurrent_per_probe', 4), 1, 32);
        $now = gmdate('c');
        $runningByProbe = $this->probeConcurrency();

        if ($this->driver === 'json') {
            $claimed = null;
            $this->jsonMutate(static function (array &$data) use ($limit, $now, $runningByProbe, &$claimed): bool {
                $candidates = array_values(array_filter(
                    $data['rows'],
                    static fn (array $r): bool => ($r['status'] ?? '') === 'queued' && (string) ($r['run_after'] ?? '') <= $now
                ));
                usort($candidates, static fn (array $a, array $b): int => ((int) $b['priority'] <=> (int) $a['priority']) ?: ((int) $a['id'] <=> (int) $b['id']));
                foreach ($candidates as $cand) {
                    $vid = (string) ($cand['vantage_id'] ?? 'local');
                    if (($runningByProbe[$vid] ?? 0) >= $limit) {
                        continue;
                    }
                    foreach ($data['rows'] as &$row) {
                        if ((int) $row['id'] === (int) $cand['id']) {
                            $row['status'] = 'running';
                            $row['progress_pct'] = 15;
                            $row['attempts'] = ((int) ($row['attempts'] ?? 0)) + 1;
                            $row['started_at'] = $now;
                            $claimed = $row;

                            return true;
                        }
                    }
                }

                return false;
            });

            return $claimed;
        }

        $pdo = $this->connect();
        $stmt = $pdo->prepare(
            "SELECT * FROM mtr_jobs
             WHERE status = 'queued' AND run_after <= :now
             ORDER BY priority DESC, id ASC
             LIMIT 50"
        );
        $stmt->execute([':now' => $now]);
        $candidates = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        foreach ($candidates as $cand) {
            $vid = (string) ($cand['vantage_id'] ?? 'local');
            if (($runningByProbe[$vid] ?? 0) >= $limit) {
                continue;
            }
            $upd = $pdo->prepare(
                "UPDATE mtr_jobs
                 SET status = 'running', progress_pct = 15, attempts = attempts + 1, started_at = :now
                 WHERE id = :id AND status = 'queued'"
            );
            $upd->execute([':now' => $now, ':id' => (int) $cand['id']]);
            if ($upd->rowCount() > 0) {
                return $this->find((int) $cand['id']);
            }
        }

        return null;
    }

    /**
     * Claim a specific job ID (used by Laravel Redis `RunMtrJob` worker).
     *
     * @return array<string, mixed>|null
     */
    public function claimById(int $jobId): ?array
    {
        $now = gmdate('c');
        if ($this->driver === 'json') {
            $claimed = null;
            $this->jsonMutate(static function (array &$data) use ($jobId, $now, &$claimed): bool {
                foreach ($data['rows'] as &$row) {
                    if ((int) $row['id'] === $jobId && ($row['status'] ?? '') === 'queued') {
                        $row['status'] = 'running';
                        $row['progress_pct'] = 15;
                        $row['attempts'] = ((int) ($row['attempts'] ?? 0)) + 1;
                        $row['started_at'] = $now;
                        $claimed = $row;

                        return true;
                    }
                }

                return false;
            });

            return $claimed;
        }

        $pdo = $this->connect();
        $upd = $pdo->prepare(
            "UPDATE mtr_jobs
             SET status = 'running', progress_pct = 15, attempts = attempts + 1, started_at = :now
             WHERE id = :id AND status = 'queued'"
        );
        $upd->execute([':now' => $now, ':id' => $jobId]);
        if ($upd->rowCount() > 0) {
            return $this->find($jobId);
        }

        return null;
    }

    public function updateProgress(int $jobId, int $pct): void
    {
        $clean = max(0, min(100, $pct));
        if ($this->driver === 'json') {
            $this->jsonMutate(static function (array &$data) use ($jobId, $clean): bool {
                foreach ($data['rows'] as &$row) {
                    if ((int) $row['id'] === $jobId && ($row['status'] ?? '') === 'running') {
                        $row['progress_pct'] = $clean;

                        return true;
                    }
                }

                return false;
            });

            return;
        }
        $stmt = $this->connect()->prepare("UPDATE mtr_jobs SET progress_pct = :pct WHERE id = :id AND status = 'running'");
        $stmt->execute([':pct' => $clean, ':id' => $jobId]);
    }

    public function markCompleted(int $jobId, ?int $snapshotId): void
    {
        $now = gmdate('c');
        if ($this->driver === 'json') {
            $this->jsonMutate(static function (array &$data) use ($jobId, $snapshotId, $now): bool {
                foreach ($data['rows'] as &$row) {
                    if ((int) $row['id'] === $jobId && ($row['status'] ?? '') !== 'cancelled') {
                        $row['status'] = 'completed';
                        $row['progress_pct'] = 100;
                        $row['snapshot_id'] = $snapshotId;
                        $row['error_message'] = null;
                        $row['finished_at'] = $now;

                        return true;
                    }
                }

                return false;
            });

            return;
        }
        $stmt = $this->connect()->prepare(
            "UPDATE mtr_jobs
             SET status = 'completed', progress_pct = 100, snapshot_id = :sid, error_message = NULL, finished_at = :now
             WHERE id = :id AND status != 'cancelled'"
        );
        $stmt->execute([':sid' => $snapshotId, ':now' => $now, ':id' => $jobId]);
    }

    /**
     * Retry with exponential backoff (`10s * 2^(attempt-1)`) or mark permanently failed.
     */
    public function failOrRetry(int $jobId, string $error): bool
    {
        $job = $this->find($jobId);
        if ($job === null || ($job['status'] ?? '') === 'cancelled') {
            return false;
        }

        $attempts = (int) ($job['attempts'] ?? 1);
        $maxRetries = (int) ($job['max_retries'] ?? 2);
        $now = gmdate('c');
        $errShort = substr(trim($error), 0, 250);

        if ($attempts <= $maxRetries) {
            $backoffSec = 10 * (2 ** max(0, $attempts - 1));
            $nextRun = gmdate('c', time() + $backoffSec);
            if ($this->driver === 'json') {
                $this->jsonMutate(static function (array &$data) use ($jobId, $errShort, $nextRun): bool {
                    foreach ($data['rows'] as &$row) {
                        if ((int) $row['id'] === $jobId) {
                            $row['status'] = 'queued';
                            $row['progress_pct'] = 0;
                            $row['error_message'] = $errShort;
                            $row['run_after'] = $nextRun;

                            return true;
                        }
                    }

                    return false;
                });

                return true;
            }
            $stmt = $this->connect()->prepare(
                "UPDATE mtr_jobs
                 SET status = 'queued', progress_pct = 0, error_message = :err, run_after = :next
                 WHERE id = :id"
            );
            $stmt->execute([':err' => $errShort, ':next' => $nextRun, ':id' => $jobId]);

            return true;
        }

        if ($this->driver === 'json') {
            $this->jsonMutate(static function (array &$data) use ($jobId, $errShort, $now): bool {
                foreach ($data['rows'] as &$row) {
                    if ((int) $row['id'] === $jobId) {
                        $row['status'] = 'failed';
                        $row['error_message'] = $errShort;
                        $row['finished_at'] = $now;

                        return true;
                    }
                }

                return false;
            });

            return false;
        }
        $stmt = $this->connect()->prepare(
            "UPDATE mtr_jobs SET status = 'failed', error_message = :err, finished_at = :now WHERE id = :id"
        );
        $stmt->execute([':err' => $errShort, ':now' => $now, ':id' => $jobId]);

        return false;
    }

    public function cancel(int $jobId): bool
    {
        $now = gmdate('c');
        if ($this->driver === 'json') {
            return $this->jsonMutate(static function (array &$data) use ($jobId, $now): bool {
                foreach ($data['rows'] as &$row) {
                    if ((int) $row['id'] === $jobId && in_array((string) ($row['status'] ?? ''), ['queued', 'running'], true)) {
                        $row['status'] = 'cancelled';
                        $row['finished_at'] = $now;

                        return true;
                    }
                }

                return false;
            });
        }
        $stmt = $this->connect()->prepare(
            "UPDATE mtr_jobs SET status = 'cancelled', finished_at = :now
             WHERE id = :id AND status IN ('queued', 'running')"
        );
        $stmt->execute([':now' => $now, ':id' => $jobId]);

        return $stmt->rowCount() > 0;
    }

    public function retryNow(int $jobId): bool
    {
        $now = gmdate('c');
        if ($this->driver === 'json') {
            return $this->jsonMutate(static function (array &$data) use ($jobId, $now): bool {
                foreach ($data['rows'] as &$row) {
                    if ((int) $row['id'] === $jobId && in_array((string) ($row['status'] ?? ''), ['failed', 'cancelled', 'suppressed'], true)) {
                        $row['status'] = 'queued';
                        $row['progress_pct'] = 0;
                        $row['attempts'] = 0;
                        $row['error_message'] = null;
                        $row['run_after'] = $now;
                        $row['finished_at'] = null;

                        return true;
                    }
                }

                return false;
            });
        }
        $stmt = $this->connect()->prepare(
            "UPDATE mtr_jobs SET status = 'queued', progress_pct = 0, attempts = 0, error_message = NULL, run_after = :now, finished_at = NULL
             WHERE id = :id AND status IN ('failed', 'cancelled', 'suppressed')"
        );
        $stmt->execute([':now' => $now, ':id' => $jobId]);

        return $stmt->rowCount() > 0;
    }

    public function clearFinished(): int
    {
        if ($this->driver === 'json') {
            $removed = 0;
            $this->jsonMutate(static function (array &$data) use (&$removed): bool {
                $before = count($data['rows']);
                $data['rows'] = array_values(array_filter(
                    $data['rows'],
                    static fn (array $r): bool => in_array((string) ($r['status'] ?? ''), ['queued', 'running'], true)
                ));
                $removed = $before - count($data['rows']);

                return $removed > 0;
            });

            return $removed;
        }
        $stmt = $this->connect()->prepare("DELETE FROM mtr_jobs WHERE status IN ('completed', 'failed', 'cancelled', 'suppressed')");
        $stmt->execute();

        return $stmt->rowCount();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $jobId): ?array
    {
        if ($this->driver === 'json') {
            $data = $this->jsonRead();
            foreach ($data['rows'] as $r) {
                if ((int) ($r['id'] ?? 0) === $jobId) {
                    return $r;
                }
            }

            return null;
        }
        $stmt = $this->connect()->prepare('SELECT * FROM mtr_jobs WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $jobId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listRecent(int $limit = 100, ?string $status = null): array
    {
        $lim = max(1, min(300, $limit));
        if ($this->driver === 'json') {
            $rows = $this->jsonRead()['rows'];
            if ($status !== null && $status !== '') {
                $rows = array_values(array_filter($rows, static fn (array $r): bool => ($r['status'] ?? '') === $status));
            }
            usort($rows, static fn (array $a, array $b): int => (int) $b['id'] <=> (int) $a['id']);

            return array_slice($rows, 0, $lim);
        }

        $pdo = $this->connect();
        if ($status !== null && $status !== '') {
            $stmt = $pdo->prepare('SELECT * FROM mtr_jobs WHERE status = :st ORDER BY id DESC LIMIT :lim');
            $stmt->bindValue(':st', $status, PDO::PARAM_STR);
            $stmt->bindValue(':lim', $lim, PDO::PARAM_INT);
            $stmt->execute();

            return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        }
        $stmt = $pdo->prepare('SELECT * FROM mtr_jobs ORDER BY id DESC LIMIT :lim');
        $stmt->bindValue(':lim', $lim, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    /**
     * Active running job count per probe/vantage.
     *
     * @return array<string, int>
     */
    public function probeConcurrency(): array
    {
        if ($this->driver === 'json') {
            $out = [];
            foreach ($this->jsonRead()['rows'] as $r) {
                if (($r['status'] ?? '') === 'running') {
                    $vid = (string) ($r['vantage_id'] ?? 'local');
                    $out[$vid] = ($out[$vid] ?? 0) + 1;
                }
            }

            return $out;
        }
        $rows = $this->connect()->query("SELECT vantage_id, COUNT(*) AS cnt FROM mtr_jobs WHERE status = 'running' GROUP BY vantage_id")->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r['vantage_id']] = (int) $r['cnt'];
        }

        return $out;
    }

    /**
     * @return array<string, int>
     */
    public function stats(): array
    {
        $counts = ['queued' => 0, 'running' => 0, 'completed' => 0, 'failed' => 0, 'cancelled' => 0, 'suppressed' => 0];
        if ($this->driver === 'json') {
            foreach ($this->jsonRead()['rows'] as $r) {
                $st = (string) ($r['status'] ?? 'queued');
                if (isset($counts[$st])) {
                    $counts[$st]++;
                }
            }

            return $counts;
        }
        $rows = $this->connect()->query('SELECT status, COUNT(*) AS cnt FROM mtr_jobs GROUP BY status')->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as $r) {
            $st = (string) ($r['status'] ?? '');
            if (isset($counts[$st])) {
                $counts[$st] = (int) $r['cnt'];
            }
        }

        return $counts;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function findActiveByDedupeKey(string $dedupeKey): ?array
    {
        if ($this->driver === 'json') {
            foreach ($this->jsonRead()['rows'] as $r) {
                if (($r['dedupe_key'] ?? '') === $dedupeKey && in_array((string) ($r['status'] ?? ''), ['queued', 'running'], true)) {
                    return $r;
                }
            }

            return null;
        }
        $stmt = $this->connect()->prepare("SELECT * FROM mtr_jobs WHERE dedupe_key = :dk AND status IN ('queued', 'running') ORDER BY id DESC LIMIT 1");
        $stmt->execute([':dk' => $dedupeKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $row : null;
    }

    private function countRecentStormGroupJobs(string $stormGroup, int $windowSec): int
    {
        $cutoff = gmdate('c', time() - $windowSec);
        if ($this->driver === 'json') {
            $n = 0;
            foreach ($this->jsonRead()['rows'] as $r) {
                if (($r['storm_group'] ?? '') === $stormGroup
                    && ($r['trigger_type'] ?? '') === 'alert'
                    && ($r['status'] ?? '') !== 'suppressed'
                    && (string) ($r['created_at'] ?? '') >= $cutoff) {
                    $n++;
                }
            }

            return $n;
        }
        $stmt = $this->connect()->prepare(
            "SELECT COUNT(*) FROM mtr_jobs
             WHERE storm_group = :sg AND trigger_type = 'alert'
               AND status != 'suppressed' AND created_at >= :cutoff"
        );
        $stmt->execute([':sg' => $stormGroup, ':cutoff' => $cutoff]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function insertJob(array $row): array
    {
        if ($this->driver === 'json') {
            $saved = $row;
            $this->jsonMutate(static function (array &$data) use ($row, &$saved): bool {
                $id = (int) ($data['next_id'] ?? 1);
                $data['next_id'] = $id + 1;
                $row['id'] = $id;
                $data['rows'][] = $row;
                if (count($data['rows']) > 1000) {
                    $data['rows'] = array_slice($data['rows'], -1000);
                }
                $saved = $row;

                return true;
            });

            return $saved;
        }

        $pdo = $this->connect();
        $stmt = $pdo->prepare(
            'INSERT INTO mtr_jobs (
                dedupe_key, storm_group, device_id, device_hostname, target, vantage_id,
                priority_name, priority, status, progress_pct, trigger_type, triggered_by,
                alert_rule, options_json, attempts, max_retries, snapshot_id, error_message,
                run_after, created_at, started_at, finished_at
             ) VALUES (
                :dedupe_key, :storm_group, :device_id, :device_hostname, :target, :vantage_id,
                :priority_name, :priority, :status, :progress_pct, :trigger_type, :triggered_by,
                :alert_rule, :options_json, :attempts, :max_retries, :snapshot_id, :error_message,
                :run_after, :created_at, :started_at, :finished_at
             )'
        );
        $stmt->execute([
            ':dedupe_key' => $row['dedupe_key'],
            ':storm_group' => $row['storm_group'],
            ':device_id' => $row['device_id'],
            ':device_hostname' => $row['device_hostname'],
            ':target' => $row['target'],
            ':vantage_id' => $row['vantage_id'],
            ':priority_name' => $row['priority_name'],
            ':priority' => $row['priority'],
            ':status' => $row['status'],
            ':progress_pct' => $row['progress_pct'],
            ':trigger_type' => $row['trigger_type'],
            ':triggered_by' => $row['triggered_by'],
            ':alert_rule' => $row['alert_rule'],
            ':options_json' => $row['options_json'],
            ':attempts' => $row['attempts'],
            ':max_retries' => $row['max_retries'],
            ':snapshot_id' => $row['snapshot_id'],
            ':error_message' => $row['error_message'],
            ':run_after' => $row['run_after'],
            ':created_at' => $row['created_at'],
            ':started_at' => $row['started_at'],
            ':finished_at' => $row['finished_at'],
        ]);
        $row['id'] = (int) $pdo->lastInsertId();

        return $row;
    }

    private function jsonFilePath(): string
    {
        if ($this->dbPath === ':memory:') {
            return sys_get_temp_dir().'/librenms-mtr-jobs-'.getmypid().'.json';
        }
        $dir = dirname($this->dbPath);

        return rtrim($dir, '/').'/jobs.json';
    }

    /** @return array{next_id: int, rows: array<int, array<string, mixed>>} */
    private function jsonRead(): array
    {
        $path = $this->jsonFilePath();
        if (! is_file($path)) {
            return ['next_id' => 1, 'rows' => []];
        }
        $raw = @file_get_contents($path);
        $dec = is_string($raw) ? json_decode($raw, true) : null;

        return is_array($dec) && isset($dec['rows']) && is_array($dec['rows'])
            ? ['next_id' => max(1, (int) ($dec['next_id'] ?? 1)), 'rows' => $dec['rows']]
            : ['next_id' => 1, 'rows' => []];
    }

    /** @param callable(array<string, mixed>&): bool $fn */
    private function jsonMutate(callable $fn): bool
    {
        $path = $this->jsonFilePath();
        $dir = dirname($path);
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
        $fp = @fopen($path, 'c+');
        if ($fp === false) {
            return false;
        }
        flock($fp, LOCK_EX);
        $raw = stream_get_contents($fp);
        $dec = is_string($raw) && $raw !== '' ? json_decode($raw, true) : null;
        $data = is_array($dec) && isset($dec['rows']) && is_array($dec['rows'])
            ? ['next_id' => max(1, (int) ($dec['next_id'] ?? 1)), 'rows' => $dec['rows']]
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

    private function connect(): PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }

        if ($this->driver === 'mysql') {
            $pdo = DB::connection()->getPdo();
            if (! $pdo instanceof PDO) {
                throw new RuntimeException('MySQL/MariaDB PDO connection is unavailable for mtr_jobs.');
            }
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            if (! $this->schemaReady) {
                $pdo->exec(
                    'CREATE TABLE IF NOT EXISTS mtr_jobs (
                        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
                        dedupe_key VARCHAR(40) NOT NULL,
                        storm_group VARCHAR(64) NULL,
                        device_id INT UNSIGNED NULL,
                        device_hostname VARCHAR(191) NOT NULL DEFAULT "",
                        target VARCHAR(191) NOT NULL,
                        vantage_id VARCHAR(64) NOT NULL DEFAULT "local",
                        priority_name VARCHAR(16) NOT NULL DEFAULT "normal",
                        priority SMALLINT NOT NULL DEFAULT 20,
                        status VARCHAR(24) NOT NULL DEFAULT "queued",
                        progress_pct TINYINT UNSIGNED NOT NULL DEFAULT 0,
                        trigger_type VARCHAR(24) NOT NULL DEFAULT "manual",
                        triggered_by VARCHAR(64) NOT NULL DEFAULT "user",
                        alert_rule VARCHAR(191) NULL,
                        options_json TEXT NOT NULL,
                        attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
                        max_retries TINYINT UNSIGNED NOT NULL DEFAULT 2,
                        snapshot_id BIGINT UNSIGNED NULL,
                        error_message VARCHAR(255) NULL,
                        run_after VARCHAR(32) NOT NULL,
                        created_at VARCHAR(32) NOT NULL,
                        started_at VARCHAR(32) NULL,
                        finished_at VARCHAR(32) NULL,
                        INDEX idx_mtr_jobs_claim (status, run_after, priority, id),
                        INDEX idx_mtr_jobs_dedupe (dedupe_key, status),
                        INDEX idx_mtr_jobs_storm (storm_group, trigger_type, created_at),
                        INDEX idx_mtr_jobs_vantage (vantage_id, status)
                    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
                );
                $this->schemaReady = true;
            }

            return $this->pdo = $pdo;
        }

        if ($this->dbPath !== ':memory:') {
            $dir = dirname($this->dbPath);
            if (! is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
        }
        $pdo = new PDO('sqlite:'.$this->dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA journal_mode = WAL;');
        $pdo->exec(
            'CREATE TABLE IF NOT EXISTS mtr_jobs (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                dedupe_key TEXT NOT NULL,
                storm_group TEXT NULL,
                device_id INTEGER NULL,
                device_hostname TEXT NOT NULL DEFAULT "",
                target TEXT NOT NULL,
                vantage_id TEXT NOT NULL DEFAULT "local",
                priority_name TEXT NOT NULL DEFAULT "normal",
                priority INTEGER NOT NULL DEFAULT 20,
                status TEXT NOT NULL DEFAULT "queued",
                progress_pct INTEGER NOT NULL DEFAULT 0,
                trigger_type TEXT NOT NULL DEFAULT "manual",
                triggered_by TEXT NOT NULL DEFAULT "user",
                alert_rule TEXT NULL,
                options_json TEXT NOT NULL,
                attempts INTEGER NOT NULL DEFAULT 0,
                max_retries INTEGER NOT NULL DEFAULT 2,
                snapshot_id INTEGER NULL,
                error_message TEXT NULL,
                run_after TEXT NOT NULL,
                created_at TEXT NOT NULL,
                started_at TEXT NULL,
                finished_at TEXT NULL
            )'
        );
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_jobs_claim ON mtr_jobs (status, run_after, priority DESC, id ASC)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_jobs_dedupe ON mtr_jobs (dedupe_key, status)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtr_jobs_storm ON mtr_jobs (storm_group, trigger_type, created_at)');

        return $this->pdo = $pdo;
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Jobs;

use App\Models\Device;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\MtrJobQueue;
use Throwable;

/**
 * Laravel Queued Job (supports Redis or database queue connections) that executes
 * a single MTR job from `MtrJobQueue` with progress reporting, cancellation check,
 * and automatic exponential-backoff retries.
 */
final class RunMtrJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 1; // Retries & exponential backoff are managed by MtrJobQueue
    public int $timeout = 180;

    public function __construct(public readonly int $jobId)
    {
    }

    public function handle(MtrDataService $service, MtrJobQueue $queue): void
    {
        $job = $queue->claimById($this->jobId);
        if ($job === null) {
            return; // Already claimed, completed, or cancelled
        }

        self::executeClaimedJob($job, $service, $queue);
    }

    /**
     * Shared executor used by both `RunMtrJob` (Redis/Laravel queue) and `php artisan mtr:worker`.
     *
     * @param array<string, mixed> $job
     */
    public static function executeClaimedJob(array $job, MtrDataService $service, MtrJobQueue $queue): void
    {
        $jobId = (int) ($job['id'] ?? 0);
        $options = json_decode((string) ($job['options_json'] ?? '{}'), true);
        if (! is_array($options)) {
            $options = [];
        }
        $options['vantage'] = (string) ($job['vantage_id'] ?? ($options['vantage'] ?? 'local'));

        try {
            $queue->updateProgress($jobId, 35);

            // Check for cancellation before running the probe
            $fresh = $queue->find($jobId);
            if ($fresh !== null && ($fresh['status'] ?? '') === 'cancelled') {
                return;
            }

            $deviceId = isset($job['device_id']) && $job['device_id'] !== '' ? (int) $job['device_id'] : null;
            $target = (string) ($job['target'] ?? '');
            $triggerType = (string) ($job['trigger_type'] ?? 'manual');
            $triggeredBy = (string) ($job['triggered_by'] ?? 'worker');
            $alertRule = isset($job['alert_rule']) && $job['alert_rule'] !== '' ? (string) $job['alert_rule'] : null;

            if ($deviceId !== null && $deviceId > 0 && class_exists(Device::class)) {
                $device = Device::find($deviceId);
                if ($device === null) {
                    $queue->failOrRetry($jobId, "Device #{$deviceId} no longer exists.");

                    return;
                }
                $result = $service->runForDevice($device, $target !== '' ? $target : null, $options, $triggeredBy, $triggerType, $alertRule, true);
            } else {
                $label = (string) ($job['device_hostname'] ?? $target);
                $result = $service->runAdHoc($target, $options, $triggeredBy, true, $label, $triggerType);
            }

            $queue->updateProgress($jobId, 90);
            $snapshotId = isset($result['snapshot_id']) && is_numeric($result['snapshot_id']) ? (int) $result['snapshot_id'] : null;
            $queue->markCompleted($jobId, $snapshotId);
        } catch (Throwable $e) {
            $queue->failOrRetry($jobId, $e->getMessage());
        }
    }
}

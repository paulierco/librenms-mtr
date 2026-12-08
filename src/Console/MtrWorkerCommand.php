<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Console;

use Illuminate\Console\Command;
use LibreNMS\Plugins\Mtr\Jobs\RunMtrJob;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\MtrJobQueue;

/**
 * Built-in asynchronous MTR worker daemon.
 * Drains `mtr_jobs` in priority order (critical -> high -> normal -> low)
 * while enforcing per-probe concurrency limits, automatic retries, and job cancellation.
 */
final class MtrWorkerCommand extends Command
{
    protected $signature = 'mtr:worker
        {--once : Process available queued jobs until empty, then exit}
        {--sleep=1 : Seconds to sleep when queue is idle}
        {--max-jobs=0 : Stop after processing N jobs (0 = unlimited)}
        {--max-per-probe=0 : Override max concurrent jobs per probe (0 = use Settings)}';

    protected $description = 'Run the LibreNMS-MTR asynchronous background job worker (priority queues, per-probe concurrency & retries)';

    public function handle(MtrDataService $service, MtrJobQueue $queue): int
    {
        $once = (bool) $this->option('once');
        $sleepSec = max(1, min(30, (int) $this->option('sleep')));
        $maxJobs = max(0, (int) $this->option('max-jobs'));
        $maxPerProbeOpt = (int) $this->option('max-per-probe');
        $maxPerProbe = $maxPerProbeOpt > 0 ? $maxPerProbeOpt : null;

        $this->info('LibreNMS-MTR worker started [backend='.$queue->activeDriver().', mode='.($once ? 'once' : 'daemon').']');
        $processed = 0;

        while (true) {
            $job = $queue->claimNext($maxPerProbe);
            if ($job === null) {
                if ($once) {
                    $this->info("Queue drained ({$processed} job(s) processed).");

                    return self::SUCCESS;
                }
                sleep($sleepSec);
                continue;
            }

            $jobId = (int) ($job['id'] ?? 0);
            $label = (string) ($job['device_hostname'] ?: $job['target']);
            $vid = (string) ($job['vantage_id'] ?? 'local');
            $prio = strtoupper((string) ($job['priority_name'] ?? 'normal'));
            $this->line("[{$prio}] Running job #{$jobId}: {$label} ({$job['target']}) via {$vid} [attempt {$job['attempts']}]...");

            RunMtrJob::executeClaimedJob($job, $service, $queue);
            $after = $queue->find($jobId);
            $st = strtoupper((string) ($after['status'] ?? 'unknown'));
            $this->line("  -> Job #{$jobId} {$st}".(! empty($after['snapshot_id']) ? " (snapshot #{$after['snapshot_id']})" : (! empty($after['error_message']) ? " ({$after['error_message']})" : '')));

            $processed++;
            if ($maxJobs > 0 && $processed >= $maxJobs) {
                $this->info("Reached --max-jobs={$maxJobs}, exiting.");

                return self::SUCCESS;
            }
        }
    }
}

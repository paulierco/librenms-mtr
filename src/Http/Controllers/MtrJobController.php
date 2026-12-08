<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\MtrJobQueue;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use RuntimeException;

/**
 * Job Queue & Concurrency Monitor UI + async job lifecycle endpoints.
 */
final class MtrJobController extends Controller
{
    public function index(Request $request, MtrJobQueue $queue, MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $statusFilter = trim((string) $request->query('status', ''));
        $settings = SettingsStore::all();

        return view('mtr::overview.jobs', [
            'jobs' => $queue->listRecent(100, $statusFilter !== '' ? $statusFilter : null),
            'stats' => $queue->stats(),
            'probeLoad' => $queue->probeConcurrency(),
            'vantages' => $service->availableVantages($settings),
            'statusFilter' => $statusFilter,
            'queueMode' => (string) ($settings['queue_mode'] ?? 'sync'),
            'queueDriver' => (string) ($settings['queue_driver'] ?? 'database'),
            'maxPerProbe' => (int) ($settings['max_concurrent_per_probe'] ?? 4),
            'maxQueueDepth' => (int) ($settings['max_queue_depth'] ?? 200),
            'stormLimit' => (int) ($settings['outage_storm_limit'] ?? 3),
            'isAdmin' => SettingsStore::isAdminUser($request->user()),
        ]);
    }

    public function show(int $jobId, MtrJobQueue $queue): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $job = $queue->find($jobId);
        if ($job === null) {
            return response()->json(['ok' => false, 'error' => 'Job not found.'], 404);
        }

        return response()->json(['ok' => true, 'job' => $job]);
    }

    public function enqueue(Request $request, MtrJobQueue $queue): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $user = (string) ($request->user()?->username ?? 'user');
        $rawDev = $request->input('device_id');
        $deviceId = ($rawDev !== null && $rawDev !== '' && is_numeric($rawDev)) ? (int) $rawDev : null;
        $target = trim((string) $request->input('target', ''));
        $label = trim((string) $request->input('label', '')) ?: $target;
        $vantage = trim((string) $request->input('vantage', 'local')) ?: 'local';

        if ($target === '') {
            return response()->json(['ok' => false, 'error' => 'Missing target.'], 422);
        }

        try {
            $res = $queue->enqueue(
                $deviceId,
                $label,
                $target,
                $vantage,
                [
                    'protocol' => (string) $request->input('protocol', SettingsStore::get('default_protocol', 'icmp')),
                    'count' => (int) $request->input('count', SettingsStore::get('default_count', 10)),
                    'port' => (int) $request->input('port', SettingsStore::get('default_tcp_port', 443)),
                    'packet_size' => $request->filled('packet_size') ? (int) $request->input('packet_size') : null,
                    'ip_version' => (string) $request->input('ip_version', 'auto'),
                    'tos' => $request->filled('tos') ? (int) $request->input('tos') : 0,
                ],
                $request->boolean('as_baseline') ? 'baseline' : 'manual',
                $user
            );

            return response()->json($res, 202);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 429);
        }
    }

    public function cancel(int $jobId, Request $request, MtrJobQueue $queue): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::isAdminUser($request->user()), 403);
        $ok = $queue->cancel($jobId);

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    public function retry(int $jobId, Request $request, MtrJobQueue $queue): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::isAdminUser($request->user()), 403);
        $ok = $queue->retryNow($jobId);

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    public function clearFinished(Request $request, MtrJobQueue $queue): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::isAdminUser($request->user()), 403);
        $removed = $queue->clearFinished();

        return response()->json(['ok' => true, 'removed' => $removed]);
    }
}

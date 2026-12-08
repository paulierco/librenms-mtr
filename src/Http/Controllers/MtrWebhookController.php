<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\MtrJobQueue;
use LibreNMS\Plugins\Mtr\Services\MtrRunner;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use RuntimeException;

/**
 * Stateless webhook endpoint for LibreNMS Alert Transports or n8n workflows.
 * Captures an alert-triggered MTR snapshot and returns both structured JSON
 * and a concise plain-text summary suitable for ServiceNow Work Notes.
 */
final class MtrWebhookController extends Controller
{
    public function captureAlert(Request $request, MtrDataService $service, MtrJobQueue $queue): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $expectedSecret = (string) SettingsStore::get('webhook_secret', '');
        if ($expectedSecret === '') {
            return response()->json([
                'ok' => false,
                'error' => 'Webhook secret is not configured. Set it under Plugins -> MTR -> Settings.',
            ], 503);
        }

        $provided = (string) ($request->header('X-Mtr-Webhook-Secret') ?: $request->bearerToken() ?: '');
        if ($provided === '' || ! hash_equals($expectedSecret, $provided)) {
            return response()->json(['ok' => false, 'error' => 'Unauthorized webhook secret.'], 401);
        }

        $deviceId = $request->input('device_id');
        $hostname = trim((string) $request->input('hostname', ''));
        $target = trim((string) $request->input('target', ''));
        $alertRule = trim((string) $request->input('rule', $request->input('alert_rule', 'Alert Snapshot')));

        $device = null;
        if (is_numeric($deviceId)) {
            $device = Device::query()->find((int) $deviceId);
        } elseif ($hostname !== '') {
            $device = Device::query()->where('hostname', $hostname)->first();
        }

        $requestedVantage = trim((string) $request->input('vantage', ''));
        $vantage = $requestedVantage !== ''
            ? $requestedVantage
            : ($device !== null ? $service->resolveDefaultVantageForDevice($device) : 'local');

        $options = [
            'vantage' => $vantage,
            'protocol' => (string) $request->input('protocol', SettingsStore::get('default_protocol', 'icmp')),
            'count' => (int) $request->input('count', SettingsStore::get('default_count', 10)),
            'port' => (int) $request->input('port', SettingsStore::get('default_tcp_port', 443)),
        ];

        $useAsync = $request->boolean('async', false) || SettingsStore::get('queue_mode', 'sync') === 'async';

        try {
            if ($useAsync) {
                $resolvedTarget = $target !== '' ? $target : ($device !== null ? $service->resolveDeviceTarget($device) : '');
                if ($resolvedTarget === '') {
                    return response()->json(['ok' => false, 'error' => 'Provide device_id, hostname, or target.'], 422);
                }
                $enqueued = $queue->enqueue(
                    $device !== null ? (int) $device->device_id : null,
                    $device !== null ? (string) $device->hostname : $resolvedTarget,
                    $resolvedTarget,
                    $vantage,
                    $options,
                    'alert',
                    'webhook',
                    $alertRule,
                    'critical'
                );

                return response()->json($enqueued, 202);
            }

            if ($device !== null) {
                $trace = $service->runForDevice($device, $target !== '' ? $target : null, $options, 'webhook', 'alert', $alertRule, true);
            } elseif ($target !== '') {
                $trace = $service->runAdHoc($target, $options, 'webhook', true);
            } else {
                return response()->json(['ok' => false, 'error' => 'Provide device_id, hostname, or target.'], 422);
            }

            $trace['text_summary'] = MtrRunner::formatWorkNote($trace, $alertRule);

            return response()->json($trace);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }
}

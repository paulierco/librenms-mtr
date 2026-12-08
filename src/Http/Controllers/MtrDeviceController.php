<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Http\Controllers;

use App\Models\Device;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\LanTopologyCorrelator;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use LibreNMS\Plugins\Mtr\Services\SnapshotStore;
use LibreNMS\Plugins\Mtr\Tabs\MtrTab;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MtrDeviceController extends Controller
{
    public function show(Device $device, Request $request, MtrTab $tab): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);
        abort_unless($tab->visible($device), 403);

        return view('device.tabs.mtr', $tab->data($device, $request));
    }

    public function run(Device $device, Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);

        $user = (string) ($request->user()?->username ?? 'user');
        $target = trim((string) $request->input('target', ''));
        $allowCustom = (bool) SettingsStore::get('allow_custom_targets', false);

        if ($target !== '' && ! $allowCustom && ! Gate::allows('update', $device) && ! SettingsStore::isAdminUser($request->user())) {
            $target = '';
        }

        try {
            $isLive = $request->boolean('live', false);
            $vantageReq = (string) $request->input('vantage', 'local');
            $service->assertRateLimit($user, $isLive, $vantageReq, $target !== '' ? $target : (string) $device->hostname);
            $service->assertVantageAccess($request->user(), $vantageReq);
            $options = [
                'vantage' => $vantageReq,
                'protocol' => (string) $request->input('protocol', SettingsStore::get('default_protocol', 'icmp')),
                'count' => (int) $request->input('count', $isLive ? 1 : SettingsStore::get('default_count', 10)),
                'port' => (int) $request->input('port', SettingsStore::get('default_tcp_port', 443)),
                'packet_size' => $request->filled('packet_size') ? (int) $request->input('packet_size') : null,
                'ip_version' => (string) $request->input('ip_version', 'auto'),
                'tos' => $request->filled('tos') ? (int) $request->input('tos') : 0,
                'confirm_repeat' => $request->boolean('confirm_repeat', false),
                'resolve_dns' => $request->has('resolve_dns') ? (bool) $request->boolean('resolve_dns') : (bool) SettingsStore::get('resolve_dns', true),
                'note' => trim((string) $request->input('note', '')) ?: null,
            ];
            $triggerType = $request->boolean('as_baseline') ? 'baseline' : 'manual';
            $save = $isLive ? false : ($request->has('save') ? $request->boolean('save') : true);

            $requestedVantages = $request->input('vantages');
            if ($options['vantage'] === '__all__') {
                $requestedVantages = $service->allEnabledVantageIds(null, $request->user());
            } elseif (is_array($requestedVantages)) {
                foreach ($requestedVantages as $rv) {
                    $service->assertVantageAccess($request->user(), (string) $rv);
                }
            }

            if (is_array($requestedVantages) && count($requestedVantages) > 1) {
                $result = $service->runMultiForDevice($device, $target, $requestedVantages, $options, $user, $triggerType, null, $save);

                return response()->json($result, $result['ok'] ? 200 : 422);
            }

            if (is_array($requestedVantages) && count($requestedVantages) === 1) {
                $options['vantage'] = (string) reset($requestedVantages);
            }

            $result = $service->runForDevice($device, $target, $options, $user, $triggerType, null, $save);

            return response()->json($result);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function saveVantages(Device $device, Request $request): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        Gate::authorize('update', $device);

        $vantages = (array) $request->input('vantages', []);
        $ok = SettingsStore::saveDeviceVantages((int) $device->device_id, $vantages);

        return response()->json([
            'ok' => $ok,
            'pinned_vantages' => SettingsStore::getDeviceVantages((int) $device->device_id),
        ], $ok ? 200 : 500);
    }

    public function snapshots(Device $device, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);

        return response()->json([
            'ok' => true,
            'snapshots' => $service->snapshotStore()->listForDevice((int) $device->device_id, 50),
            'vantage_summaries' => $service->snapshotStore()->listLatestByVantageForDevice((int) $device->device_id),
        ]);
    }

    public function analytics(Device $device, Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);

        $vantage = trim((string) $request->query('vantage', '')) ?: null;

        return response()->json([
            'ok' => true,
            'analytics' => $service->snapshotStore()->deviceAnalytics((int) $device->device_id, $vantage, 20),
        ]);
    }

    public function showSnapshot(Device $device, int $snapshotId, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);

        $snap = $service->snapshotStore()->find($snapshotId);
        if ($snap === null || (int) $snap['device_id'] !== (int) $device->device_id) {
            return response()->json(['ok' => false, 'error' => 'Snapshot not found.'], 404);
        }
        if (is_array($snap['payload'] ?? null) && empty($snap['payload']['text_summary'])) {
            $snap['payload']['text_summary'] = \LibreNMS\Plugins\Mtr\Services\MtrRunner::formatWorkNote(
                $snap['payload'],
                (string) ($snap['alert_rule'] ?? '')
            );
        }

        return response()->json(['ok' => true, 'snapshot' => $snap]);
    }

    public function compare(Device $device, Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);

        $baseId = (int) $request->query('base', 0);
        $compareId = (int) $request->query('compare', 0);
        $store = $service->snapshotStore();

        $base = $store->find($baseId);
        $cmp = $store->find($compareId);

        if ($base === null || $cmp === null
            || (int) $base['device_id'] !== (int) $device->device_id
            || (int) $cmp['device_id'] !== (int) $device->device_id) {
            return response()->json(['ok' => false, 'error' => 'Both snapshots must belong to this device.'], 404);
        }

        return response()->json([
            'ok' => true,
            'diff' => SnapshotStore::diff($base, $cmp),
        ]);
    }

    public function toggleBaseline(Device $device, int $snapshotId, Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        Gate::authorize('update', $device);

        $isBaseline = $request->boolean('is_baseline', true);
        $ok = $service->snapshotStore()->setBaseline($snapshotId, $isBaseline, (int) $device->device_id);

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    public function deleteSnapshot(Device $device, int $snapshotId, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        Gate::authorize('update', $device);

        $ok = $service->snapshotStore()->delete($snapshotId, (int) $device->device_id);

        return response()->json(['ok' => $ok], $ok ? 200 : 404);
    }

    public function exportSnapshot(Device $device, int $snapshotId, Request $request, MtrDataService $service): StreamedResponse|JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);

        $snap = $service->snapshotStore()->find($snapshotId);
        if ($snap === null || (int) $snap['device_id'] !== (int) $device->device_id) {
            return response()->json(['ok' => false, 'error' => 'Snapshot not found.'], 404);
        }

        $safeHost = preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $device->hostname);
        $format = strtolower((string) $request->query('format', 'json'));

        if ($format === 'csv') {
            $hops = is_array($snap['payload']['hops'] ?? null) ? $snap['payload']['hops'] : [];

            return response()->streamDownload(static function () use ($hops): void {
                $out = fopen('php://output', 'w');
                if ($out === false) {
                    return;
                }
                fputcsv($out, ['hop', 'host', 'ip', 'kind', 'owner_label', 'loss_pct', 'snt', 'last_ms', 'avg_ms', 'best_ms', 'worst_ms', 'stdev_ms', 'delta_ms', 'loss_classification']);
                foreach ($hops as $h) {
                    fputcsv($out, [
                        $h['hop'] ?? '',
                        $h['host'] ?? '',
                        $h['ip'] ?? '',
                        $h['kind'] ?? '',
                        $h['owner_label'] ?? '',
                        $h['loss'] ?? 0,
                        $h['snt'] ?? 0,
                        $h['last'] ?? 0,
                        $h['avg'] ?? 0,
                        $h['best'] ?? 0,
                        $h['wrst'] ?? 0,
                        $h['stdev'] ?? 0,
                        $h['delta_ms'] ?? 0,
                        $h['loss_classification'] ?? 'none',
                    ]);
                }
                fclose($out);
            }, "mtr-{$safeHost}-{$snapshotId}.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
        }

        return response()->json($snap, 200, [
            'Content-Disposition' => "attachment; filename=\"mtr-{$safeHost}-{$snapshotId}.json\"",
        ]);
    }

    /**
     * GET /plugin/mtr/device/{device}/l2-path
     * Correlate the latest (or requested) MTR snapshot for this device with LibreNMS
     * LLDP/CDP, FDB, ARP, VLAN, and LACP topology tables.
     */
    public function l2Path(Request $request, Device $device, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        Gate::authorize('view', $device);

        $store = $service->snapshotStore();
        $snapshotId = $request->filled('snapshot_id') ? (int) $request->input('snapshot_id') : 0;
        $snap = $snapshotId > 0 ? $store->find($snapshotId) : null;
        if ($snap === null) {
            $recent = $store->listForDevice((int) $device->device_id, 1);
            if ($recent !== []) {
                $snap = $store->find((int) $recent[0]['id']);
            }
        }

        $trace = is_array($snap['payload'] ?? null) ? $snap['payload'] : [
            'target' => $service->resolveDeviceTarget($device),
            'hops' => [],
        ];
        $trace['device_id'] = (int) $device->device_id;
        $trace['device_hostname'] = (string) $device->hostname;

        // 3.3 / 2.2: Explicitly distinguish all 5 replay states and never disguise live data as historical
        $forceLive = $request->boolean('live', false);
        $replay = MtrDataService::resolveReplayState($trace, $forceLive);

        if ($replay['can_replay'] && is_array($trace['incident_telemetry'] ?? null)) {
            $combined = $trace['incident_telemetry'];
            $combined['replayed_from_snapshot'] = true;
            $combined['replay_state'] = $replay['state'];
            $combined['telemetry_captured_at'] = (string) ($combined['captured_at'] ?? ($snap['created_at'] ?? ''));
        } elseif ($replay['state'] === 'failed' && $snapshotId > 0) {
            // Historical snapshot explicitly requested, but preservation failed at incident time -> do NOT substitute live state silently
            $combined = [
                'l2_available' => false,
                'l2_nodes_count' => 0,
                'replayed_from_snapshot' => false,
                'replay_state' => 'failed',
                'incident_telemetry_error' => $replay['error'] ?? 'Topology collection failed',
                'telemetry_complete' => false,
                'unavailable_sources' => ['incident_telemetry'],
                'warnings' => ['Incident telemetry preservation failed when this snapshot was captured ('.($replay['error'] ?? 'Topology collection failed').'). Live state is not substituted automatically; pass ?live=1 to inspect current state.'],
                'fault_layer' => 'unknown',
                'suspected_problem' => 'Historical incident telemetry could not be preserved for this snapshot.',
                'inference_note' => LanTopologyCorrelator::L2_INFERENCE_NOTE,
                'nodes' => [],
            ];
        } else {
            $combined = LanTopologyCorrelator::correlateTrace($trace);
            $combined['replayed_from_snapshot'] = false;
            $combined['replay_state'] = $replay['state'];
            $combined['incident_telemetry_error'] = $replay['error'];
            $combined['telemetry_captured_at'] = gmdate('c');
        }

        return response()->json([
            'ok' => true,
            'snapshot_id' => $snap !== null ? (int) ($snap['id'] ?? 0) : null,
            'replayed_from_snapshot' => $combined['replayed_from_snapshot'],
            'replay_state' => $combined['replay_state'],
            'l2_path' => $combined,
        ]);
    }
}

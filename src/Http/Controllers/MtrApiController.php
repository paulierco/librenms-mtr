<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Http\Controllers;

use App\Models\Device;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\AdaptiveBaselineEngine;
use LibreNMS\Plugins\Mtr\Services\FleetIncidentCorrelator;
use LibreNMS\Plugins\Mtr\Services\HopExplorerService;
use LibreNMS\Plugins\Mtr\Services\LanTopologyCorrelator;
use LibreNMS\Plugins\Mtr\Services\LibreNmsMetricsCorrelator;
use LibreNMS\Plugins\Mtr\Services\MtrApiEvidenceService;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\MtrRunner;
use LibreNMS\Plugins\Mtr\Services\ProbeSecurityPolicy;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use LibreNMS\Plugins\Mtr\Services\SnapshotStore;
use RuntimeException;
use Throwable;

/**
 * Versioned REST API v1 for deterministic network diagnostics and on-premises
 * MCP / AI troubleshooting assistant integration.
 *
 * Authentication:
 *  - Dedicated MTR API Token: `Authorization: Bearer <token>` or `X-Mtr-Api-Token: <token>`
 *    (configured in Plugins -> MTR -> Settings or `MTR_PLUGIN_API_TOKEN`)
 *  - Native LibreNMS API Token: `X-Auth-Token: <token>` validated against `api_tokens`
 */
final class MtrApiController extends Controller
{
    public const API_VERSION = 'v1';

    /**
     * GET /api/v1/mtr/schema
     * Returns API version, auth modes, and available deterministic endpoints.
     */
    public function schema(Request $request): JsonResponse
    {
        $auth = $this->authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        return $this->ok([
            'api_version' => self::API_VERSION,
            'plugin' => 'community/librenms-mtr',
            'authenticated_as' => $auth['actor'],
            'auth_method' => $auth['method'],
            'endpoints' => [
                ['method' => 'POST', 'path' => '/api/v1/mtr/run', 'mcp_tool' => 'mtr_run', 'description' => 'Execute MTR diagnostics from a permitted probe location'],
                ['method' => 'GET', 'path' => '/api/v1/mtr/snapshots/{id}', 'mcp_tool' => 'mtr_get_snapshot', 'description' => 'Retrieve a historical trace snapshot by ID'],
                ['method' => 'GET', 'path' => '/api/v1/mtr/compare', 'mcp_tool' => 'mtr_compare_paths', 'description' => 'Compare historical/baseline and current paths'],
                ['method' => 'GET', 'path' => '/api/v1/mtr/path-health', 'mcp_tool' => 'mtr_get_path_health', 'description' => 'Retrieve current path health for a device or target'],
                ['method' => 'GET', 'path' => '/api/v1/mtr/hops/{ip}', 'mcp_tool' => 'mtr_get_hop_history', 'description' => 'Investigate an individual hop IP and correlated LibreNMS telemetry'],
                ['method' => 'GET', 'path' => '/api/v1/mtr/affected-devices', 'mcp_tool' => 'mtr_get_affected_devices', 'description' => 'Identify impacted devices/targets filtered by status, site, probe, ASN, or hop'],
                ['method' => 'GET', 'path' => '/api/v1/mtr/provider-health', 'mcp_tool' => 'mtr_get_provider_health', 'description' => 'Retrieve aggregated ISP / ASN transit performance'],
                ['method' => 'GET', 'path' => '/api/v1/mtr/incidents', 'mcp_tool' => 'mtr_get_incidents', 'description' => 'Retrieve correlated multi-device network incidents with root-cause attribution'],
                ['method' => 'GET', 'path' => '/api/v1/mtr/baseline', 'mcp_tool' => 'mtr_get_baseline', 'description' => 'Retrieve statistical expected performance baseline (median, MAD, P95, P99, diurnal)'],
                ['method' => 'GET', 'path' => '/api/v1/mtr/probes', 'mcp_tool' => 'mtr_list_probes', 'description' => 'Discover available probe locations and capabilities'],
            ],
        ]);
    }

    /**
     * POST /api/v1/mtr/run  (MCP tool: mtr_run)
     */
    public function run(Request $request, MtrDataService $service): JsonResponse
    {
        $auth = $this->authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $settings = SettingsStore::all();
        $device = $this->resolveDevice($request);
        $target = trim((string) $request->input('target', ''));
        $requestedVantage = trim((string) $request->input('vantage', ''));
        $vantage = $requestedVantage !== ''
            ? $requestedVantage
            : ($device !== null ? $service->resolveDefaultVantageForDevice($device, $settings) : 'local');

        $options = [
            'vantage' => $vantage,
            'protocol' => (string) $request->input('protocol', $settings['default_protocol'] ?? 'icmp'),
            'count' => (int) $request->input('count', $settings['default_count'] ?? 10),
            'port' => (int) $request->input('port', $settings['default_tcp_port'] ?? 443),
            'ip_version' => (string) $request->input('ip_version', 'auto'),
            'tos' => (int) $request->input('tos', 0),
            'packet_size' => $request->filled('packet_size') ? (int) $request->input('packet_size') : null,
            'flow_consistent' => $request->boolean('flow_consistent', false),
        ];

        $saveSnapshot = $request->boolean('save_snapshot', true);
        $label = trim((string) $request->input('label', '')) ?: null;

        try {
            $service->assertVantageAccess($auth['user'], $vantage, $settings);

            if ($device !== null) {
                $resolvedTarget = $target !== '' ? $target : $service->resolveDeviceTarget($device);
                $service->assertRateLimit('api:'.$auth['actor'], false, $vantage, $resolvedTarget);
                $trace = $service->runForDevice(
                    $device,
                    $target !== '' ? $target : null,
                    $options,
                    $auth['actor'],
                    'api',
                    $label,
                    $saveSnapshot
                );
            } elseif ($target !== '') {
                $isRegisteredExternal = false;
                foreach ((array) ($settings['external_targets'] ?? []) as $et) {
                    if (is_array($et) && strcasecmp((string) ($et['target'] ?? ''), $target) === 0) {
                        $isRegisteredExternal = true;
                        break;
                    }
                }
                if (! $isRegisteredExternal && empty($settings['allow_custom_targets'])) {
                    return $this->err('Ad-hoc custom targets are disabled by security policy. Specify a managed device_id/hostname or a registered external target.', 403);
                }
                ProbeSecurityPolicy::assertTargetAllowed($target, $settings);
                $service->assertRateLimit('api:'.$auth['actor'], false, $vantage, $target);
                $trace = $service->runAdHoc($target, $options, $auth['actor'], $saveSnapshot, $label, 'api');
            } else {
                return $this->err('Provide device_id, hostname, or target.', 422);
            }

            $trace['text_summary'] = MtrRunner::formatWorkNote($trace, $label ?? 'API Diagnostic');

            return $this->ok($trace);
        } catch (RuntimeException $e) {
            return $this->err($e->getMessage(), 422);
        }
    }

    /**
     * GET /api/v1/mtr/snapshots/{snapshotId}  (MCP tool: mtr_get_snapshot)
     */
    public function getSnapshot(Request $request, int $snapshotId, MtrDataService $service): JsonResponse
    {
        $auth = $this->authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $snap = $service->snapshotStore()->find($snapshotId);
        if ($snap === null) {
            return $this->err("Snapshot #{$snapshotId} not found.", 404);
        }

        return $this->ok($snap);
    }

    /**
     * GET /api/v1/mtr/compare  (MCP tool: mtr_compare_paths)
     * Accepts either (base_id & compare_id) OR (device_id/hostname/target to auto-compare
     * latest pinned baseline or oldest recent trace vs. latest trace).
     */
    public function comparePaths(Request $request, MtrDataService $service): JsonResponse
    {
        $auth = $this->authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $store = $service->snapshotStore();
        $baseId = $request->filled('base_id') ? (int) $request->input('base_id') : 0;
        $compareId = $request->filled('compare_id') ? (int) $request->input('compare_id') : 0;

        $baseSnap = $baseId > 0 ? $store->find($baseId) : null;
        $compareSnap = $compareId > 0 ? $store->find($compareId) : null;

        if ($baseSnap === null || $compareSnap === null) {
            $device = $this->resolveDevice($request);
            $target = trim((string) $request->input('target', ''));
            $vantage = trim((string) $request->input('vantage', ''));

            $list = [];
            if ($device !== null) {
                $list = $store->listForDevice((int) $device->device_id, 50);
            } elseif ($target !== '') {
                $list = $store->listForTarget($target, 50);
            }

            if ($vantage !== '') {
                $list = array_values(array_filter(
                    $list,
                    static fn (array $s): bool => strcasecmp((string) ($s['vantage_id'] ?? 'local'), $vantage) === 0
                ));
            }

            if (count($list) < 2) {
                return $this->err('Provide base_id & compare_id, or a device_id/hostname/target with at least 2 stored snapshots.', 422);
            }

            if ($compareSnap === null) {
                $compareSnap = $store->find((int) $list[0]['id']);
            }
            if ($baseSnap === null) {
                // Prefer most recent pinned baseline that isn't the compare snapshot
                $chosenId = null;
                foreach ($list as $item) {
                    if ((int) $item['id'] === (int) ($compareSnap['id'] ?? 0)) {
                        continue;
                    }
                    if (! empty($item['is_baseline'])) {
                        $chosenId = (int) $item['id'];
                        break;
                    }
                }
                if ($chosenId === null) {
                    // Fallback to second-most-recent snapshot
                    foreach ($list as $item) {
                        if ((int) $item['id'] !== (int) ($compareSnap['id'] ?? 0)) {
                            $chosenId = (int) $item['id'];
                            break;
                        }
                    }
                }
                $baseSnap = $chosenId !== null ? $store->find($chosenId) : null;
            }
        }

        if ($baseSnap === null || $compareSnap === null) {
            return $this->err('Could not resolve both base and compare snapshots.', 404);
        }

        $diff = SnapshotStore::diff($baseSnap, $compareSnap);

        return $this->ok([
            'base_snapshot_id' => (int) ($baseSnap['id'] ?? 0),
            'compare_snapshot_id' => (int) ($compareSnap['id'] ?? 0),
            'base_captured_at' => (string) ($baseSnap['created_at'] ?? ''),
            'compare_captured_at' => (string) ($compareSnap['created_at'] ?? ''),
            'diff' => $diff,
        ]);
    }

    /**
     * GET /api/v1/mtr/path-health  (MCP tool: mtr_get_path_health)
     */
    public function getPathHealth(Request $request, MtrDataService $service): JsonResponse
    {
        $auth = $this->authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $store = $service->snapshotStore();
        $device = $this->resolveDevice($request);
        $target = trim((string) $request->input('target', ''));
        $limit = max(1, min(100, (int) $request->input('limit', 20)));

        if ($device !== null) {
            $byVantage = $store->listLatestByVantageForDevice((int) $device->device_id);
            $recent = $store->listForDevice((int) $device->device_id, $limit);
            $locations = FleetIncidentCorrelator::resolveDeviceLocations([(int) $device->device_id]);

            $payload = [
                'scope' => 'device',
                'device_id' => (int) $device->device_id,
                'hostname' => (string) $device->hostname,
                'target' => $service->resolveDeviceTarget($device),
                'location' => $locations[(int) $device->device_id] ?? '',
                'latest_by_probe' => $byVantage,
                'recent_snapshots' => $recent,
            ];
            if ($request->boolean('include_l2', false)) {
                $latestFull = $recent !== [] ? $store->find((int) $recent[0]['id']) : null;
                $trace = is_array($latestFull['payload'] ?? null) ? $latestFull['payload'] : ['target' => $payload['target'], 'hops' => []];
                $trace['device_id'] = (int) $device->device_id;
                $trace['device_hostname'] = (string) $device->hostname;
                if (! $request->boolean('live', false) && is_array($trace['incident_telemetry'] ?? null)) {
                    $l2 = $trace['incident_telemetry'];
                    $l2['replayed_from_snapshot'] = true;
                    $payload['l2_l3_path'] = $l2;
                } else {
                    $l2 = LanTopologyCorrelator::correlateTrace($trace);
                    $l2['replayed_from_snapshot'] = false;
                    $payload['l2_l3_path'] = $l2;
                }
            }

            return $this->ok($payload);
        }

        if ($target !== '') {
            $byVantage = $store->listLatestByVantageForTarget($target);
            $recent = $store->listForTarget($target, $limit);

            return $this->ok([
                'scope' => 'target',
                'target' => $target,
                'latest_by_probe' => $byVantage,
                'recent_snapshots' => $recent,
            ]);
        }

        return $this->err('Provide device_id, hostname, or target.', 422);
    }

    /**
     * GET /api/v1/mtr/hops/{ip}  (MCP tool: mtr_get_hop_history)
     */
    public function getHopHistory(Request $request, string $ip, MtrDataService $service): JsonResponse
    {
        $auth = $this->authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $ip = trim($ip);
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return $this->err('Provide a valid IPv4 or IPv6 hop address.', 422);
        }

        $days = max(1, min(90, (int) $request->input('days', 14)));
        $limit = max(50, min(1500, (int) $request->input('limit', 500)));

        $snapshots = $service->snapshotStore()->listDetailedRecent($limit, $days);
        $deviceIds = array_values(array_unique(array_filter(array_map(
            static fn (array $s): int => (int) ($s['device_id'] ?? 0),
            $snapshots
        ))));
        $locations = FleetIncidentCorrelator::resolveDeviceLocations($deviceIds);

        $detail = HopExplorerService::inspectHop($ip, $snapshots, $locations);
        if ($detail === null) {
            return $this->err("No historical observations found for hop IP {$ip} in the last {$days} days.", 404);
        }

        // Enrich with live LibreNMS device/interface telemetry when mapped to a LibreNMS device
        if (! empty($detail['librenms_device_id'])) {
            $detail['librenms_telemetry'] = LibreNmsMetricsCorrelator::correlateHop([
                'ip' => $ip,
                'librenms_device_id' => (int) $detail['librenms_device_id'],
                'librenms_hostname' => (string) ($detail['librenms_hostname'] ?? ''),
                'librenms_interface' => (string) ($detail['librenms_interface'] ?? ''),
                'loss' => (float) ($detail['max_loss'] ?? 0.0),
                'avg' => (float) ($detail['avg_rtt'] ?? 0.0),
            ]);
        }

        return $this->ok($detail);
    }

    /**
     * GET /api/v1/mtr/affected-devices  (MCP tool: mtr_get_affected_devices)
     */
    public function getAffectedDevices(Request $request, MtrDataService $service): JsonResponse
    {
        $auth = $this->authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $windowMinutes = $request->filled('window_minutes')
            ? max(5, min(10080, (int) $request->input('window_minutes')))
            : null;
        $limit = max(20, min(1000, (int) $request->input('limit', 300)));

        $snapshots = $service->snapshotStore()->listLatestDetailedPerDevice($limit, $windowMinutes);
        $deviceIds = array_values(array_unique(array_filter(array_map(
            static fn (array $s): int => (int) ($s['device_id'] ?? 0),
            $snapshots
        ))));
        $locations = FleetIncidentCorrelator::resolveDeviceLocations($deviceIds);

        $result = MtrApiEvidenceService::filterAffectedDevices($snapshots, $locations, [
            'status' => $request->input('status', ''),
            'location' => $request->input('location', ''),
            'vantage' => $request->input('vantage', ''),
            'asn' => $request->input('asn', ''),
            'hop_ip' => $request->input('hop_ip', ''),
            'include_healthy' => $request->boolean('include_healthy', false),
        ]);

        return $this->ok($result);
    }

    /**
     * GET /api/v1/mtr/provider-health  (MCP tool: mtr_get_provider_health)
     */
    public function getProviderHealth(Request $request, MtrDataService $service): JsonResponse
    {
        $auth = $this->authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $days = max(1, min(90, (int) $request->input('days', 7)));
        $limit = max(50, min(1500, (int) $request->input('limit', 500)));
        $asn = trim((string) $request->input('asn', '')) ?: null;
        $isp = trim((string) $request->input('isp', '')) ?: null;

        $snapshots = $service->snapshotStore()->listDetailedRecent($limit, $days);
        $deviceIds = array_values(array_unique(array_filter(array_map(
            static fn (array $s): int => (int) ($s['device_id'] ?? 0),
            $snapshots
        ))));
        $locations = FleetIncidentCorrelator::resolveDeviceLocations($deviceIds);

        $result = MtrApiEvidenceService::buildProviderHealth($snapshots, $locations, $asn, $isp);
        $result['window_days'] = $days;

        return $this->ok($result);
    }

    /**
     * GET /api/v1/mtr/incidents  (MCP tool: mtr_get_incidents)
     */
    public function getIncidents(Request $request, MtrDataService $service): JsonResponse
    {
        $auth = $this->authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $windowMinutes = $request->filled('window_minutes')
            ? max(5, min(10080, (int) $request->input('window_minutes')))
            : 120;
        $limit = max(20, min(1000, (int) $request->input('limit', 300)));

        $snapshots = $service->snapshotStore()->listLatestDetailedPerDevice($limit, $windowMinutes);
        $deviceIds = array_values(array_unique(array_filter(array_map(
            static fn (array $s): int => (int) ($s['device_id'] ?? 0),
            $snapshots
        ))));
        $locations = FleetIncidentCorrelator::resolveDeviceLocations($deviceIds);

        $correlated = FleetIncidentCorrelator::correlate($snapshots, $locations);
        $correlated['window_minutes'] = $windowMinutes;

        return $this->ok($correlated);
    }

    /**
     * GET /api/v1/mtr/baseline  (MCP tool: mtr_get_baseline)
     */
    public function getBaseline(Request $request, MtrDataService $service): JsonResponse
    {
        $auth = $this->authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $store = $service->snapshotStore();
        $device = $this->resolveDevice($request);
        $target = trim((string) $request->input('target', ''));
        $vantage = trim((string) $request->input('vantage', 'local')) ?: 'local';
        $protocol = trim((string) $request->input('protocol', 'icmp')) ?: 'icmp';
        $port = (int) $request->input('port', 443);
        $hourUtc = $request->filled('hour_utc') ? (int) $request->input('hour_utc') : null;

        if ($device !== null) {
            $target = $target !== '' ? $target : $service->resolveDeviceTarget($device);
            $historySummary = $store->listForDevice((int) $device->device_id, 60);
        } elseif ($target !== '') {
            $historySummary = $store->listForTarget($target, 60);
        } else {
            return $this->err('Provide device_id, hostname, or target.', 422);
        }

        // Hydrate up to 40 snapshots for accurate hop-count and ASN baseline computation
        $hydrated = [];
        foreach (array_slice($historySummary, 0, 40) as $row) {
            $full = $store->find((int) ($row['id'] ?? 0));
            if ($full !== null) {
                $hydrated[] = $full;
            }
        }

        $profile = [
            'target' => $target,
            'vantage_id' => $vantage,
            'protocol' => $protocol,
            'port' => $port,
            'ip_version' => (string) $request->input('ip_version', 'auto'),
            'tos' => (int) $request->input('tos', 0),
            'packet_size' => $request->filled('packet_size') ? (int) $request->input('packet_size') : 64,
        ];

        $baseline = AdaptiveBaselineEngine::computeBaseline($hydrated, $profile, $hourUtc);
        $baseline['target'] = $target;
        $baseline['device_id'] = $device !== null ? (int) $device->device_id : null;
        $baseline['hostname'] = $device !== null ? (string) $device->hostname : null;

        return $this->ok($baseline);
    }

    /**
     * GET /api/v1/mtr/probes  (MCP tool: mtr_list_probes)
     */
    public function listProbes(Request $request, MtrDataService $service): JsonResponse
    {
        $auth = $this->authenticate($request);
        if ($auth instanceof JsonResponse) {
            return $auth;
        }

        $settings = SettingsStore::all();
        $vantages = $service->availableVantages($settings, $auth['user']);
        $probes = [];
        foreach ($vantages as $v) {
            $probes[] = [
                'id' => (string) ($v['id'] ?? 'local'),
                'label' => (string) ($v['label'] ?? ($v['id'] ?? 'local')),
                'type' => (string) ($v['type'] ?? 'local'),
                'region' => (string) ($v['region'] ?? ''),
                'tags' => (array) ($v['tags'] ?? []),
                'poller_group' => $v['poller_group'] ?? null,
                'enabled' => (bool) ($v['enabled'] ?? true),
            ];
        }

        return $this->ok([
            'count' => count($probes),
            'probes' => $probes,
        ]);
    }

    /**
     * Authenticate an API v1 request via dedicated MTR API token or native LibreNMS X-Auth-Token.
     *
     * @return array{actor: string, method: string, user: ?object}|JsonResponse
     */
    private function authenticate(Request $request): array|JsonResponse
    {
        if (! MtrServiceProvider::isEnabled()) {
            return $this->err('MTR plugin is disabled.', 404);
        }

        $settings = SettingsStore::all();
        $configuredToken = trim((string) ($settings['api_token'] ?? ''));

        // 1. Dedicated MTR API token (X-Mtr-Api-Token or Authorization: Bearer)
        $providedMtrToken = trim((string) ($request->header('X-Mtr-Api-Token') ?: $request->bearerToken() ?: ''));
        if ($providedMtrToken !== '') {
            if ($configuredToken !== '' && hash_equals($configuredToken, $providedMtrToken)) {
                return [
                    'actor' => 'api-token',
                    'method' => 'mtr_api_token',
                    'user' => null,
                ];
            }

            return $this->err('Invalid MTR API token.', 401);
        }

        // 2. Native LibreNMS API token (X-Auth-Token validated against api_tokens table)
        $librenmsToken = trim((string) ($request->header('X-Auth-Token') ?: ''));
        if ($librenmsToken !== '' && class_exists(DB::class)) {
            try {
                $row = DB::table('api_tokens')
                    ->where('token_hash', $librenmsToken)
                    ->where('disabled', 0)
                    ->first(['user_id']);
                if ($row !== null) {
                    $user = class_exists(User::class) ? User::query()->find((int) $row->user_id) : null;

                    return [
                        'actor' => $user !== null ? (string) ($user->username ?? 'user:'.$row->user_id) : 'user:'.$row->user_id,
                        'method' => 'librenms_x_auth_token',
                        'user' => $user,
                    ];
                }
            } catch (Throwable) {
                // Fall through to 401
            }

            return $this->err('Invalid or disabled LibreNMS X-Auth-Token.', 401);
        }

        if ($configuredToken === '') {
            return $this->err('Authentication required. Configure an MTR API Token under Plugins -> MTR -> Settings (or pass a LibreNMS X-Auth-Token).', 401);
        }

        return $this->err('Missing authentication token. Send Authorization: Bearer <token>, X-Mtr-Api-Token, or LibreNMS X-Auth-Token.', 401);
    }

    private function resolveDevice(Request $request): ?Device
    {
        if (! class_exists(Device::class)) {
            return null;
        }
        $deviceId = $request->input('device_id');
        $hostname = trim((string) $request->input('hostname', ''));

        if (is_numeric($deviceId) && (int) $deviceId > 0) {
            return Device::query()->find((int) $deviceId);
        }
        if ($hostname !== '') {
            return Device::query()
                ->where('hostname', $hostname)
                ->orWhere('sysName', $hostname)
                ->first();
        }

        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    private function ok(array $data, int $status = 200): JsonResponse
    {
        return response()->json([
            'api_version' => self::API_VERSION,
            'ok' => true,
            'generated_at' => gmdate('c'),
            'data' => $data,
        ], $status);
    }

    private function err(string $message, int $status = 400): JsonResponse
    {
        return response()->json([
            'api_version' => self::API_VERSION,
            'ok' => false,
            'generated_at' => gmdate('c'),
            'error' => $message,
        ], $status);
    }
}

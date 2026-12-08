<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\BidirectionalMtrService;
use LibreNMS\Plugins\Mtr\Services\FleetIncidentCorrelator;
use LibreNMS\Plugins\Mtr\Services\GlobalHealthMapService;
use LibreNMS\Plugins\Mtr\Services\HopExplorerService;
use LibreNMS\Plugins\Mtr\Services\LibreNmsMetricsCorrelator;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\MtuDiscoveryService;
use LibreNMS\Plugins\Mtr\Services\ProbeSecurityPolicy;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use LibreNMS\Plugins\Mtr\Services\SiteWorkspaceService;
use LibreNMS\Plugins\Mtr\Services\SnapshotStore;
use LibreNMS\Plugins\Mtr\Services\SyntheticMonitorService;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class MtrOverviewController extends Controller
{
    public function index(Request $request, MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $viewMode = strtolower(trim((string) $request->query('view', 'matrix')));
        if (! in_array($viewMode, ['matrix', 'devices', 'history'], true)) {
            $viewMode = 'matrix';
        }

        $sort = strtolower(trim((string) $request->query('sort', 'worst_first')));
        $allowedSorts = ['worst_first', 'best_first', 'loss_desc', 'loss_asc', 'rtt_desc', 'rtt_asc', 'jitter_desc', 'newest'];
        if (! in_array($sort, $allowedSorts, true)) {
            $sort = 'worst_first';
        }

        $triggerFilter = trim((string) $request->query('trigger', '')) ?: null;
        $statusFilter = trim((string) $request->query('status', '')) ?: null;
        $vantageFilter = trim((string) $request->query('vantage', '')) ?: null;
        $search = trim((string) $request->query('q', ''));
        $settings = SettingsStore::all();
        $store = $service->snapshotStore();
        $vantages = $service->availableVantages($settings, $request->user());

        if ($triggerFilter !== null) {
            $viewMode = 'history';
        }

        $matrixRows = [];
        $matrixColumns = [];
        $rows = [];

        if ($viewMode === 'matrix') {
            $rawLatest = $store->listLatestPerDevice(500, null, $vantageFilter);
            $matrixRows = SnapshotStore::buildDeviceMatrix($rawLatest);

            // Merge configured enabled External / SaaS targets so they appear in the Matrix immediately
            $existingTargets = [];
            foreach ($matrixRows as &$mr) {
                if (empty($mr['device_id'])) {
                    $existingTargets[strtolower((string) $mr['target'])] = true;
                    $mr['is_external'] = true;
                }
            }
            unset($mr);

            foreach ((array) ($settings['external_targets'] ?? []) as $ext) {
                if (! is_array($ext) || empty($ext['enabled'])) {
                    continue;
                }
                $tKey = strtolower((string) $ext['target']);
                if (! isset($existingTargets[$tKey])) {
                    $matrixRows[] = [
                        'id' => 0,
                        'device_id' => null,
                        'device_hostname' => (string) $ext['name'],
                        'target' => (string) $ext['target'],
                        'protocol' => (string) ($ext['protocol'] ?? 'icmp'),
                        'port' => (int) ($ext['port'] ?? 443),
                        'status' => 'healthy',
                        'end_to_end_loss' => 0.0,
                        'avg_rtt' => 0.0,
                        'jitter' => 0.0,
                        'created_at' => '',
                        'anomaly_reason' => 'Not probed yet — click Run to capture.',
                        'is_external' => true,
                        'cells' => [],
                    ];
                }
            }

            if ($statusFilter !== null && in_array($statusFilter, ['healthy', 'warning', 'degraded', 'unreachable'], true)) {
                $matrixRows = array_values(array_filter($matrixRows, static fn (array $m): bool => ($m['status'] ?? '') === $statusFilter));
            }
            if ($search !== '') {
                $needle = strtolower($search);
                $matrixRows = array_values(array_filter($matrixRows, static function (array $m) use ($needle): bool {
                    return str_contains(strtolower($m['device_hostname'].' '.$m['target'].' '.$m['anomaly_reason']), $needle);
                }));
            }

            $matrixRows = SnapshotStore::sortRows($matrixRows, $sort);

            // Build dynamic poller columns (all enabled vantages + any historical vantage present in cells)
            $colMap = [];
            foreach ($vantages as $v) {
                if ($vantageFilter !== null && $v['id'] !== $vantageFilter) {
                    continue;
                }
                $colMap[$v['id']] = $v['name'];
            }
            foreach ($matrixRows as $m) {
                foreach ($m['cells'] as $vid => $cell) {
                    if (! isset($colMap[$vid])) {
                        $colMap[$vid] = (string) ($cell['vantage_name'] ?? $vid);
                    }
                }
            }
            foreach ($colMap as $vid => $vname) {
                $matrixColumns[] = ['id' => (string) $vid, 'name' => (string) $vname];
            }
        } elseif ($viewMode === 'devices') {
            $rows = $store->listLatestPerDevice(200, $statusFilter, $vantageFilter);
        } else {
            $rows = $store->listRecent(200, $triggerFilter, $statusFilter);
            if ($vantageFilter !== null) {
                $rows = array_values(array_filter($rows, static fn (array $r): bool => (string) ($r['vantage_id'] ?? '') === $vantageFilter));
            }
        }

        if ($viewMode !== 'matrix') {
            if ($search !== '') {
                $needle = strtolower($search);
                $rows = array_values(array_filter($rows, static function (array $r) use ($needle): bool {
                    $haystack = strtolower(implode(' ', [
                        (string) ($r['device_hostname'] ?? ''),
                        (string) ($r['target'] ?? ''),
                        (string) ($r['vantage_id'] ?? ''),
                        (string) ($r['vantage_name'] ?? ''),
                        (string) ($r['anomaly_reason'] ?? ''),
                    ]));

                    return str_contains($haystack, $needle);
                }));
            }
            $rows = SnapshotStore::sortRows($rows, $sort);
        }

        $rca = $this->buildFleetRca($service, 180);

        return view('mtr::overview.index', [
            'stats' => $store->stats(),
            'snapshots' => $rows,
            'matrixRows' => $matrixRows,
            'matrixColumns' => $matrixColumns,
            'vantages' => $vantages,
            'viewMode' => $viewMode,
            'sort' => $sort,
            'triggerFilter' => $triggerFilter,
            'statusFilter' => $statusFilter,
            'vantageFilter' => $vantageFilter,
            'search' => $search,
            'defaultProtocol' => (string) $settings['default_protocol'],
            'defaultCount' => (int) $settings['default_count'],
            'defaultTcpPort' => (int) $settings['default_tcp_port'],
            'binaryCheck' => $service->runner()->testLocalBinary((string) $settings['mtr_binary']),
            'isAdmin' => SettingsStore::isAdminUser($request->user()),
            'rcaSummary' => $rca['summary'],
            'topIncident' => $rca['incidents'][0] ?? null,
        ]);
    }

    public function runAdHoc(Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $user = (string) ($request->user()?->username ?? 'user');
        $target = trim((string) $request->input('target', ''));
        $label = trim((string) $request->input('label', '')) ?: null;
        $vantage = (string) $request->input('vantage', 'local');
        $triggerType = $request->boolean('as_baseline', false) ? 'baseline' : 'manual';
        $isLive = $request->boolean('live', false);
        $save = $isLive ? false : ($request->has('save') ? $request->boolean('save') : true);
        $options = [
            'vantage' => $vantage,
            'protocol' => (string) $request->input('protocol', SettingsStore::get('default_protocol', 'icmp')),
            'count' => (int) $request->input('count', $isLive ? 1 : SettingsStore::get('default_count', 10)),
            'port' => (int) $request->input('port', SettingsStore::get('default_tcp_port', 443)),
            'resolve_dns' => $request->has('resolve_dns') ? (bool) $request->boolean('resolve_dns') : (bool) SettingsStore::get('resolve_dns', true),
            'packet_size' => $request->filled('packet_size') ? (int) $request->input('packet_size') : null,
            'ip_version' => (string) $request->input('ip_version', 'auto'),
            'tos' => $request->filled('tos') ? (int) $request->input('tos') : 0,
            'confirm_repeat' => $request->boolean('confirm_repeat', false),
        ];

        // Enforce custom-target restriction for non-admins (default: disabled for enterprise/OT safety)
        $settings = SettingsStore::all();
        if (empty($settings['allow_custom_targets']) && ! SettingsStore::isAdminUser($request->user())) {
            $configuredTargets = [];
            foreach ((array) ($settings['external_targets'] ?? []) as $ext) {
                if (is_array($ext) && ! empty($ext['enabled']) && ! empty($ext['target'])) {
                    $configuredTargets[strtolower(trim((string) $ext['target']))] = true;
                }
            }
            if (! isset($configuredTargets[strtolower($target)])) {
                ProbeSecurityPolicy::recordAudit([
                    'user' => $user,
                    'target' => $target,
                    'vantage_id' => $vantage,
                    'outcome' => 'denied_policy',
                    'reason' => 'Custom ad-hoc targets are restricted to admins',
                ]);

                return response()->json([
                    'ok' => false,
                    'error' => 'Custom ad-hoc targets are disabled for non-admin users. Only configured External Targets may be probed.',
                ], 403);
            }
        }

        try {
            $service->assertRateLimit($user, $isLive, $vantage, $target);
            $service->assertVantageAccess($request->user(), $vantage, $settings);
            if ($vantage === '__all__') {
                $result = $service->runMultiAdHoc($target, $service->allEnabledVantageIds($settings, $request->user()), $options, $user, $save, $label, $triggerType);

                return response()->json($result, $result['ok'] ? 200 : 422);
            }
            $result = $service->runAdHoc($target, $options, $user, $save, $label, $triggerType);

            return response()->json($result);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function slaReport(Request $request, MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $days = in_array((int) $request->query('days', 7), [1, 7, 30, 90], true) ? (int) $request->query('days', 7) : 7;
        $vantageFilter = trim((string) $request->query('vantage', '')) ?: null;
        $groupFilter = trim((string) $request->query('group', ''));
        $search = trim((string) $request->query('q', ''));
        $settings = SettingsStore::all();

        $onlyExternal = ($groupFilter === '__external__');
        $groupDeviceIds = ($groupFilter !== '' && ! $onlyExternal)
            ? SettingsStore::deviceIdsForGroup($groupFilter)
            : null;

        return view('mtr::overview.sla', [
            'days' => $days,
            'vantageFilter' => $vantageFilter,
            'groupFilter' => $groupFilter,
            'search' => $search,
            'groups' => SettingsStore::availableDeviceGroups(),
            'vantages' => $service->availableVantages($settings),
            'rows' => $service->snapshotStore()->buildSlaReport($days, $vantageFilter, $groupDeviceIds, $search !== '' ? $search : null, $onlyExternal),
            'isAdmin' => SettingsStore::isAdminUser($request->user()),
        ]);
    }

    public function purgeSla(Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        abort_unless(SettingsStore::isAdminUser($request->user()), 403);

        $rawDev = $request->input('device_id');
        $deviceId = ($rawDev !== null && $rawDev !== '' && is_numeric($rawDev)) ? (int) $rawDev : null;
        $target = trim((string) $request->input('target', ''));
        $vantageId = trim((string) $request->input('vantage_id', 'local'));
        $mode = strtolower(trim((string) $request->input('mode', 'unhealthy')));
        $onlyUnhealthy = ($mode !== 'all');

        if ($deviceId === null && $target === '') {
            return response()->json(['ok' => false, 'error' => 'Missing device_id or target.'], 422);
        }

        $deleted = $service->snapshotStore()->purgeForScope($deviceId, $target, $vantageId, $onlyUnhealthy);

        return response()->json(['ok' => true, 'deleted' => $deleted]);
    }

    public function exportSlaCsv(Request $request, MtrDataService $service): StreamedResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $days = in_array((int) $request->query('days', 7), [1, 7, 30, 90], true) ? (int) $request->query('days', 7) : 7;
        $vantageFilter = trim((string) $request->query('vantage', '')) ?: null;
        $groupFilter = trim((string) $request->query('group', ''));
        $search = trim((string) $request->query('q', ''));
        $onlyExternal = ($groupFilter === '__external__');
        $groupDeviceIds = ($groupFilter !== '' && ! $onlyExternal)
            ? SettingsStore::deviceIdsForGroup($groupFilter)
            : null;
        $rows = $service->snapshotStore()->buildSlaReport($days, $vantageFilter, $groupDeviceIds, $search !== '' ? $search : null, $onlyExternal);

        return response()->streamDownload(static function () use ($rows): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['device', 'target', 'vantage_id', 'vantage_name', 'samples', 'healthy_pct', 'avg_rtt_ms', 'p95_rtt_ms', 'p99_rtt_ms', 'avg_loss_pct', 'max_loss_pct', 'path_changes', 'worst_status', 'last_captured']);
            foreach ($rows as $r) {
                fputcsv($out, [
                    $r['device_hostname'],
                    $r['target'],
                    $r['vantage_id'],
                    $r['vantage_name'],
                    $r['samples'],
                    $r['healthy_pct'],
                    $r['avg_rtt'],
                    $r['p95_rtt'],
                    $r['p99_rtt'],
                    $r['avg_loss'],
                    $r['max_loss'],
                    $r['path_changes'],
                    $r['worst_status'],
                    $r['last_captured'],
                ]);
            }
            fclose($out);
        }, "librenms-mtr-sla-{$days}d.csv", ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function mesh(MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $settings = SettingsStore::all();
        $nodes = $service->meshNodes($settings);

        return view('mtr::overview.mesh', [
            'nodes' => $nodes,
            'matrix' => $service->buildMeshMatrix($nodes),
            'defaultProtocol' => (string) $settings['default_protocol'],
            'defaultCount' => (int) $settings['default_count'],
        ]);
    }

    public function incidents(Request $request, MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $window = (int) $request->query('window', 180);
        if (! in_array($window, [30, 60, 180, 1440, 0], true)) {
            $window = 180;
        }
        $rca = $this->buildFleetRca($service, $window);

        return view('mtr::overview.incidents', [
            'rca' => $rca,
            'window' => $window,
            'isAdmin' => SettingsStore::isAdminUser($request->user()),
        ]);
    }

    public function incidentsData(Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $window = (int) $request->query('window', 180);
        if (! in_array($window, [30, 60, 180, 1440, 0], true)) {
            $window = 180;
        }

        return response()->json([
            'ok' => true,
            'window' => $window,
            'rca' => $this->buildFleetRca($service, $window),
        ]);
    }

    /**
     * @return array{summary: array<string, mixed>, incidents: array<int, array<string, mixed>>, generated_at: string}
     */
    private function buildFleetRca(MtrDataService $service, int $windowMinutes = 180): array
    {
        $detailed = $service->snapshotStore()->listLatestDetailedPerDevice(250, $windowMinutes > 0 ? $windowMinutes : null);
        $deviceIds = [];
        foreach ($detailed as $snap) {
            if (! empty($snap['device_id']) && is_numeric($snap['device_id'])) {
                $deviceIds[] = (int) $snap['device_id'];
            }
        }
        $locations = FleetIncidentCorrelator::resolveDeviceLocations($deviceIds);

        return FleetIncidentCorrelator::correlate($detailed, $locations);
    }

    public function hopExplorer(Request $request, MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $days = (int) $request->query('days', 7);
        if (! in_array($days, [1, 7, 30, 0], true)) {
            $days = 7;
        }
        $search = trim((string) $request->query('q', ''));
        $kind = trim((string) $request->query('kind', 'all'));
        $sort = trim((string) $request->query('sort', 'paths_desc'));

        $detailed = $service->snapshotStore()->listDetailedRecent(500, $days > 0 ? $days : null);
        $deviceIds = [];
        foreach ($detailed as $snap) {
            if (! empty($snap['device_id']) && is_numeric($snap['device_id'])) {
                $deviceIds[] = (int) $snap['device_id'];
            }
        }
        $locations = FleetIncidentCorrelator::resolveDeviceLocations($deviceIds);
        $index = HopExplorerService::buildIndex($detailed, $locations, $search, $kind, $sort);

        return view('mtr::overview.hops', [
            'summary' => $index['summary'],
            'hops' => $index['hops'],
            'days' => $days,
            'search' => $search,
            'kind' => $kind,
            'sort' => $sort,
        ]);
    }

    public function hopDetail(Request $request, MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $ip = trim((string) $request->query('ip', ''));
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            abort(404, 'Invalid hop IP address.');
        }

        $days = (int) $request->query('days', 30);
        if (! in_array($days, [1, 7, 30, 0], true)) {
            $days = 30;
        }

        $detailed = $service->snapshotStore()->listDetailedRecent(600, $days > 0 ? $days : null);
        $deviceIds = [];
        foreach ($detailed as $snap) {
            if (! empty($snap['device_id']) && is_numeric($snap['device_id'])) {
                $deviceIds[] = (int) $snap['device_id'];
            }
        }
        $locations = FleetIncidentCorrelator::resolveDeviceLocations($deviceIds);
        $hop = HopExplorerService::inspectHop($ip, $detailed, $locations);

        $correlatedMetrics = null;
        if ($hop !== null && ! empty($hop['librenms_device_id'])) {
            $correlatedMetrics = LibreNmsMetricsCorrelator::correlateForDevice(
                (int) $hop['librenms_device_id'],
                null,
                ['loss' => $hop['avg_loss'] ?? 0.0, 'avg' => $hop['avg_rtt'] ?? 0.0]
            );
        }

        return view('mtr::overview.hop-show', [
            'ip' => $ip,
            'hop' => $hop,
            'correlatedMetrics' => $correlatedMetrics,
            'days' => $days,
        ]);
    }

    public function healthMap(Request $request, MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $ispFilter = trim((string) $request->query('isp', '')) ?: null;
        $window = (int) $request->query('window', 1440);
        if (! in_array($window, [60, 180, 1440, 0], true)) {
            $window = 1440;
        }

        $settings = SettingsStore::all();
        $vantages = $service->availableVantages($settings, $request->user());
        $detailed = $service->snapshotStore()->listLatestDetailedPerDevice(300, $window > 0 ? $window : null);
        $coords = GlobalHealthMapService::loadLibreNmsCoordinates();

        $mapData = GlobalHealthMapService::buildMapData(
            $detailed,
            $coords['locations'],
            $coords['device_locations'],
            $vantages,
            $ispFilter
        );

        return view('mtr::overview.map', [
            'mapData' => $mapData,
            'vantages' => $vantages,
            'window' => $window,
            'ispFilter' => $ispFilter ?? '',
            'defaultProtocol' => (string) $settings['default_protocol'],
            'defaultCount' => (int) $settings['default_count'],
        ]);
    }

    public function runBidirectional(Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $user = (string) ($request->user()?->username ?? 'user');
        $src = trim((string) $request->input('source_vantage', 'local'));
        $dst = trim((string) $request->input('remote_vantage', ''));
        $options = [
            'protocol' => (string) $request->input('protocol', SettingsStore::get('default_protocol', 'icmp')),
            'count' => (int) $request->input('count', SettingsStore::get('default_count', 10)),
            'port' => (int) $request->input('port', SettingsStore::get('default_tcp_port', 443)),
            'packet_size' => $request->filled('packet_size') ? (int) $request->input('packet_size') : null,
            'ip_version' => (string) $request->input('ip_version', 'auto'),
            'tos' => $request->filled('tos') ? (int) $request->input('tos') : 0,
            'resolve_dns' => $request->has('resolve_dns') ? (bool) $request->boolean('resolve_dns') : (bool) SettingsStore::get('resolve_dns', true),
        ];

        try {
            $service->assertRateLimit($user, false, $src, $dst);
            $service->assertVantageAccess($request->user(), $src);
            $service->assertVantageAccess($request->user(), $dst);
            $res = BidirectionalMtrService::run($service, $src, $dst, $user, $options);

            return response()->json($res);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function runMeshPair(Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $user = (string) ($request->user()?->username ?? 'user');
        $src = trim((string) $request->input('src', ''));
        $dst = trim((string) $request->input('dst', ''));

        try {
            $service->assertRateLimit($user);
            $res = $service->runMeshPair($src, $dst, $user, [
                'protocol' => (string) $request->input('protocol', SettingsStore::get('default_protocol', 'icmp')),
                'count' => (int) $request->input('count', SettingsStore::get('default_count', 10)),
            ]);

            return response()->json($res);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function runMtuDiscovery(Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $user = (string) ($request->user()?->username ?? 'user');
        $target = trim((string) $request->input('target', ''));
        $vantage = trim((string) $request->input('vantage', 'local')) ?: 'local';
        $ipVersion = strtolower(trim((string) $request->input('ip_version', '4')));

        try {
            $service->assertRateLimit($user, false, $vantage, $target);
            $service->assertVantageAccess($request->user(), $vantage);
            $res = MtuDiscoveryService::discover($target, $vantage, [
                'ip_version' => $ipVersion,
                'user' => $user,
            ]);

            return response()->json($res, ! empty($res['ok']) ? 200 : 422);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    public function synthetic(Request $request): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $settings = SettingsStore::all();
        $externalTargets = array_values(array_filter(
            (array) ($settings['external_targets'] ?? []),
            static fn (mixed $e): bool => is_array($e) && ! empty($e['enabled'])
        ));

        return view('mtr::overview.synthetic', [
            'externalTargets' => $externalTargets,
            'isAdmin' => SettingsStore::isAdminUser($request->user()),
        ]);
    }

    public function runSynthetic(Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $user = (string) ($request->user()?->username ?? 'user');
        $isAdmin = SettingsStore::isAdminUser($request->user());
        $testType = strtolower(trim((string) $request->input('test_type', 'full_experience')));
        $target = trim((string) $request->input('target', ''));

        if ($testType === 'iperf3' && ! $isAdmin) {
            return response()->json(['ok' => false, 'error' => 'Controlled iPerf3 throughput tests are restricted to LibreNMS administrators.'], 403);
        }

        $settings = SettingsStore::all();
        if (empty($settings['allow_custom_targets']) && ! $isAdmin) {
            $configured = [];
            foreach ((array) ($settings['external_targets'] ?? []) as $ext) {
                if (is_array($ext) && ! empty($ext['enabled']) && ! empty($ext['target'])) {
                    $configured[strtolower(trim((string) $ext['target']))] = true;
                }
            }
            if (! isset($configured[strtolower($target)])) {
                return response()->json(['ok' => false, 'error' => 'Custom targets are disabled for non-admin users. Select a configured External Target.'], 403);
            }
        }

        try {
            $service->assertRateLimit($user, false, 'synthetic', $target);
            $res = SyntheticMonitorService::run($testType, $target, [
                'port' => (int) $request->input('port', $testType === 'ntp' ? 123 : ($testType === 'udp_echo' ? 862 : ($testType === 'iperf3' ? 5201 : 443))),
                'scheme' => (string) $request->input('scheme', 'https'),
                'path' => (string) $request->input('path', '/'),
                'duration' => (int) $request->input('duration', 5),
                'opt_in_confirmed' => $request->boolean('opt_in_confirmed', false),
            ]);

            return response()->json($res, ! empty($res['ok']) ? 200 : 422);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    /**
     * GET /plugin/mtr/sites
     * Site Troubleshooting Workspace for 600+ enterprise/plant locations.
     */
    public function sites(Request $request, MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $locations = SiteWorkspaceService::listLocations();
        $selectedId = $request->filled('location_id') ? (int) $request->input('location_id') : 0;
        if ($selectedId <= 0 && $locations !== []) {
            // Default to first location with down devices, else first location alphabetically
            foreach ($locations as $loc) {
                if (($loc['down_count'] ?? 0) > 0) {
                    $selectedId = (int) $loc['id'];
                    break;
                }
            }
            if ($selectedId <= 0) {
                $selectedId = (int) $locations[0]['id'];
            }
        }

        $workspace = $selectedId > 0
            ? SiteWorkspaceService::buildWorkspace($selectedId, $service->snapshotStore())
            : null;

        return view('mtr::overview.sites', [
            'locations' => $locations,
            'selectedId' => $selectedId,
            'workspace' => $workspace,
        ]);
    }
}

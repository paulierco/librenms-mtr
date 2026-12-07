<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use LibreNMS\Plugins\Mtr\Services\SnapshotStore;
use RuntimeException;

final class MtrOverviewController extends Controller
{
    public function index(Request $request, MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $viewMode = strtolower(trim((string) $request->query('view', 'devices')));
        if (! in_array($viewMode, ['devices', 'history'], true)) {
            $viewMode = 'devices';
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

        if ($viewMode === 'devices' && $triggerFilter === null) {
            $rows = $store->listLatestPerDevice(200, $statusFilter, $vantageFilter);
        } else {
            $viewMode = 'history';
            $rows = $store->listRecent(200, $triggerFilter, $statusFilter);
            if ($vantageFilter !== null) {
                $rows = array_values(array_filter($rows, static fn (array $r): bool => (string) ($r['vantage_id'] ?? '') === $vantageFilter));
            }
        }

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

        return view('mtr::overview.index', [
            'stats' => $store->stats(),
            'snapshots' => $rows,
            'vantages' => $service->availableVantages($settings),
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
        ]);
    }

    public function runAdHoc(Request $request, MtrDataService $service): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $user = (string) ($request->user()?->username ?? 'user');
        $target = trim((string) $request->input('target', ''));

        try {
            $service->assertRateLimit($user);
            $result = $service->runAdHoc($target, [
                'vantage' => (string) $request->input('vantage', 'local'),
                'protocol' => (string) $request->input('protocol', SettingsStore::get('default_protocol', 'icmp')),
                'count' => (int) $request->input('count', SettingsStore::get('default_count', 10)),
                'port' => (int) $request->input('port', SettingsStore::get('default_tcp_port', 443)),
                'resolve_dns' => $request->has('resolve_dns') ? (bool) $request->boolean('resolve_dns') : (bool) SettingsStore::get('resolve_dns', true),
            ], $user, true);

            return response()->json($result);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }
}

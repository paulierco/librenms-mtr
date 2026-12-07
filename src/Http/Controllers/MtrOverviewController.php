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
use RuntimeException;

final class MtrOverviewController extends Controller
{
    public function index(Request $request, MtrDataService $service): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);

        $triggerFilter = trim((string) $request->query('trigger', '')) ?: null;
        $statusFilter = trim((string) $request->query('status', '')) ?: null;
        $settings = SettingsStore::all();

        return view('mtr::overview.index', [
            'stats' => $service->snapshotStore()->stats(),
            'snapshots' => $service->snapshotStore()->listRecent(50, $triggerFilter, $statusFilter),
            'vantages' => $service->availableVantages($settings),
            'triggerFilter' => $triggerFilter,
            'statusFilter' => $statusFilter,
            'defaultProtocol' => (string) $settings['default_protocol'],
            'defaultCount' => (int) $settings['default_count'],
            'defaultTcpPort' => (int) $settings['default_tcp_port'],
            'binaryCheck' => $service->runner()->testLocalBinary((string) $settings['mtr_binary']),
            'isAdmin' => (bool) ($request->user()?->isAdmin() ?? false),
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

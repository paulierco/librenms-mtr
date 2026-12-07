<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\View\View;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\MtrRunner;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;

final class MtrSettingsController extends Controller
{
    public function show(Request $request, MtrRunner $runner): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        abort_unless((bool) ($request->user()?->isAdmin() ?? false), 403);

        $settings = SettingsStore::all(true);

        return view('mtr::settings.index', [
            'settings' => $settings,
            'binaryCheck' => $runner->testLocalBinary((string) $settings['mtr_binary']),
            'webhookUrl' => route('mtr_plugin.webhook.alert'),
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        abort_unless((bool) ($request->user()?->isAdmin() ?? false), 403);

        $vantages = [];
        $names = (array) $request->input('vantage_name', []);
        $ids = (array) $request->input('vantage_id', []);
        $urls = (array) $request->input('vantage_url', []);
        $secrets = (array) $request->input('vantage_secret', []);
        $verifySsls = (array) $request->input('vantage_verify_ssl', []);
        $enableds = (array) $request->input('vantage_enabled', []);

        foreach ($names as $i => $name) {
            $nameStr = trim((string) $name);
            $urlStr = trim((string) ($urls[$i] ?? ''));
            if ($nameStr === '' || $urlStr === '') {
                continue;
            }
            $vantages[] = [
                'id' => trim((string) ($ids[$i] ?? '')),
                'name' => $nameStr,
                'url' => $urlStr,
                'secret' => trim((string) ($secrets[$i] ?? '')),
                'verify_ssl' => ! empty($verifySsls[$i]),
                'enabled' => ! empty($enableds[$i]),
            ];
        }

        $saved = SettingsStore::save([
            'mtr_binary' => (string) $request->input('mtr_binary', '/usr/bin/mtr'),
            'default_count' => (int) $request->input('default_count', 10),
            'default_protocol' => (string) $request->input('default_protocol', 'icmp'),
            'default_tcp_port' => (int) $request->input('default_tcp_port', 443),
            'max_hops' => (int) $request->input('max_hops', 30),
            'timeout' => (int) $request->input('timeout', 30),
            'rate_limit_per_minute' => (int) $request->input('rate_limit_per_minute', 15),
            'snapshot_retention_days' => (int) $request->input('snapshot_retention_days', 30),
            'snapshot_max_per_device' => (int) $request->input('snapshot_max_per_device', 100),
            'allow_custom_targets' => $request->boolean('allow_custom_targets'),
            'resolve_dns' => $request->boolean('resolve_dns'),
            'enrich_librenms' => $request->boolean('enrich_librenms'),
            'enrich_asn' => $request->boolean('enrich_asn'),
            'webhook_secret' => (string) $request->input('webhook_secret', ''),
            'clear_webhook_secret' => $request->boolean('clear_webhook_secret'),
            'vantages' => $vantages,
        ]);

        return redirect()
            ->route('mtr_plugin.settings')
            ->with($saved ? 'mtr_status' : 'mtr_error', $saved ? 'MTR settings saved.' : 'Failed to save settings (ensure plugin is enabled in LibreNMS).');
    }

    public function test(Request $request, MtrRunner $runner): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        abort_unless((bool) ($request->user()?->isAdmin() ?? false), 403);

        $binary = (string) $request->input('mtr_binary', SettingsStore::get('mtr_binary', '/usr/bin/mtr'));
        $local = $runner->testLocalBinary($binary);

        return response()->json([
            'ok' => $local['ok'],
            'local' => $local,
        ], $local['ok'] ? 200 : 422);
    }
}

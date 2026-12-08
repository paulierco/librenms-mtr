<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\View;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\MtrRunner;
use LibreNMS\Plugins\Mtr\Services\RemoteProbeInstaller;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use LibreNMS\Plugins\Mtr\Services\SnapshotStore;
use RuntimeException;

final class MtrSettingsController extends Controller
{
    public function show(Request $request, MtrRunner $runner): View
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $this->authorizeAdmin($request);

        $settings = SettingsStore::all(true);

        return view('mtr::settings.index', [
            'settings' => $settings,
            'binaryCheck' => $runner->testLocalBinary((string) $settings['mtr_binary']),
            'webhookUrl' => route('mtr_plugin.webhook.alert'),
            'availableGroups' => SettingsStore::availableDeviceGroups(),
            'availableDevices' => SettingsStore::availableDevices(),
            'probeInstallScript' => SettingsStore::probeInstallScript(),
            'storageInfo' => (new SnapshotStore())->storageInfo(),
            'embedded' => false,
        ]);
    }

    public function save(Request $request): RedirectResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $this->authorizeAdmin($request);

        $vantages = [];
        $names = (array) $request->input('vantage_name', []);
        $ids = (array) $request->input('vantage_id', []);
        $urls = (array) $request->input('vantage_url', []);
        $secrets = (array) $request->input('vantage_secret', []);
        $pollerGroups = (array) $request->input('vantage_poller_group', []);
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
                'poller_group' => $pollerGroups[$i] ?? null,
                'verify_ssl' => ! empty($verifySsls[$i]),
                'enabled' => ! empty($enableds[$i]),
            ];
        }

        $externalTargets = [];
        $extNames = (array) $request->input('ext_name', []);
        $extTargets = (array) $request->input('ext_target', []);
        $extProtos = (array) $request->input('ext_protocol', []);
        $extPorts = (array) $request->input('ext_port', []);
        $extWarnRtts = (array) $request->input('ext_warn_rtt', []);
        $extDegLosses = (array) $request->input('ext_deg_loss', []);
        $extEnableds = (array) $request->input('ext_enabled', []);

        foreach ($extTargets as $i => $tgt) {
            $tgtStr = trim((string) $tgt);
            if ($tgtStr === '') {
                continue;
            }
            $externalTargets[] = [
                'name' => trim((string) ($extNames[$i] ?? '')) ?: $tgtStr,
                'target' => $tgtStr,
                'protocol' => (string) ($extProtos[$i] ?? 'icmp'),
                'port' => (int) ($extPorts[$i] ?? 443),
                'warn_rtt_ms' => ($extWarnRtts[$i] ?? '') !== '' ? (float) $extWarnRtts[$i] : null,
                'degraded_loss_pct' => ($extDegLosses[$i] ?? '') !== '' ? (float) $extDegLosses[$i] : null,
                'enabled' => ! empty($extEnableds[$i]),
            ];
        }

        $groupThresholds = [];
        $gtGroups = (array) $request->input('gt_group', []);
        $gtWarnRtts = (array) $request->input('gt_warn_rtt', []);
        $gtDegLosses = (array) $request->input('gt_deg_loss', []);
        foreach ($gtGroups as $i => $grp) {
            $grpStr = trim((string) $grp);
            if ($grpStr === '') {
                continue;
            }
            $groupThresholds[] = [
                'group' => $grpStr,
                'warn_rtt_ms' => ($gtWarnRtts[$i] ?? '') !== '' ? (float) $gtWarnRtts[$i] : null,
                'degraded_loss_pct' => ($gtDegLosses[$i] ?? '') !== '' ? (float) $gtDegLosses[$i] : null,
            ];
        }

        $saved = SettingsStore::save([
            'device_tab' => $request->boolean('device_tab'),
            'mtr_binary' => (string) $request->input('mtr_binary', '/usr/bin/mtr'),
            'storage_driver' => (string) $request->input('storage_driver', 'auto'),
            'snapshot_db' => (string) $request->input('snapshot_db', ''),
            'default_count' => (int) $request->input('default_count', 10),
            'default_protocol' => (string) $request->input('default_protocol', 'icmp'),
            'default_tcp_port' => (int) $request->input('default_tcp_port', 443),
            'max_hops' => (int) $request->input('max_hops', 30),
            'timeout' => (int) $request->input('timeout', 30),
            'rate_limit_per_minute' => (int) $request->input('rate_limit_per_minute', 15),
            'snapshot_retention_days' => (int) $request->input('snapshot_retention_days', 30),
            'rollup_retention_days' => (int) $request->input('rollup_retention_days', 365),
            'baseline_retention_days' => (int) $request->input('baseline_retention_days', 0),
            'storage_quota_mb' => (int) $request->input('storage_quota_mb', 0),
            'snapshot_max_per_device' => (int) $request->input('snapshot_max_per_device', 100),
            'queue_mode' => (string) $request->input('queue_mode', 'sync'),
            'queue_driver' => (string) $request->input('queue_driver', 'database'),
            'max_concurrent_per_probe' => (int) $request->input('max_concurrent_per_probe', 4),
            'max_queue_depth' => (int) $request->input('max_queue_depth', 200),
            'outage_storm_limit' => (int) $request->input('outage_storm_limit', 3),
            'job_max_retries' => (int) $request->input('job_max_retries', 2),
            'allow_custom_targets' => $request->boolean('allow_custom_targets'),
            'resolve_dns' => $request->boolean('resolve_dns'),
            'enrich_librenms' => $request->boolean('enrich_librenms'),
            'enrich_asn' => $request->boolean('enrich_asn'),
            'schedule_enabled' => $request->boolean('schedule_enabled'),
            'schedule_frequency' => (string) $request->input('schedule_frequency', 'daily'),
            'schedule_time' => (string) $request->input('schedule_time', '06:00'),
            'schedule_groups' => (string) $request->input('schedule_groups', ''),
            'schedule_devices' => (string) $request->input('schedule_devices', ''),
            'schedule_as_baseline' => $request->boolean('schedule_as_baseline'),
            'schedule_max_devices' => (int) $request->input('schedule_max_devices', 25),
            'schedule_vantage_mode' => (string) $request->input('schedule_vantage_mode', 'auto'),
            'schedule_vantages' => (string) $request->input('schedule_vantages', ''),
            'webhook_secret' => (string) $request->input('webhook_secret', ''),
            'clear_webhook_secret' => $request->boolean('clear_webhook_secret'),
            'external_targets' => $externalTargets,
            'group_thresholds' => $groupThresholds,
            'vantages' => $vantages,
        ]);

        return redirect()
            ->back()
            ->with($saved ? 'mtr_status' : 'mtr_error', $saved ? 'MTR settings saved to LibreNMS database.' : 'Failed to save settings (ensure plugin "mtr" is enabled in LibreNMS).');
    }

    public function test(Request $request, MtrRunner $runner): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $this->authorizeAdmin($request);

        $binary = (string) $request->input('mtr_binary', SettingsStore::get('mtr_binary', '/usr/bin/mtr'));
        $local = $runner->testLocalBinary($binary);

        return response()->json([
            'ok' => $local['ok'],
            'local' => $local,
        ], $local['ok'] ? 200 : 422);
    }

    public function testVantage(Request $request, MtrRunner $runner): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $this->authorizeAdmin($request);

        $id = trim((string) $request->input('id', ''));
        $url = trim((string) $request->input('url', ''));
        $secret = trim((string) $request->input('secret', ''));
        $verifySsl = $request->has('verify_ssl') ? $request->boolean('verify_ssl') : true;

        // If secret field is blank in the UI, fall back to the stored encrypted secret for this vantage ID.
        if ($secret === '' && $id !== '') {
            foreach ((array) SettingsStore::get('vantages', []) as $v) {
                if (is_array($v) && ($v['id'] ?? '') === $id && ! empty($v['secret'])) {
                    $secret = (string) $v['secret'];
                    break;
                }
            }
        }

        $res = $runner->testRemoteVantage($url, $secret, $verifySsl);

        return response()->json($res, $res['ok'] ? 200 : 422);
    }

    public function installVantage(Request $request, RemoteProbeInstaller $installer): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $this->authorizeAdmin($request);

        $host = trim((string) $request->input('host', ''));
        $sshUser = trim((string) $request->input('ssh_user', ''));
        $sshPass = (string) $request->input('ssh_password', '');
        $sshPort = (int) $request->input('ssh_port', 22);
        $probePort = (int) $request->input('probe_port', 8765);
        $displayName = trim((string) $request->input('display_name', '')) ?: $host;
        $vantageId = trim((string) $request->input('vantage_id', '')) ?: $displayName;
        $pollerGroup = $request->input('poller_group');
        $autoRegister = $request->has('auto_register') ? $request->boolean('auto_register') : true;

        try {
            $res = $installer->install($host, $sshUser, $sshPass, $sshPort, $probePort);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }

        $registered = false;
        if ($res['ok'] && $autoRegister) {
            $all = SettingsStore::all(true);
            $vantages = (array) ($all['vantages'] ?? []);
            $normId = strtolower(trim((string) preg_replace('/[^a-z0-9_-]/i', '-', $vantageId), '-')) ?: 'poller-'.substr(md5($host), 0, 6);
            $vantages = array_values(array_filter($vantages, static fn (array $v): bool => ($v['id'] ?? '') !== $normId));
            $vantages[] = [
                'id' => $normId,
                'name' => $displayName,
                'url' => $res['url'],
                'secret' => $res['secret'],
                'poller_group' => ($pollerGroup !== null && $pollerGroup !== '' && is_numeric($pollerGroup)) ? (int) $pollerGroup : null,
                'verify_ssl' => false,
                'enabled' => true,
            ];
            $all['vantages'] = $vantages;
            $registered = SettingsStore::save($all);
        }

        return response()->json([
            'ok' => $res['ok'],
            'url' => $res['url'],
            'registered' => $registered,
            'output' => $res['output'],
            'error' => $res['error'] ?? null,
        ], $res['ok'] ? 200 : 422);
    }

    public function runSchedule(Request $request): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $this->authorizeAdmin($request);

        $settings = SettingsStore::all(true);
        $hasTargets = trim((string) ($settings['schedule_groups'] ?? '')) !== ''
            || trim((string) ($settings['schedule_devices'] ?? '')) !== ''
            || ! empty($settings['external_targets']);

        if (! $hasTargets) {
            return response()->json([
                'ok' => false,
                'error' => 'Save at least one Target Device Group, Specific Device, or External Target first.',
            ], 422);
        }

        $artisan = base_path('artisan');
        $phpBin = PHP_BINARY ?: '/usr/bin/php';
        $logDir = storage_path('app/librenms-mtr');
        if (! is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        $logFile = $logDir.'/last-schedule.log';
        $cmd = sprintf(
            'nohup %s %s mtr:capture --from-settings > %s 2>&1 &',
            escapeshellarg($phpBin),
            escapeshellarg($artisan),
            escapeshellarg($logFile)
        );
        @exec($cmd);

        return response()->json([
            'ok' => true,
            'message' => 'Scheduled capture started in background (using your saved Groups / Devices / External Targets). Refresh Fleet Overview in a moment to watch results arrive.',
        ]);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless(SettingsStore::isAdminUser($request->user()), 403);
    }
}

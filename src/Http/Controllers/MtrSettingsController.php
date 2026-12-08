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
use LibreNMS\Plugins\Mtr\Services\PrefixClassifier;
use LibreNMS\Plugins\Mtr\Services\ProbeSecurityPolicy;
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
            'duplicateSecretIds' => ProbeSecurityPolicy::findDuplicateSecrets((array) ($settings['vantages'] ?? [])),
            'segments' => ProbeSecurityPolicy::SEGMENTS,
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
        $segments = (array) $request->input('vantage_segment', []);
        $allowedRoles = (array) $request->input('vantage_allowed_roles', []);
        $allowCidrs = (array) $request->input('vantage_allow_cidrs', []);
        $denyCidrs = (array) $request->input('vantage_deny_cidrs', []);
        $secretExpires = (array) $request->input('vantage_secret_expires_at', []);
        $caCerts = (array) $request->input('vantage_ca_cert_path', []);
        $clientCerts = (array) $request->input('vantage_client_cert_path', []);
        $clientKeys = (array) $request->input('vantage_client_key_path', []);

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
                'segment' => trim((string) ($segments[$i] ?? 'general')),
                'allowed_roles' => trim((string) ($allowedRoles[$i] ?? '')),
                'allow_cidrs' => trim((string) ($allowCidrs[$i] ?? '')),
                'deny_cidrs' => trim((string) ($denyCidrs[$i] ?? '')),
                'secret_expires_at' => trim((string) ($secretExpires[$i] ?? '')),
                'ca_cert_path' => trim((string) ($caCerts[$i] ?? '')),
                'client_cert_path' => trim((string) ($clientCerts[$i] ?? '')),
                'client_key_path' => trim((string) ($clientKeys[$i] ?? '')),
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

        $testProfiles = [];
        $tpIds = (array) $request->input('tp_id', []);
        $tpNames = (array) $request->input('tp_name', []);
        $tpPurposes = (array) $request->input('tp_purpose', []);
        $tpProtos = (array) $request->input('tp_protocol', []);
        $tpPorts = (array) $request->input('tp_port', []);
        $tpToses = (array) $request->input('tp_tos', []);
        $tpSizes = (array) $request->input('tp_packet_size', []);
        $tpCounts = (array) $request->input('tp_count', []);
        $tpScheds = (array) $request->input('tp_schedule', []);
        $tpVantages = (array) $request->input('tp_vantage', []);
        $tpTargets = (array) $request->input('tp_targets', []);
        $tpWarnRtts = (array) $request->input('tp_warn_rtt', []);
        $tpDegLosses = (array) $request->input('tp_deg_loss', []);
        $tpRetentions = (array) $request->input('tp_retention', []);
        $tpExclMaint = (array) $request->input('tp_exclude_maintenance', []);
        $tpConfirm = (array) $request->input('tp_confirm_repeat', []);
        $tpRetries = (array) $request->input('tp_max_retries', []);
        $tpEnabled = (array) $request->input('tp_enabled', []);

        foreach ($tpNames as $i => $tpName) {
            $nStr = trim((string) $tpName);
            if ($nStr === '') {
                continue;
            }
            $testProfiles[] = [
                'id' => trim((string) ($tpIds[$i] ?? '')),
                'name' => $nStr,
                'purpose' => trim((string) ($tpPurposes[$i] ?? '')),
                'protocol' => (string) ($tpProtos[$i] ?? 'icmp'),
                'port' => (int) ($tpPorts[$i] ?? 443),
                'tos' => (int) ($tpToses[$i] ?? 0),
                'packet_size' => (int) ($tpSizes[$i] ?? 64),
                'count' => (int) ($tpCounts[$i] ?? 10),
                'schedule' => (string) ($tpScheds[$i] ?? 'manual'),
                'vantage' => (string) ($tpVantages[$i] ?? 'auto'),
                'targets' => (string) ($tpTargets[$i] ?? ''),
                'warn_rtt_ms' => ($tpWarnRtts[$i] ?? '') !== '' ? (float) $tpWarnRtts[$i] : null,
                'degraded_loss_pct' => ($tpDegLosses[$i] ?? '') !== '' ? (float) $tpDegLosses[$i] : null,
                'retention_days' => (int) ($tpRetentions[$i] ?? 30),
                'exclude_maintenance' => ! empty($tpExclMaint[$i]),
                'confirm_repeat' => ! empty($tpConfirm[$i]),
                'max_retries' => (int) ($tpRetries[$i] ?? 1),
                'enabled' => ! empty($tpEnabled[$i]),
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
            'rate_limit_per_probe' => (int) $request->input('rate_limit_per_probe', 60),
            'rate_limit_per_target' => (int) $request->input('rate_limit_per_target', 20),
            'rate_limit_global' => (int) $request->input('rate_limit_global', 120),
            'require_https_probes' => $request->boolean('require_https_probes'),
            'require_probe_secret' => $request->boolean('require_probe_secret'),
            'enforce_secret_expiry' => $request->boolean('enforce_secret_expiry'),
            'target_allow_cidrs' => (string) $request->input('target_allow_cidrs', ''),
            'target_deny_cidrs' => (string) $request->input('target_deny_cidrs', ''),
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
            'adaptive_probing_enabled' => $request->boolean('adaptive_probing_enabled'),
            'adaptive_healthy_interval' => (int) $request->input('adaptive_healthy_interval', 60),
            'adaptive_critical_interval' => (int) $request->input('adaptive_critical_interval', 15),
            'adaptive_warning_interval' => (int) $request->input('adaptive_warning_interval', 5),
            'adaptive_degraded_interval' => (int) $request->input('adaptive_degraded_interval', 1),
            'adaptive_recovery_interval' => (int) $request->input('adaptive_recovery_interval', 5),
            'adaptive_degraded_burst_minutes' => (int) $request->input('adaptive_degraded_burst_minutes', 15),
            'adaptive_critical_groups' => (string) $request->input('adaptive_critical_groups', ''),
            'webhook_secret' => (string) $request->input('webhook_secret', ''),
            'clear_webhook_secret' => $request->boolean('clear_webhook_secret'),
            'api_token' => (string) $request->input('api_token', ''),
            'clear_api_token' => $request->boolean('clear_api_token'),
            'offline_mode' => $request->boolean('offline_mode'),
            'show_device_overview_topology' => $request->boolean('show_device_overview_topology'),
            'nautobot_url' => (string) $request->input('nautobot_url', ''),
            'nautobot_token' => (string) $request->input('nautobot_token', ''),
            'clear_nautobot_token' => $request->boolean('clear_nautobot_token'),
            'nautobot_verify_ssl' => $request->boolean('nautobot_verify_ssl', true),
            'prefix_classifications' => PrefixClassifier::parseTextRules((string) $request->input('prefix_classifications_text', ''), 'manual'),
            'external_targets' => $externalTargets,
            'group_thresholds' => $groupThresholds,
            'test_profiles' => $testProfiles,
            'vantages' => $vantages,
        ]);

        $statusMsg = 'MTR settings saved to LibreNMS database.';
        if ($saved) {
            $fresh = SettingsStore::all(true);
            $dups = ProbeSecurityPolicy::findDuplicateSecrets((array) ($fresh['vantages'] ?? []));
            if ($dups !== []) {
                $statusMsg .= ' Warning: duplicate HMAC secret detected on probes: '.implode(', ', $dups).'. Each remote probe should have its own unique secret.';
            }
        }

        return redirect()
            ->back()
            ->with($saved ? 'mtr_status' : 'mtr_error', $saved ? $statusMsg : 'Failed to save settings (ensure plugin "mtr" is enabled in LibreNMS).');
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

        $tlsOptions = [
            'ca_cert_path' => trim((string) $request->input('ca_cert_path', '')),
            'client_cert_path' => trim((string) $request->input('client_cert_path', '')),
            'client_key_path' => trim((string) $request->input('client_key_path', '')),
        ];

        // If secret or mTLS fields are blank in the UI, fall back to the stored settings for this vantage ID.
        if ($id !== '') {
            foreach ((array) SettingsStore::get('vantages', []) as $v) {
                if (is_array($v) && ($v['id'] ?? '') === $id) {
                    if ($secret === '' && ! empty($v['secret'])) {
                        $secret = (string) $v['secret'];
                    }
                    foreach (['ca_cert_path', 'client_cert_path', 'client_key_path'] as $tk) {
                        if ($tlsOptions[$tk] === '' && ! empty($v[$tk])) {
                            $tlsOptions[$tk] = (string) $v[$tk];
                        }
                    }
                    break;
                }
            }
        }

        $res = $runner->testRemoteVantage($url, $secret, $verifySsl, $tlsOptions);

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
        $expectedFingerprint = trim((string) $request->input('expected_host_key_fingerprint', '')) ?: null;

        try {
            $res = $installer->install($host, $sshUser, $sshPass, $sshPort, $probePort, null, $expectedFingerprint);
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
                'verify_ssl' => true,
                'enabled' => true,
                'segment' => 'general',
                'secret_expires_at' => gmdate('Y-m-d', time() + (90 * 86400)),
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

    public function runProfile(Request $request): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $this->authorizeAdmin($request);

        $profileId = trim((string) $request->input('profile', ''));
        $profile = SettingsStore::findTestProfile($profileId, SettingsStore::all(true));
        if ($profile === null) {
            return response()->json(['ok' => false, 'error' => 'Saved test profile not found. Click Save Settings first.'], 404);
        }
        if (trim((string) ($profile['targets'] ?? '')) === '') {
            return response()->json(['ok' => false, 'error' => "Profile '{$profile['name']}' has no targets configured (add device groups, hostnames, or IPs)."], 422);
        }

        $artisan = base_path('artisan');
        $phpBin = PHP_BINARY ?: '/usr/bin/php';
        $logDir = storage_path('app/librenms-mtr');
        if (! is_dir($logDir)) {
            @mkdir($logDir, 0775, true);
        }
        $logFile = $logDir.'/profile-'.preg_replace('/[^a-z0-9_-]/i', '_', (string) $profile['id']).'.log';
        $cmd = sprintf(
            'nohup %s %s mtr:capture --profile=%s > %s 2>&1 &',
            escapeshellarg($phpBin),
            escapeshellarg($artisan),
            escapeshellarg((string) $profile['id']),
            escapeshellarg($logFile)
        );
        @exec($cmd);

        return response()->json([
            'ok' => true,
            'message' => "Profile '{$profile['name']}' started in background.",
        ]);
    }

    /**
     * POST /plugin/mtr/settings/sync-nautobot-prefixes
     * Import IPAM prefix classifications from an on-premises Nautobot instance.
     */
    public function syncNautobotPrefixes(Request $request): JsonResponse
    {
        abort_unless(MtrServiceProvider::isEnabled(), 404);
        $this->authorizeAdmin($request);

        $settings = SettingsStore::all();
        $url = trim((string) $request->input('nautobot_url', $settings['nautobot_url'] ?? ''));
        $token = trim((string) $request->input('nautobot_token', ''));
        if ($token === '') {
            $token = trim((string) ($settings['nautobot_token'] ?? ''));
        }
        $verifySsl = $request->has('nautobot_verify_ssl')
            ? $request->boolean('nautobot_verify_ssl')
            : (bool) ($settings['nautobot_verify_ssl'] ?? true);

        try {
            $imported = PrefixClassifier::importFromNautobot($url, $token, $verifySsl);
            if ($imported === []) {
                return response()->json(['ok' => false, 'error' => 'Connected to Nautobot, but no prefixes with roles/descriptions were found.'], 422);
            }

            // Merge with existing manual prefixes (Nautobot prefixes overwrite matching CIDRs)
            $merged = [];
            foreach ((array) ($settings['prefix_classifications'] ?? []) as $existing) {
                if (is_array($existing) && ! empty($existing['prefix'])) {
                    $merged[(string) $existing['prefix']] = $existing;
                }
            }
            foreach ($imported as $item) {
                $merged[$item['prefix']] = $item;
            }
            $finalList = array_values($merged);

            SettingsStore::save([
                'nautobot_url' => $url,
                'nautobot_verify_ssl' => $verifySsl,
                'prefix_classifications' => $finalList,
            ]);

            return response()->json([
                'ok' => true,
                'imported_count' => count($imported),
                'total_count' => count($finalList),
                'text' => PrefixClassifier::formatRulesToText($finalList),
                'message' => 'Imported '.count($imported).' prefix classification(s) from Nautobot.',
            ]);
        } catch (RuntimeException $e) {
            return response()->json(['ok' => false, 'error' => $e->getMessage()], 422);
        }
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless(SettingsStore::isAdminUser($request->user()), 403);
    }
}

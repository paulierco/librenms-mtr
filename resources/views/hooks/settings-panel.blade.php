@php
    $isEmbedded = ! empty($embedded);
    $vantagesList = $settings['vantages'] ?? [];
    $externalTargetsList = $settings['external_targets'] ?? [];
    $groupsCatalog = $availableGroups ?? [];
    $devicesCatalog = $availableDevices ?? [];
    $dupSecretMap = array_flip($duplicateSecretIds ?? []);
    $segmentsCatalog = $segments ?? [
        'general' => 'General',
        'corporate_it' => 'Corporate IT',
        'wan_backbone' => 'WAN Backbone',
        'datacenter' => 'Datacenter',
        'internal_ot' => 'Internal OT',
        'internet_facing' => 'Internet-Facing',
    ];
@endphp

<style>
.mtr-settings-wrap { max-width: 1440px; margin: 0 auto 36px; padding: 4px 8px; }
.mtr-settings-topbar {
    position: sticky; top: 52px; z-index: 40;
    display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 12px;
    padding: 14px 18px; margin-bottom: 18px;
    background: var(--tw-bg-opacity, #fff); background: rgba(255,255,255,0.92);
    backdrop-filter: blur(8px); -webkit-backdrop-filter: blur(8px);
    border: 1px solid rgba(128,128,128,0.18); border-radius: 12px;
    box-shadow: 0 4px 16px rgba(0,0,0,0.05);
}
.dark .mtr-settings-topbar, body.dark-mode .mtr-settings-topbar { background: rgba(24,28,34,0.92); }
.mtr-settings-layout { display: flex; gap: 20px; align-items: flex-start; }
.mtr-settings-nav {
    width: 245px; flex-shrink: 0; position: sticky; top: 126px;
    background: rgba(128,128,128,0.04); border: 1px solid rgba(128,128,128,0.16);
    border-radius: 12px; padding: 8px;
}
.mtr-nav-btn {
    width: 100%; display: flex; align-items: center; justify-content: space-between; gap: 8px;
    text-align: left; border: none; background: transparent; color: inherit;
    padding: 9px 12px; border-radius: 8px; font-size: 13px; font-weight: 500;
    cursor: pointer; transition: background 0.14s ease, color 0.14s ease; margin-bottom: 2px;
}
.mtr-nav-btn:hover { background: rgba(51,122,183,0.10); }
.mtr-nav-btn.is-active { background: #2563eb; color: #fff; font-weight: 600; box-shadow: 0 2px 6px rgba(37,99,235,0.28); }
.mtr-nav-btn .mtr-nav-pill {
    font-size: 10px; padding: 1px 7px; border-radius: 10px;
    background: rgba(128,128,128,0.16); font-weight: 600;
}
.mtr-nav-btn.is-active .mtr-nav-pill { background: rgba(255,255,255,0.22); color: #fff; }
.mtr-settings-main { flex: 1; min-width: 0; }
.mtr-settings-main .panel.panel-default {
    border-radius: 12px; border: 1px solid rgba(128,128,128,0.18);
    box-shadow: 0 2px 10px rgba(0,0,0,0.04); margin-bottom: 18px; overflow: hidden;
}
.mtr-settings-main .panel-default > .panel-heading {
    background: rgba(128,128,128,0.05); border-bottom: 1px solid rgba(128,128,128,0.14);
    padding: 12px 18px; font-size: 14px;
}
.mtr-settings-main .panel-body { padding: 18px 20px; }
.mtr-settings-main .form-control { border-radius: 6px; }
.mtr-settings-main .btn { border-radius: 6px; }
.mtr-settings-main .checkbox-inline { margin-right: 14px; margin-bottom: 6px; margin-left: 0 !important; }
.mtr-tab-hidden { display: none !important; }
.mtr-chip-box { display: flex; flex-wrap: wrap; gap: 5px; margin-top: 6px; min-height: 24px; }
.mtr-chip { display: inline-flex; align-items: center; gap: 5px; padding: 2px 8px; border-radius: 12px; font-size: 11px; background: rgba(37,99,235,0.14); color: #2563eb; border: 1px solid rgba(37,99,235,0.34); font-weight: 600; }
.mtr-chip button { border: none; background: transparent; color: #dc2626; font-weight: 700; cursor: pointer; padding: 0 2px; line-height: 1; }
.mtr-chip button:hover { color: #991b1b; }
@media (max-width: 960px) {
    .mtr-settings-layout { flex-direction: column; }
    .mtr-settings-nav { width: 100%; position: static; display: flex; flex-wrap: wrap; gap: 4px; }
    .mtr-nav-btn { width: auto; flex: 1 1 auto; }
}
</style>

<div class="mtr-settings-wrap" id="mtr-settings-root"
     data-test-url="{{ route('mtr_plugin.settings.test') }}"
     data-test-vantage-url="{{ route('mtr_plugin.settings.test_vantage') }}"
     data-install-vantage-url="{{ route('mtr_plugin.settings.install_vantage') }}"
     data-run-schedule-url="{{ route('mtr_plugin.settings.run_schedule') }}"
     data-run-profile-url="{{ route('mtr_plugin.settings.run_profile') }}"
     data-csrf="{{ csrf_token() }}">

    <div class="mtr-settings-topbar">
        <div>
            <h3 style="margin: 0; font-weight: 700; font-size: 19px; display: flex; align-items: center; gap: 8px;">
                <span style="display:inline-flex;align-items:center;justify-content:center;width:30px;height:30px;border-radius:8px;background:rgba(37,99,235,0.14);color:#2563eb;"><i class="fa fa-random"></i></span>
                LibreNMS-MTR Settings
                @if (! empty($settings['has_db_settings']))
                    <span class="label label-info" style="font-size: 11px; border-radius: 10px; padding: 3px 8px;">DB overrides active</span>
                @else
                    <span class="label label-default" style="font-size: 11px; border-radius: 10px; padding: 3px 8px;">Defaults / .env</span>
                @endif
            </h3>
            <small style="opacity: 0.72;">Stored in LibreNMS (<code>plugins.settings</code>, secrets encrypted at rest) — no config edits or <code>config:clear</code> needed.</small>
        </div>
        <div style="display: flex; gap: 8px; flex-wrap: wrap; align-items: center;">
            <a href="{{ route('mtr_plugin.sites') }}" class="btn btn-default btn-sm"><i class="fa fa-building"></i> Site Workspace</a>
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm"><i class="fa fa-globe"></i> Fleet Overview</a>
            <button type="submit" form="mtr-settings-form" class="btn btn-primary btn-sm" style="background:#2563eb;border-color:#2563eb;font-weight:600;padding:6px 14px;"><i class="fa fa-save"></i> Save Settings</button>
        </div>
    </div>

    @if (session('mtr_status'))
        <div class="alert alert-success" style="border-radius: 10px;">{{ session('mtr_status') }}</div>
    @endif
    @if (session('mtr_error'))
        <div class="alert alert-danger" style="border-radius: 10px;">{{ session('mtr_error') }}</div>
    @endif

    <div class="mtr-settings-layout">
        <nav class="mtr-settings-nav" aria-label="MTR Settings sections">
            <button type="button" class="mtr-nav-btn is-active" data-mtr-nav="general">
                <span><i class="fa fa-sliders" style="width:16px;"></i> General &amp; Offline</span>
            </button>
            <button type="button" class="mtr-nav-btn" data-mtr-nav="security">
                <span><i class="fa fa-shield" style="width:16px;"></i> Security &amp; Limits</span>
            </button>
            <button type="button" class="mtr-nav-btn" data-mtr-nav="storage">
                <span><i class="fa fa-database" style="width:16px;"></i> Storage &amp; Schedule</span>
            </button>
            <button type="button" class="mtr-nav-btn" data-mtr-nav="profiles">
                <span><i class="fa fa-bullseye" style="width:16px;"></i> Targets &amp; Profiles</span>
                <span class="mtr-nav-pill">{{ count($settings['test_profiles'] ?? []) }}</span>
            </button>
            <button type="button" class="mtr-nav-btn" data-mtr-nav="integrations">
                <span><i class="fa fa-plug" style="width:16px;"></i> API, MCP &amp; Webhook</span>
            </button>
            <button type="button" class="mtr-nav-btn" data-mtr-nav="probes">
                <span><i class="fa fa-server" style="width:16px;"></i> Remote Probes</span>
                <span class="mtr-nav-pill">{{ count($vantagesList) }}</span>
            </button>
            <div style="border-top: 1px solid rgba(128,128,128,0.16); margin: 6px 4px;"></div>
            <button type="button" class="mtr-nav-btn" data-mtr-nav="all">
                <span><i class="fa fa-list-ul" style="width:16px;"></i> Show All Sections</span>
            </button>
        </nav>

        <div class="mtr-settings-main">
    <form id="mtr-settings-form" method="POST" action="{{ route('mtr_plugin.settings.save') }}">
        @csrf

        <div class="panel panel-default" data-mtr-tab="general">
            <div class="panel-heading"><strong><i class="fa fa-cog"></i> General, Local MTR Binary &amp; Probe Defaults</strong></div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-sm-6 form-group">
                        <label>MTR Binary Path</label>
                        <div class="input-group input-group-sm">
                            <input type="text" id="mtr-binary-input" name="mtr_binary" class="form-control" value="{{ $settings['mtr_binary'] }}">
                            <span class="input-group-btn">
                                <button type="button" id="mtr-test-bin-btn" class="btn btn-default"><i class="fa fa-stethoscope"></i> Test Binary</button>
                            </span>
                        </div>
                        <p class="help-block" id="mtr-bin-status" style="margin-bottom: 0;">
                            @if ($binaryCheck['ok'])
                                <span class="text-success"><i class="fa fa-check"></i> {{ $binaryCheck['version'] }}</span>
                            @else
                                <span class="text-danger"><i class="fa fa-times"></i> {{ $binaryCheck['error'] ?? 'Not executable' }}</span>
                            @endif
                        </p>
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Default Protocol</label>
                        <select name="default_protocol" class="form-control input-sm">
                            <option value="icmp" {{ $settings['default_protocol'] === 'icmp' ? 'selected' : '' }}>ICMP</option>
                            <option value="tcp" {{ $settings['default_protocol'] === 'tcp' ? 'selected' : '' }}>TCP</option>
                            <option value="udp" {{ $settings['default_protocol'] === 'udp' ? 'selected' : '' }}>UDP</option>
                        </select>
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Default TCP Port</label>
                        <input type="number" name="default_tcp_port" min="1" max="65535" class="form-control input-sm" value="{{ $settings['default_tcp_port'] }}">
                    </div>
                </div>

                <div class="row">
                    <div class="col-sm-3 form-group">
                        <label>Default Cycles (3–50)</label>
                        <input type="number" name="default_count" min="3" max="50" class="form-control input-sm" value="{{ $settings['default_count'] }}">
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Max Hops (5–64)</label>
                        <input type="number" name="max_hops" min="5" max="64" class="form-control input-sm" value="{{ $settings['max_hops'] }}">
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Timeout (seconds)</label>
                        <input type="number" name="timeout" min="5" max="120" class="form-control input-sm" value="{{ $settings['timeout'] }}">
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Rate Limit / User / Min</label>
                        <input type="number" name="rate_limit_per_minute" min="1" max="120" class="form-control input-sm" value="{{ $settings['rate_limit_per_minute'] }}">
                    </div>
                </div>

                <div class="row">
                    <div class="col-sm-12 form-group" style="margin-bottom: 0;">
                        <label class="checkbox-inline"><input type="checkbox" name="device_tab" value="1" {{ ! empty($settings['device_tab']) ? 'checked' : '' }}> Show MTR tab on device pages</label>
                        <label class="checkbox-inline"><input type="checkbox" name="show_device_overview_topology" value="1" {{ ! array_key_exists('show_device_overview_topology', $settings) || ! empty($settings['show_device_overview_topology']) ? 'checked' : '' }}> Show Combined Multi-Vantage Path Topology on Device Overview</label>
                        <label class="checkbox-inline"><input type="checkbox" name="allow_custom_targets" value="1" {{ ! empty($settings['allow_custom_targets']) ? 'checked' : '' }}> Allow custom targets for non-admins <small style="opacity:0.7;">(disabled by default for OT/Enterprise)</small></label>
                        <label class="checkbox-inline"><input type="checkbox" name="resolve_dns" value="1" {{ ! empty($settings['resolve_dns']) ? 'checked' : '' }}> Resolve reverse DNS</label>
                        <label class="checkbox-inline"><input type="checkbox" name="enrich_librenms" value="1" {{ ! empty($settings['enrich_librenms']) ? 'checked' : '' }}> Enrich LibreNMS inventory</label>
                        <label class="checkbox-inline"><input type="checkbox" name="enrich_asn" value="1" {{ ! empty($settings['enrich_asn']) ? 'checked' : '' }}> Enrich public ISP ASN</label>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-mtr-tab="security">
            <div class="panel-heading"><strong><i class="fa fa-shield"></i> Probe Security, CIDR Policy &amp; Multi-Tier Rate Limiting</strong></div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-sm-3 form-group">
                        <label>Per-Probe Limit / Min</label>
                        <input type="number" name="rate_limit_per_probe" min="1" max="600" class="form-control input-sm" value="{{ $settings['rate_limit_per_probe'] ?? 60 }}">
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Per-Target Limit / Min</label>
                        <input type="number" name="rate_limit_per_target" min="1" max="300" class="form-control input-sm" value="{{ $settings['rate_limit_per_target'] ?? 20 }}">
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Global Limit / Min</label>
                        <input type="number" name="rate_limit_global" min="1" max="2000" class="form-control input-sm" value="{{ $settings['rate_limit_global'] ?? 120 }}">
                    </div>
                    <div class="col-sm-3 form-group" style="padding-top: 22px;">
                        <label class="checkbox-inline" title="Reject remote probes using plaintext http://"><input type="checkbox" name="require_https_probes" value="1" {{ ! empty($settings['require_https_probes']) ? 'checked' : '' }}> Require HTTPS probes</label>
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-6 form-group">
                        <label>Global Target CIDR Allowlist <small style="font-weight:normal;opacity:0.75;">(optional; comma-separated)</small></label>
                        <input type="text" name="target_allow_cidrs" class="form-control input-sm" style="font-family:monospace;" placeholder="e.g. 10.0.0.0/8, 172.16.0.0/12, 192.168.0.0/16" value="{{ $settings['target_allow_cidrs'] ?? '' }}">
                    </div>
                    <div class="col-sm-6 form-group">
                        <label>Global Target CIDR Denylist <small style="font-weight:normal;opacity:0.75;">(optional; blocks loopback/link-local/OT)</small></label>
                        <input type="text" name="target_deny_cidrs" class="form-control input-sm" style="font-family:monospace;" placeholder="e.g. 127.0.0.0/8, 169.254.0.0/16, ::1/128" value="{{ $settings['target_deny_cidrs'] ?? '' }}">
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-12 form-group" style="margin-bottom: 0;">
                        <label class="checkbox-inline"><input type="checkbox" name="require_probe_secret" value="1" {{ ! array_key_exists('require_probe_secret', $settings) || ! empty($settings['require_probe_secret']) ? 'checked' : '' }}> Require mandatory unique HMAC secret per remote probe</label>
                        <label class="checkbox-inline"><input type="checkbox" name="enforce_secret_expiry" value="1" {{ ! array_key_exists('enforce_secret_expiry', $settings) || ! empty($settings['enforce_secret_expiry']) ? 'checked' : '' }}> Enforce probe secret expiration dates</label>
                        <span style="font-size: 11px; opacity: 0.75; margin-left: 8px;">Audit log: <code>storage/app/librenms-mtr/audit.log</code></span>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-mtr-tab="storage">
            <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
                <strong>Snapshot Storage, Rollups &amp; Retention</strong>
                @if (! empty($storageInfo))
                    @php
                        $drv = (string) ($storageInfo['driver'] ?? 'json');
                        $drvBadge = $drv === 'mysql' ? 'label-primary' : ($drv === 'sqlite' ? 'label-success' : 'label-info');
                        $drvLabel = $drv === 'mysql' ? 'MySQL / MariaDB Active' : ($drv === 'sqlite' ? 'SQLite WAL Active' : 'JSON File Fallback');
                    @endphp
                    <span style="font-size: 11px;">
                        <span class="label {{ $drvBadge }}">{{ $drvLabel }}</span>
                        <span style="font-family: monospace; margin-left: 6px; opacity: 0.85;">{{ $storageInfo['size_human'] ?? '0 B' }} · {{ (int) ($storageInfo['count'] ?? 0) }} raw @if ((int) ($storageInfo['rollup_count'] ?? 0) > 0) · {{ (int) $storageInfo['rollup_count'] }} rollups @endif</span>
                    </span>
                @endif
            </div>
            <div class="panel-body">
                @if (! empty($storageInfo))
                    <div style="font-size: 11.5px; margin-bottom: 10px; padding: 7px 10px; border-radius: 4px; background: rgba(128,128,128,0.06); border: 1px solid rgba(128,128,128,0.2);">
                        <strong>Active Backend:</strong> <code>{{ $storageInfo['path'] ?? '' }}</code>
                        @if (($storageInfo['driver'] ?? 'json') !== 'mysql')
                            <span style="opacity: 0.8; margin-left: 6px;">— For multi-web-server HA or large fleets, switch to <strong>MySQL / MariaDB</strong> and run <code>php artisan mtr:migrate-storage --to=mysql --switch-settings</code>.</span>
                        @endif
                    </div>
                @endif
                <div class="row">
                    <div class="col-sm-4 form-group">
                        <label>Storage Backend</label>
                        <select name="storage_driver" class="form-control input-sm">
                            <option value="auto" {{ ($settings['storage_driver'] ?? 'auto') === 'auto' ? 'selected' : '' }}>Auto (SQLite WAL / JSON Fallback — Default)</option>
                            <option value="mysql" {{ ($settings['storage_driver'] ?? 'auto') === 'mysql' ? 'selected' : '' }}>MySQL / MariaDB (Enterprise / Multi-Web HA)</option>
                            <option value="sqlite" {{ ($settings['storage_driver'] ?? 'auto') === 'sqlite' ? 'selected' : '' }}>SQLite WAL (Single Server)</option>
                            <option value="json" {{ ($settings['storage_driver'] ?? 'auto') === 'json' ? 'selected' : '' }}>JSON File (Testing / Small)</option>
                        </select>
                    </div>
                    <div class="col-sm-5 form-group">
                        <label>SQLite / JSON File Path <small style="font-weight: normal; opacity: 0.75;">(ignored when using MySQL)</small></label>
                        <input type="text" name="snapshot_db" class="form-control input-sm" style="font-family: monospace;" placeholder="/opt/librenms/storage/app/librenms-mtr/snapshots.sqlite" value="{{ $settings['snapshot_db'] ?? '' }}">
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Max Snapshots / Device</label>
                        <input type="number" name="snapshot_max_per_device" min="10" max="5000" class="form-control input-sm" value="{{ $settings['snapshot_max_per_device'] }}">
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-3 form-group" style="margin-bottom: 0;">
                        <label>Raw Retention (Days)</label>
                        <input type="number" name="snapshot_retention_days" min="1" max="365" class="form-control input-sm" value="{{ $settings['snapshot_retention_days'] }}">
                    </div>
                    <div class="col-sm-3 form-group" style="margin-bottom: 0;">
                        <label>Rollup Retention (Days)</label>
                        <input type="number" name="rollup_retention_days" min="30" max="1825" class="form-control input-sm" title="Hourly & daily aggregated metrics retention (independent of raw retention)" value="{{ $settings['rollup_retention_days'] ?? 365 }}">
                    </div>
                    <div class="col-sm-3 form-group" style="margin-bottom: 0;">
                        <label>Baseline Cleanup (Days)</label>
                        <input type="number" name="baseline_retention_days" min="0" max="730" class="form-control input-sm" title="Auto-remove obsolete baselines older than N days (always keeps newest baseline per device & location; 0 = keep forever)" value="{{ $settings['baseline_retention_days'] ?? 0 }}">
                    </div>
                    <div class="col-sm-3 form-group" style="margin-bottom: 0;">
                        <label>Storage Quota (MB)</label>
                        <input type="number" name="storage_quota_mb" min="0" max="10240" class="form-control input-sm" title="Auto-trim oldest non-baseline raw snapshots if storage exceeds N MB (0 = unlimited)" value="{{ $settings['storage_quota_mb'] ?? 0 }}">
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-mtr-tab="storage">
            <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
                <strong>Asynchronous Job Queue &amp; Concurrency Control</strong>
                <a href="{{ route('mtr_plugin.jobs') }}" class="btn btn-xs btn-default"><i class="fa fa-tasks"></i> Open Job Queue Monitor</a>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top: 0;">Move alert storms and scheduled captures out of PHP web requests into a background worker pool (<code>php artisan mtr:worker</code> or optional Redis queue) with per-probe concurrency caps, priority queues, deduplication, and shared-location outage storm backpressure.</p>
                <div class="row">
                    <div class="col-sm-3 form-group" style="margin-bottom: 0;">
                        <label>Execution Mode</label>
                        <select name="queue_mode" class="form-control input-sm">
                            <option value="sync" {{ ($settings['queue_mode'] ?? 'sync') === 'sync' ? 'selected' : '' }}>Sync (Inline — Default)</option>
                            <option value="async" {{ ($settings['queue_mode'] ?? 'sync') === 'async' ? 'selected' : '' }}>Async Worker Pool (Enterprise)</option>
                        </select>
                    </div>
                    <div class="col-sm-3 form-group" style="margin-bottom: 0;">
                        <label>Queue Backend</label>
                        <select name="queue_driver" class="form-control input-sm">
                            <option value="database" {{ ($settings['queue_driver'] ?? 'database') === 'database' ? 'selected' : '' }}>Database (mtr_jobs — Default)</option>
                            <option value="redis" {{ ($settings['queue_driver'] ?? 'database') === 'redis' ? 'selected' : '' }}>Redis (Laravel Queue)</option>
                        </select>
                    </div>
                    <div class="col-sm-2 form-group" style="margin-bottom: 0;">
                        <label>Max / Probe</label>
                        <input type="number" name="max_concurrent_per_probe" min="1" max="32" class="form-control input-sm" title="Max concurrent MTR jobs per poller/probe" value="{{ $settings['max_concurrent_per_probe'] ?? 4 }}">
                    </div>
                    <div class="col-sm-2 form-group" style="margin-bottom: 0;">
                        <label>Storm Cap / Site</label>
                        <input type="number" name="outage_storm_limit" min="1" max="20" class="form-control input-sm" title="Max representative alert probes per shared location / upstream router within 5 minutes" value="{{ $settings['outage_storm_limit'] ?? 3 }}">
                    </div>
                    <div class="col-sm-1 form-group" style="margin-bottom: 0;">
                        <label>Queue Cap</label>
                        <input type="number" name="max_queue_depth" min="10" max="5000" class="form-control input-sm" value="{{ $settings['max_queue_depth'] ?? 200 }}">
                    </div>
                    <div class="col-sm-1 form-group" style="margin-bottom: 0;">
                        <label>Retries</label>
                        <input type="number" name="job_max_retries" min="0" max="5" class="form-control input-sm" value="{{ $settings['job_max_retries'] ?? 2 }}">
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-mtr-tab="storage">
            <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
                <strong>Scheduled / Automatic Captures (LibreNMS Scheduler &amp; CLI)</strong>
                <div style="display: flex; align-items: center; gap: 8px;">
                    <span id="mtr-run-sched-status" style="font-size: 11px;"></span>
                    <button type="button" id="mtr-run-sched-now" class="btn btn-xs btn-primary" title="Immediately trigger the saved Scheduled Capture in the background">
                        <i class="fa fa-play"></i> Run Now
                    </button>
                </div>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top: 0;">Automatically capture periodic baselines or checks via LibreNMS's built-in scheduler (<code>lnms schedule:run</code> — no manual crontab needed). You can also run manually via <code>php artisan mtr:capture --group="WAN" --baseline</code>.</p>
                <div class="row">
                    <div class="col-sm-3 form-group">
                        <label>Automatic Schedule</label>
                        <div style="padding-top: 4px;">
                            <label class="checkbox-inline"><input type="checkbox" name="schedule_enabled" value="1" {{ ! empty($settings['schedule_enabled']) ? 'checked' : '' }}> Enable scheduled captures</label>
                        </div>
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Frequency</label>
                        <select name="schedule_frequency" class="form-control input-sm">
                            <option value="hourly" {{ ($settings['schedule_frequency'] ?? 'daily') === 'hourly' ? 'selected' : '' }}>Hourly</option>
                            <option value="every_six_hours" {{ ($settings['schedule_frequency'] ?? 'daily') === 'every_six_hours' ? 'selected' : '' }}>Every 6 Hours</option>
                            <option value="daily" {{ ($settings['schedule_frequency'] ?? 'daily') === 'daily' ? 'selected' : '' }}>Daily</option>
                            <option value="weekly" {{ ($settings['schedule_frequency'] ?? 'daily') === 'weekly' ? 'selected' : '' }}>Weekly (Mondays)</option>
                        </select>
                    </div>
                    <div class="col-sm-2 form-group">
                        <label>Time (UTC)</label>
                        <input type="text" name="schedule_time" class="form-control input-sm" style="font-family: monospace;" placeholder="06:00" value="{{ $settings['schedule_time'] ?? '06:00' }}">
                    </div>
                    <div class="col-sm-2 form-group">
                        <label>Max Devices / Run</label>
                        <input type="number" name="schedule_max_devices" min="1" max="200" class="form-control input-sm" value="{{ $settings['schedule_max_devices'] ?? 25 }}">
                    </div>
                    <div class="col-sm-2 form-group" style="padding-top: 24px;">
                        <label class="checkbox-inline"><input type="checkbox" name="schedule_as_baseline" value="1" {{ ! empty($settings['schedule_as_baseline']) ? 'checked' : '' }}> Pin as Baseline</label>
                    </div>
                </div>
                <div class="row">
                    <div class="col-sm-6 form-group" style="margin-bottom: 0;">
                        <label>Target LibreNMS Device Groups</label>
                        <div style="display: flex; gap: 6px;">
                            <select id="mtr-group-picker" class="form-control input-sm" style="flex: 1;">
                                <option value="">— Select a LibreNMS Device Group to add —</option>
                                @foreach ($groupsCatalog as $g)
                                    <option value="{{ $g['name'] }}">{{ $g['name'] }} (#{{ $g['id'] }})</option>
                                @endforeach
                            </select>
                            <button type="button" id="mtr-group-add-btn" class="btn btn-default btn-sm"><i class="fa fa-plus"></i> Add</button>
                        </div>
                        <input type="hidden" id="mtr-schedule-groups" name="schedule_groups" value="{{ $settings['schedule_groups'] ?? '' }}">
                        <div id="mtr-group-chips" class="mtr-chip-box"></div>
                    </div>

                    <div class="col-sm-6 form-group" style="margin-bottom: 0;">
                        <label>Specific Devices <small style="font-weight: normal; opacity: 0.75;">(optional)</small></label>
                        <div style="display: flex; gap: 6px; margin-bottom: 4px;">
                            <input type="text" id="mtr-device-filter" class="form-control input-sm" placeholder="Filter devices..." style="width: 135px;">
                            <select id="mtr-device-picker" class="form-control input-sm" style="flex: 1;">
                                <option value="">— Select a LibreNMS Device to add —</option>
                                @foreach ($devicesCatalog as $d)
                                    <option value="{{ $d['hostname'] }}">{{ $d['label'] }}</option>
                                @endforeach
                            </select>
                            <button type="button" id="mtr-device-add-btn" class="btn btn-default btn-sm"><i class="fa fa-plus"></i> Add</button>
                        </div>
                        <input type="hidden" id="mtr-schedule-devices" name="schedule_devices" value="{{ $settings['schedule_devices'] ?? '' }}">
                        <div id="mtr-device-chips" class="mtr-chip-box"></div>
                    </div>
                </div>
                <div class="row" style="margin-top: 10px;">
                    <div class="col-sm-4 form-group" style="margin-bottom: 0;">
                        <label>Run From Locations</label>
                        <select name="schedule_vantage_mode" id="mtr-sched-vmode" class="form-control input-sm">
                            <option value="auto" {{ ($settings['schedule_vantage_mode'] ?? 'auto') === 'auto' ? 'selected' : '' }}>Auto (Device Pinned → Poller Group → Local)</option>
                            <option value="all" {{ ($settings['schedule_vantage_mode'] ?? 'auto') === 'all' ? 'selected' : '' }}>All Enabled Locations (Parallel)</option>
                            <option value="selected" {{ ($settings['schedule_vantage_mode'] ?? 'auto') === 'selected' ? 'selected' : '' }}>Selected Locations Only</option>
                        </select>
                    </div>
                    <div class="col-sm-8 form-group" id="mtr-sched-vantages-wrap" style="margin-bottom: 0; {{ ($settings['schedule_vantage_mode'] ?? 'auto') === 'selected' ? '' : 'display:none;' }}">
                        <label>Selected Scheduled Locations</label>
                        <div style="display: flex; gap: 6px;">
                            <select id="mtr-sched-vantage-picker" class="form-control input-sm" style="flex: 1;">
                                <option value="">— Select a location to add —</option>
                                <option value="local">Local Poller</option>
                                @foreach ($vantagesList as $v)
                                    @if (! empty($v['id']))
                                        <option value="{{ $v['id'] }}">{{ $v['name'] }} ({{ $v['id'] }})</option>
                                    @endif
                                @endforeach
                            </select>
                            <button type="button" id="mtr-sched-vantage-add-btn" class="btn btn-default btn-sm"><i class="fa fa-plus"></i> Add</button>
                        </div>
                        <input type="hidden" id="mtr-schedule-vantages" name="schedule_vantages" value="{{ $settings['schedule_vantages'] ?? '' }}">
                        <div id="mtr-sched-vantage-chips" class="mtr-chip-box"></div>
                    </div>
                </div>
                <div style="margin-top: 12px; padding-top: 10px; border-top: 1px solid rgba(128,128,128,0.2);">
                    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px; margin-bottom: 8px;">
                        <label class="checkbox-inline" style="font-weight: 600; margin: 0;">
                            <input type="checkbox" name="adaptive_probing_enabled" value="1" {{ ! empty($settings['adaptive_probing_enabled']) ? 'checked' : '' }}>
                            Enable Adaptive Probing Frequency &amp; Incident-Capture Policy
                        </label>
                        <small style="opacity: 0.78;">Lightweight checks when healthy; automatically escalates frequency &amp; evidence depth on anomalies (capped to protect routers).</small>
                    </div>
                    <div class="row">
                        <div class="col-sm-2 form-group" style="margin-bottom: 6px;">
                            <label>Healthy (min)</label>
                            <input type="number" name="adaptive_healthy_interval" min="5" max="1440" class="form-control input-sm" value="{{ $settings['adaptive_healthy_interval'] ?? 60 }}">
                        </div>
                        <div class="col-sm-2 form-group" style="margin-bottom: 6px;">
                            <label>Critical WAN (min)</label>
                            <input type="number" name="adaptive_critical_interval" min="1" max="240" class="form-control input-sm" value="{{ $settings['adaptive_critical_interval'] ?? 15 }}">
                        </div>
                        <div class="col-sm-2 form-group" style="margin-bottom: 6px;">
                            <label>Warning (min)</label>
                            <input type="number" name="adaptive_warning_interval" min="1" max="60" class="form-control input-sm" value="{{ $settings['adaptive_warning_interval'] ?? 5 }}">
                        </div>
                        <div class="col-sm-2 form-group" style="margin-bottom: 6px;">
                            <label>Degraded (min)</label>
                            <input type="number" name="adaptive_degraded_interval" min="1" max="15" class="form-control input-sm" value="{{ $settings['adaptive_degraded_interval'] ?? 1 }}">
                        </div>
                        <div class="col-sm-2 form-group" style="margin-bottom: 6px;">
                            <label>Recovery (min)</label>
                            <input type="number" name="adaptive_recovery_interval" min="1" max="60" class="form-control input-sm" value="{{ $settings['adaptive_recovery_interval'] ?? 5 }}">
                        </div>
                        <div class="col-sm-2 form-group" style="margin-bottom: 6px;">
                            <label>Burst Cap (min)</label>
                            <input type="number" name="adaptive_degraded_burst_minutes" min="3" max="60" class="form-control input-sm" title="Max minutes at 1-min degraded burst before backing off to warning interval" value="{{ $settings['adaptive_degraded_burst_minutes'] ?? 15 }}">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-sm-12 form-group" style="margin-bottom: 0;">
                            <label>Critical WAN Device Groups <small style="font-weight:normal;opacity:0.75;">(comma-separated group names using the Critical WAN interval)</small></label>
                            <input type="text" name="adaptive_critical_groups" class="form-control input-sm" placeholder="e.g. WAN, Core-Routers" value="{{ $settings['adaptive_critical_groups'] ?? '' }}">
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-mtr-tab="profiles">
            <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
                <strong>External / SaaS / Cloud Targets <small style="font-weight: normal; opacity: 0.75;">(Non-LibreNMS destinations)</small></strong>
                <button type="button" id="mtr-add-ext-btn" class="btn btn-xs btn-default"><i class="fa fa-plus"></i> Add External Target</button>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top: 0;">Monitor any external IP or hostname (e.g., <code>outlook.office365.com</code>, <code>1.1.1.1</code>, SaaS/ISP endpoints) without adding it as a LibreNMS device. Enabled targets appear in the <strong>Fleet Matrix</strong>, <strong>SLA Report</strong>, and <strong>Scheduled Captures</strong>.</p>
                <div id="mtr-ext-container">
                    @foreach ($externalTargetsList as $i => $ext)
                        <div class="row mtr-ext-row" style="margin-bottom: 8px; padding-bottom: 8px; border-bottom: 1px solid rgba(128,128,128,0.15);">
                            <div class="col-sm-2"><input type="text" data-field="ext_name" name="ext_name[{{ $i }}]" class="form-control input-sm" placeholder="Label (e.g. M365)" value="{{ $ext['name'] ?? '' }}"></div>
                            <div class="col-sm-3"><input type="text" data-field="ext_target" name="ext_target[{{ $i }}]" class="form-control input-sm" style="font-family: monospace;" placeholder="Host or IP (e.g. 1.1.1.1)" value="{{ $ext['target'] ?? '' }}"></div>
                            <div class="col-sm-1">
                                <select data-field="ext_protocol" name="ext_protocol[{{ $i }}]" class="form-control input-sm">
                                    <option value="icmp" {{ ($ext['protocol'] ?? 'icmp') === 'icmp' ? 'selected' : '' }}>ICMP</option>
                                    <option value="tcp" {{ ($ext['protocol'] ?? 'icmp') === 'tcp' ? 'selected' : '' }}>TCP</option>
                                    <option value="udp" {{ ($ext['protocol'] ?? 'icmp') === 'udp' ? 'selected' : '' }}>UDP</option>
                                </select>
                            </div>
                            <div class="col-sm-1"><input type="number" min="1" max="65535" data-field="ext_port" name="ext_port[{{ $i }}]" class="form-control input-sm" placeholder="443" title="TCP Port" value="{{ $ext['port'] ?? 443 }}"></div>
                            <div class="col-sm-2"><input type="number" step="0.1" min="1" max="5000" data-field="ext_warn_rtt" name="ext_warn_rtt[{{ $i }}]" class="form-control input-sm" placeholder="Warn RTT ms" title="Optional custom Warning RTT threshold (ms)" value="{{ $ext['warn_rtt_ms'] ?? '' }}"></div>
                            <div class="col-sm-1"><input type="number" step="0.1" min="0.1" max="100" data-field="ext_deg_loss" name="ext_deg_loss[{{ $i }}]" class="form-control input-sm" placeholder="Loss%" title="Optional custom Degraded Loss % threshold" value="{{ $ext['degraded_loss_pct'] ?? '' }}"></div>
                            <div class="col-sm-2 text-right" style="padding-top: 3px; white-space: nowrap;">
                                <label class="checkbox-inline" style="margin-right: 6px;"><input type="checkbox" data-field="ext_enabled" name="ext_enabled[{{ $i }}]" value="1" {{ ! empty($ext['enabled']) ? 'checked' : '' }}> On</label>
                                <button type="button" class="btn btn-xs btn-danger mtr-remove-ext" title="Remove target"><i class="fa fa-trash"></i></button>
                            </div>
                        </div>
                    @endforeach
                </div>
                <p id="mtr-ext-empty" class="text-muted" style="margin: 4px 0 0 0; font-size: 12px; {{ count($externalTargetsList) > 0 ? 'display:none;' : '' }}">
                    No external targets configured yet. Click <strong>+ Add External Target</strong> to monitor cloud/SaaS/ISP destinations.
                </p>
            </div>
        </div>

        @php
            $groupThresholdsList = is_array($settings['group_thresholds'] ?? null) ? $settings['group_thresholds'] : [];
        @endphp
        <div class="panel panel-default" data-mtr-tab="profiles">
            <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
                <strong>Custom Alert Thresholds per Device Group</strong>
                <button type="button" id="mtr-add-gt-btn" class="btn btn-xs btn-default"><i class="fa fa-plus"></i> Add Group Threshold</button>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top: 0;">Override warning latency (ms) and degraded packet loss (%) per LibreNMS Device Group (e.g., <code>LAN: 15 ms / 1%</code> vs <code>Transatlantic WAN: 180 ms / 5%</code>). If a device belongs to multiple groups, the strictest threshold applies.</p>
                <div id="mtr-gt-container">
                    @foreach ($groupThresholdsList as $i => $gt)
                        <div class="row mtr-gt-row" style="margin-bottom: 8px; padding-bottom: 8px; border-bottom: 1px solid rgba(128,128,128,0.15);">
                            <div class="col-sm-5">
                                <select data-field="gt_group" name="gt_group[{{ $i }}]" class="form-control input-sm">
                                    <option value="">— Select Device Group —</option>
                                    @foreach (($availableGroups ?? []) as $g)
                                        <option value="{{ $g['name'] }}" {{ ($gt['group'] ?? '') === $g['name'] ? 'selected' : '' }}>{{ $g['name'] }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-sm-3"><input type="number" step="0.1" min="1" max="5000" data-field="gt_warn_rtt" name="gt_warn_rtt[{{ $i }}]" class="form-control input-sm" placeholder="Warn RTT (ms)" value="{{ $gt['warn_rtt_ms'] ?? '' }}"></div>
                            <div class="col-sm-3"><input type="number" step="0.1" min="0.1" max="100" data-field="gt_deg_loss" name="gt_deg_loss[{{ $i }}]" class="form-control input-sm" placeholder="Degraded Loss (%)" value="{{ $gt['degraded_loss_pct'] ?? '' }}"></div>
                            <div class="col-sm-1 text-right" style="padding-top: 3px;">
                                <button type="button" class="btn btn-xs btn-danger mtr-remove-gt" title="Remove rule"><i class="fa fa-trash"></i></button>
                            </div>
                        </div>
                    @endforeach
                </div>
                <p id="mtr-gt-empty" class="text-muted" style="margin: 4px 0 0 0; font-size: 12px; {{ count($groupThresholdsList) > 0 ? 'display:none;' : '' }}">
                    No custom group thresholds configured (using defaults). Click <strong>+ Add Group Threshold</strong> to override per Device Group.
                </p>
            </div>
        </div>

        @php
            $testProfilesList = is_array($settings['test_profiles'] ?? null) ? $settings['test_profiles'] : [];
        @endphp
        <div class="panel panel-default" data-mtr-tab="profiles">
            <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
                <strong><i class="fa fa-sliders"></i> Named Test Profiles <small style="font-weight: normal; opacity: 0.75;">(Reusable templates for WAN, M365, SAP, Voice, Video, VPN, OT)</small></strong>
                <div style="display: flex; gap: 6px; align-items: center;">
                    <span id="mtr-run-prof-status" style="font-size: 11px;"></span>
                    <button type="button" id="mtr-add-tp-btn" class="btn btn-xs btn-default"><i class="fa fa-plus"></i> Add Profile</button>
                </div>
            </div>
            <div class="panel-body">
                <p class="help-block" style="margin-top: 0;">Define reusable monitoring profiles and apply them to hundreds of devices via <code>Targets</code> (comma-separated LibreNMS Device Group names like <code>group:WAN</code>, hostnames, or external IPs), scheduled runs, CLI (<code>php artisan mtr:capture --profile="SAP"</code>), or the Device MTR tab toolbar.</p>
                <div id="mtr-tp-container">
                    @foreach ($testProfilesList as $i => $tp)
                        <div class="mtr-tp-row" style="margin-bottom: 10px; padding-bottom: 10px; border-bottom: 1px solid rgba(128,128,128,0.18);">
                            <input type="hidden" data-field="tp_id" name="tp_id[{{ $i }}]" value="{{ $tp['id'] ?? '' }}">
                            <div class="row">
                                <div class="col-sm-2"><input type="text" data-field="tp_name" name="tp_name[{{ $i }}]" class="form-control input-sm" placeholder="Profile Name" value="{{ $tp['name'] ?? '' }}"></div>
                                <div class="col-sm-2"><input type="text" data-field="tp_purpose" name="tp_purpose[{{ $i }}]" class="form-control input-sm" placeholder="Purpose" value="{{ $tp['purpose'] ?? '' }}"></div>
                                <div class="col-sm-1">
                                    <select data-field="tp_protocol" name="tp_protocol[{{ $i }}]" class="form-control input-sm">
                                        <option value="icmp" {{ ($tp['protocol'] ?? 'icmp') === 'icmp' ? 'selected' : '' }}>ICMP</option>
                                        <option value="tcp" {{ ($tp['protocol'] ?? 'icmp') === 'tcp' ? 'selected' : '' }}>TCP</option>
                                        <option value="udp" {{ ($tp['protocol'] ?? 'icmp') === 'udp' ? 'selected' : '' }}>UDP</option>
                                    </select>
                                </div>
                                <div class="col-sm-1"><input type="number" min="1" max="65535" data-field="tp_port" name="tp_port[{{ $i }}]" class="form-control input-sm" title="TCP/UDP Port" value="{{ $tp['port'] ?? 443 }}"></div>
                                <div class="col-sm-2">
                                    <select data-field="tp_tos" name="tp_tos[{{ $i }}]" class="form-control input-sm" title="DSCP / QoS Priority">
                                        <option value="0" {{ (int) ($tp['tos'] ?? 0) === 0 ? 'selected' : '' }}>BE (CS0 / 0)</option>
                                        <option value="184" {{ (int) ($tp['tos'] ?? 0) === 184 ? 'selected' : '' }}>EF Voice (184)</option>
                                        <option value="136" {{ (int) ($tp['tos'] ?? 0) === 136 ? 'selected' : '' }}>AF41 Video (136)</option>
                                        <option value="72" {{ (int) ($tp['tos'] ?? 0) === 72 ? 'selected' : '' }}>AF21 Critical (72)</option>
                                        <option value="128" {{ (int) ($tp['tos'] ?? 0) === 128 ? 'selected' : '' }}>CS4 OT/Ctrl (128)</option>
                                        <option value="32" {{ (int) ($tp['tos'] ?? 0) === 32 ? 'selected' : '' }}>CS1 Bulk (32)</option>
                                    </select>
                                </div>
                                <div class="col-sm-1"><input type="number" min="64" max="1500" data-field="tp_packet_size" name="tp_packet_size[{{ $i }}]" class="form-control input-sm" title="Packet size (bytes)" value="{{ $tp['packet_size'] ?? 64 }}"></div>
                                <div class="col-sm-1"><input type="number" min="3" max="50" data-field="tp_count" name="tp_count[{{ $i }}]" class="form-control input-sm" title="Packet cycles" value="{{ $tp['count'] ?? 10 }}"></div>
                                <div class="col-sm-2 text-right" style="padding-top: 3px; white-space: nowrap;">
                                    <label class="checkbox-inline" style="margin-right: 4px;"><input type="checkbox" data-field="tp_enabled" name="tp_enabled[{{ $i }}]" value="1" {{ ! empty($tp['enabled']) ? 'checked' : '' }}> On</label>
                                    <button type="button" class="btn btn-xs btn-primary mtr-run-tp" data-profile-id="{{ $tp['id'] ?? '' }}" title="Run this saved profile now"><i class="fa fa-play"></i></button>
                                    <button type="button" class="btn btn-xs btn-danger mtr-remove-tp" title="Remove profile"><i class="fa fa-trash"></i></button>
                                </div>
                            </div>
                            <div class="row" style="margin-top: 5px;">
                                <div class="col-sm-2">
                                    <select data-field="tp_schedule" name="tp_schedule[{{ $i }}]" class="form-control input-sm" title="Schedule">
                                        <option value="manual" {{ ($tp['schedule'] ?? 'manual') === 'manual' ? 'selected' : '' }}>Manual only</option>
                                        <option value="hourly" {{ ($tp['schedule'] ?? 'manual') === 'hourly' ? 'selected' : '' }}>Hourly</option>
                                        <option value="every_six_hours" {{ ($tp['schedule'] ?? 'manual') === 'every_six_hours' ? 'selected' : '' }}>Every 6 Hours</option>
                                        <option value="daily" {{ ($tp['schedule'] ?? 'manual') === 'daily' ? 'selected' : '' }}>Daily</option>
                                        <option value="weekly" {{ ($tp['schedule'] ?? 'manual') === 'weekly' ? 'selected' : '' }}>Weekly</option>
                                    </select>
                                </div>
                                <div class="col-sm-2">
                                    <select data-field="tp_vantage" name="tp_vantage[{{ $i }}]" class="form-control input-sm" title="Source Probe">
                                        <option value="auto" {{ ($tp['vantage'] ?? 'auto') === 'auto' ? 'selected' : '' }}>Probe: Auto</option>
                                        <option value="local" {{ ($tp['vantage'] ?? 'auto') === 'local' ? 'selected' : '' }}>Probe: Local</option>
                                        <option value="all" {{ ($tp['vantage'] ?? 'auto') === 'all' ? 'selected' : '' }}>Probe: All</option>
                                        @foreach ($vantagesList as $v)
                                            @if (! empty($v['id']))
                                                <option value="{{ $v['id'] }}" {{ ($tp['vantage'] ?? 'auto') === $v['id'] ? 'selected' : '' }}>{{ $v['name'] }}</option>
                                            @endif
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-sm-3"><input type="text" data-field="tp_targets" name="tp_targets[{{ $i }}]" class="form-control input-sm" style="font-family:monospace;" placeholder="group:WAN, host, or IP" title="Comma-separated targets (prefix Device Groups with group:)" value="{{ $tp['targets'] ?? '' }}"></div>
                                <div class="col-sm-1"><input type="number" step="0.1" min="1" max="5000" data-field="tp_warn_rtt" name="tp_warn_rtt[{{ $i }}]" class="form-control input-sm" placeholder="ms" title="Warning RTT (ms)" value="{{ $tp['warn_rtt_ms'] ?? '' }}"></div>
                                <div class="col-sm-1"><input type="number" step="0.1" min="0.1" max="100" data-field="tp_deg_loss" name="tp_deg_loss[{{ $i }}]" class="form-control input-sm" placeholder="%" title="Degraded Loss (%)" value="{{ $tp['degraded_loss_pct'] ?? '' }}"></div>
                                <div class="col-sm-1"><input type="number" min="1" max="365" data-field="tp_retention" name="tp_retention[{{ $i }}]" class="form-control input-sm" title="Retention (days)" value="{{ $tp['retention_days'] ?? 30 }}"></div>
                                <div class="col-sm-2" style="padding-top: 3px; font-size: 11px; white-space: nowrap;">
                                    <label class="checkbox-inline" style="margin-right: 4px;" title="Exclude LibreNMS maintenance windows"><input type="checkbox" data-field="tp_exclude_maintenance" name="tp_exclude_maintenance[{{ $i }}]" value="1" {{ ! empty($tp['exclude_maintenance']) ? 'checked' : '' }}> Maint</label>
                                    <label class="checkbox-inline" style="margin-right: 4px;" title="Run repeat confirmation on anomalies"><input type="checkbox" data-field="tp_confirm_repeat" name="tp_confirm_repeat[{{ $i }}]" value="1" {{ ! empty($tp['confirm_repeat']) ? 'checked' : '' }}> Confirm</label>
                                    <input type="hidden" data-field="tp_max_retries" name="tp_max_retries[{{ $i }}]" value="{{ $tp['max_retries'] ?? 1 }}">
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-mtr-tab="integrations">
            <div class="panel-heading"><strong>Alert Transport / n8n Webhook (Auto-Capture on Alert)</strong></div>
            <div class="panel-body">
                <div class="form-group">
                    <label>Webhook Endpoint (POST)</label>
                    <input type="text" class="form-control input-sm" style="font-family: monospace;" value="{{ $webhookUrl }}" readonly>
                    <p class="help-block" style="margin-bottom: 0;">Send <code>X-Mtr-Webhook-Secret: &lt;secret&gt;</code> (or Bearer token) with JSON <code>{"device_id": 104, "rule": "High Latency", "vantage": "local"}</code>.</p>
                </div>
                <div class="row">
                    <div class="col-sm-8 form-group" style="margin-bottom: 0;">
                        <label>Webhook Secret @if (! empty($settings['has_db_webhook_secret'])) <span class="label label-success">Stored Encrypted</span> @endif</label>
                        <div class="input-group input-group-sm">
                            <input type="text" id="mtr-webhook-secret" name="webhook_secret" class="form-control" style="font-family: monospace;" placeholder="Leave blank to keep existing secret">
                            <span class="input-group-btn">
                                <button type="button" id="mtr-gen-secret-btn" class="btn btn-default"><i class="fa fa-key"></i> Generate</button>
                            </span>
                        </div>
                    </div>
                    <div class="col-sm-4 form-group" style="padding-top: 24px; margin-bottom: 0;">
                        <label class="checkbox-inline"><input type="checkbox" name="clear_webhook_secret" value="1"> Clear stored secret</label>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-mtr-tab="integrations">
            <div class="panel-heading"><strong>Versioned REST API v1 &amp; On-Premises MCP Server</strong></div>
            <div class="panel-body">
                <div class="form-group">
                    <label>REST API v1 Base URL</label>
                    <input type="text" class="form-control input-sm" style="font-family: monospace;" value="{{ url('/api/v1/mtr') }}" readonly>
                    <p class="help-block" style="margin-bottom: 0;">
                        Authenticate with <code>Authorization: Bearer &lt;token&gt;</code>, <code>X-Mtr-Api-Token: &lt;token&gt;</code>, or a native LibreNMS <code>X-Auth-Token</code>.
                        Powers the standalone Python MCP server (<code>mcp/librenms-mtr-mcp.py</code>) with 10 deterministic tools (<code>mtr_run</code>, <code>mtr_get_snapshot</code>, <code>mtr_compare_paths</code>, <code>mtr_get_path_health</code>, <code>mtr_get_hop_history</code>, <code>mtr_get_affected_devices</code>, <code>mtr_get_provider_health</code>, <code>mtr_get_incidents</code>, <code>mtr_get_baseline</code>, <code>mtr_list_probes</code>).
                    </p>
                </div>
                <div class="row">
                    <div class="col-sm-8 form-group" style="margin-bottom: 0;">
                        <label>MTR API Token @if (! empty($settings['has_db_api_token'])) <span class="label label-success">Stored Encrypted</span> @endif</label>
                        <div class="input-group input-group-sm">
                            <input type="text" id="mtr-api-token" name="api_token" class="form-control" style="font-family: monospace;" placeholder="Leave blank to keep existing API token (or set MTR_PLUGIN_API_TOKEN)">
                            <span class="input-group-btn">
                                <button type="button" id="mtr-gen-api-token-btn" class="btn btn-default" onclick="(function(){var b=new Uint8Array(24);(window.crypto||window.msCrypto).getRandomValues(b);var h=Array.prototype.map.call(b,function(x){return ('0'+x.toString(16)).slice(-2);}).join('');var el=document.getElementById('mtr-api-token');if(el){el.value=h;}})();"><i class="fa fa-key"></i> Generate</button>
                            </span>
                        </div>
                    </div>
                    <div class="col-sm-4 form-group" style="padding-top: 24px; margin-bottom: 0;">
                        <label class="checkbox-inline"><input type="checkbox" name="clear_api_token" value="1"> Clear stored token</label>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default" data-mtr-tab="general">
            <div class="panel-heading"><strong>Offline Enterprise Mode &amp; Internal IP Prefix Classification (Air-Gapped / Nautobot)</strong></div>
            <div class="panel-body">
                @php
                    $prefixText = \LibreNMS\Plugins\Mtr\Services\PrefixClassifier::formatRulesToText((array) ($settings['prefix_classifications'] ?? []));
                @endphp
                <div class="form-group">
                    <label class="checkbox-inline">
                        <input type="checkbox" name="offline_mode" value="1" @if (! empty($settings['offline_mode'])) checked @endif>
                        <strong>Enable Offline Enterprise Mode (Zero Internet Dependency)</strong>
                    </label>
                    <p class="help-block" style="margin-bottom: 0;">Hard-disables all external DNS intelligence / Team Cymru ASN lookups and public API calls. Uses only LibreNMS inventory, internal DNS, bundled local UI assets, and your custom/Nautobot prefix classifications.</p>
                </div>
                <div class="form-group">
                    <label>Custom IP Prefix Classifications (<code>CIDR | Classification | Optional Location</code>, one per line)</label>
                    <textarea id="mtr-prefix-rules-text" name="prefix_classifications_text" rows="5" class="form-control input-sm" style="font-family: monospace;" placeholder="10.10.0.0/16 | Datacenter&#10;10.20.0.0/16 | Corporate LAN&#10;10.30.0.0/16 | OT infrastructure&#10;10.40.0.0/16 | WAN transit&#10;10.50.0.0/16 | Management network">{{ $prefixText }}</textarea>
                </div>
                <div class="row">
                    <div class="col-sm-4 form-group" style="margin-bottom: 6px;">
                        <label>Internal Nautobot URL (Optional)</label>
                        <input type="text" id="mtr-nautobot-url" name="nautobot_url" class="form-control input-sm" value="{{ (string) ($settings['nautobot_url'] ?? '') }}" placeholder="https://nautobot.corp.local">
                    </div>
                    <div class="col-sm-4 form-group" style="margin-bottom: 6px;">
                        <label>Nautobot API Token @if (! empty($settings['has_db_nautobot_token'])) <span class="label label-success">Stored Encrypted</span> @endif</label>
                        <input type="password" id="mtr-nautobot-token" name="nautobot_token" class="form-control input-sm" placeholder="Leave blank to keep stored token">
                    </div>
                    <div class="col-sm-4 form-group" style="padding-top: 22px; margin-bottom: 6px;">
                        <label class="checkbox-inline" style="margin-right: 8px;"><input type="checkbox" id="mtr-nautobot-ssl" name="nautobot_verify_ssl" value="1" @if (! array_key_exists('nautobot_verify_ssl', $settings) || ! empty($settings['nautobot_verify_ssl'])) checked @endif> Verify TLS</label>
                        <button type="button" id="mtr-sync-nautobot-btn" class="btn btn-info btn-xs" onclick="(async function(){var btn=document.getElementById('mtr-sync-nautobot-btn');var st=document.getElementById('mtr-nautobot-status');btn.disabled=true;st.textContent='Syncing from Nautobot...';try{var r=await fetch('{{ route('mtr_plugin.settings.sync_nautobot_prefixes') }}',{method:'POST',headers:{'Content-Type':'application/json','Accept':'application/json','X-CSRF-TOKEN':'{{ csrf_token() }}'},body:JSON.stringify({nautobot_url:document.getElementById('mtr-nautobot-url').value,nautobot_token:document.getElementById('mtr-nautobot-token').value,nautobot_verify_ssl:document.getElementById('mtr-nautobot-ssl').checked})});var d=await r.json();if(d.ok){document.getElementById('mtr-prefix-rules-text').value=d.text||'';st.textContent=d.message;}else{st.textContent='Error: '+(d.error||'Sync failed');}}catch(e){st.textContent='Sync request failed';}finally{btn.disabled=false;}})();"><i class="fa fa-refresh"></i> Sync from Nautobot</button>
                    </div>
                </div>
                <div id="mtr-nautobot-status" class="help-block" style="margin: 0;"></div>
            </div>
        </div>

        <div class="panel panel-default" data-mtr-tab="probes">
            <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
                <strong>Remote Poller Vantages (<code>probe/mtr-probe.py</code>)</strong>
                <div style="display: flex; gap: 6px;">
                    <button type="button" id="mtr-toggle-ssh-install" class="btn btn-xs btn-primary"><i class="fa fa-rocket"></i> Remote SSH Install</button>
                    <button type="button" id="mtr-toggle-probe-help" class="btn btn-xs btn-default"><i class="fa fa-book"></i> Install Guide</button>
                    <button type="button" id="mtr-add-vantage-btn" class="btn btn-xs btn-default"><i class="fa fa-plus"></i> Add Remote Poller</button>
                </div>
            </div>
            <div class="panel-body">
                <div id="mtr-ssh-install-box" style="display: none; margin-bottom: 14px; padding: 12px 14px; border: 1px solid rgba(51,122,183,0.4); border-radius: 6px; background: rgba(51,122,183,0.05); font-size: 12px;">
                    <div style="margin-bottom: 8px;">
                        <strong><i class="fa fa-rocket"></i> One-Click Remote Poller Install via SSH</strong>
                        <div style="opacity: 0.8; font-size: 11px;">Deploys <code>mtr-probe.py</code> + systemd service, generates a shared HMAC secret, starts port <code>8765</code>, and auto-registers the poller. Assumes <code>mtr-tiny</code>/<code>mtr</code> and <code>python3</code> are installed. SSH password is never stored.</div>
                    </div>
                    <div class="row">
                        <div class="col-sm-3 form-group" style="margin-bottom: 8px;">
                            <label>Remote Host / IP</label>
                            <input type="text" id="ssh-host" class="form-control input-sm" placeholder="10.42.0.5 or poller-lon.corp">
                        </div>
                        <div class="col-sm-2 form-group" style="margin-bottom: 8px;">
                            <label>SSH Port</label>
                            <input type="number" id="ssh-port" class="form-control input-sm" value="22" min="1" max="65535">
                        </div>
                        <div class="col-sm-2 form-group" style="margin-bottom: 8px;">
                            <label>SSH User</label>
                            <input type="text" id="ssh-user" class="form-control input-sm" placeholder="librenms or root">
                        </div>
                        <div class="col-sm-3 form-group" style="margin-bottom: 8px;">
                            <label>SSH / sudo Password</label>
                            <input type="password" id="ssh-pass" class="form-control input-sm" autocomplete="new-password" placeholder="Never stored">
                        </div>
                        <div class="col-sm-2 form-group" style="margin-bottom: 8px;">
                            <label>Probe Port</label>
                            <input type="number" id="ssh-probe-port" class="form-control input-sm" value="8765" min="1024" max="65535">
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-sm-3 form-group" style="margin-bottom: 8px;">
                            <label>Display Name</label>
                            <input type="text" id="ssh-display-name" class="form-control input-sm" placeholder="Frankfurt Poller">
                        </div>
                        <div class="col-sm-2 form-group" style="margin-bottom: 8px;">
                            <label>Vantage ID</label>
                            <input type="text" id="ssh-vantage-id" class="form-control input-sm" placeholder="fra-01">
                        </div>
                        <div class="col-sm-2 form-group" style="margin-bottom: 8px;">
                            <label>Poller Group (opt)</label>
                            <input type="number" id="ssh-poller-group" class="form-control input-sm" min="0" placeholder="e.g. 2">
                        </div>
                    <div class="row">
                        <div class="col-sm-6 form-group" style="margin-bottom: 8px;">
                            <label>Expected SSH Host Key Fingerprint <small style="font-weight:normal;opacity:0.75;">(recommended: <code>ssh-keyscan host | ssh-keygen -lf -</code>)</small></label>
                            <input type="text" id="ssh-host-fp" class="form-control input-sm" style="font-family:monospace;" placeholder="SHA256:... (optional — pins key in persistent known_hosts)">
                        </div>
                        <div class="col-sm-6 form-group" style="padding-top: 22px; margin-bottom: 8px; display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                            <label class="checkbox-inline" style="margin: 0;"><input type="checkbox" id="ssh-auto-reg" checked> Auto-register mtr-poller</label>
                            <button type="button" id="mtr-ssh-install-btn" class="btn btn-primary btn-sm"><i class="fa fa-rocket"></i> Install &amp; Start Probe</button>
                        </div>
                    </div>
                    <div id="mtr-ssh-install-status" style="display: none; margin-top: 6px;"></div>
                </div>
                <div id="mtr-probe-help-box" style="display: none; margin-bottom: 12px; padding: 10px 12px; border: 1px solid rgba(128,128,128,0.28); border-radius: 5px; background: rgba(128,128,128,0.05); font-size: 12px;">
                    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
                        <strong><i class="fa fa-terminal"></i> Deploy <code>mtr-probe.py</code> on a Remote LibreNMS Poller (Offline / Air-Gapped)</strong>
                        <button type="button" id="mtr-copy-probe-cmd" class="btn btn-xs btn-default"><i class="fa fa-clipboard"></i> Copy Commands</button>
                    </div>
                    <pre id="mtr-probe-install-cmd" style="margin: 0 0 8px 0; font-size: 11px; white-space: pre-wrap; max-height: 320px; overflow-y: auto;">{{ $probeInstallScript ?? '' }}</pre>
                    <small style="opacity: 0.85;">
                        <strong>Next:</strong> Allow TCP port <code>8765</code> only from this LibreNMS server, click <strong>+ Add Remote Poller</strong> above, paste the URL (<code>http://&lt;poller-ip&gt;:8765</code>) and secret, set an optional <strong>Grp</strong> (LibreNMS Poller Group ID) for auto-selection, click <i class="fa fa-plug"></i> to test, then <strong>Save Settings</strong>.
                    </small>
                    <div style="margin-top: 10px; padding-top: 8px; border-top: 1px solid rgba(128,128,128,0.22);">
                        <strong><i class="fa fa-lightbulb-o"></i> MTR Cadence Best Practices (avoid router CoPP rate-limiting)</strong>
                        <ul style="margin: 4px 0 0 0; padding-left: 18px; opacity: 0.9;">
                            <li><strong>Never run continuously across all switches:</strong> TTL-expired probes hit intermediate router control-plane CPUs and cause false ICMP rate-limit loss.</li>
                            <li><strong>Alert-Triggered (20 pkts):</strong> Wire LibreNMS Alert Transport / n8n to <code>POST /plugin/mtr/webhook/alert</code> for High Latency / Down / BGP alerts — zero idle load, captures the broken path live.</li>
                            <li><strong>Critical WAN / Colocations (Every 1–6 hours, 10 pkts):</strong> Target 1 representative WAN/edge router per site or colocation to build clean historical trends &amp; Fleet Leaderboards.</li>
                            <li><strong>Daily Baselines (Once a day at 06:00 UTC, 10–20 pkts, pinned):</strong> Gives a clean "known-good" reference to diff against afternoon outages.</li>
                            <li><strong>Protocol tip:</strong> Use <code>ICMP</code> by default; switch to <code>TCP 443/22</code> when firewalls drop ICMP or to test application ECMP paths.</li>
                        </ul>
                    </div>
                </div>
                <p class="help-block" style="margin-top: 0;">Run <code>probe/mtr-probe.py</code> on each remote LibreNMS poller (port <code>8765</code>) and register it below. Set an optional <strong>Poller Grp</strong> ID to auto-select that poller for devices in that LibreNMS Poller Group.</p>
                @if (! empty($duplicateSecretIds))
                    <div class="alert alert-warning" style="padding: 7px 10px; font-size: 12px; margin-bottom: 10px;">
                        <i class="fa fa-exclamation-triangle"></i> <strong>Security Warning:</strong> Duplicate HMAC secrets detected across probes: <code>{{ implode(', ', $duplicateSecretIds) }}</code>. Assign a unique secret to each remote probe.
                    </div>
                @endif
                <div id="mtr-vantages-container">
                    @foreach ($vantagesList as $i => $v)
                        @php
                            $vId = (string) ($v['id'] ?? '');
                            $vExp = (string) ($v['secret_expires_at'] ?? '');
                            $vExpDays = \LibreNMS\Plugins\Mtr\Services\ProbeSecurityPolicy::daysUntilExpiry($vExp);
                        @endphp
                        <div class="mtr-vantage-row" style="margin-bottom: 10px; padding-bottom: 10px; border-bottom: 1px solid rgba(128,128,128,0.18);">
                            <div class="row">
                                <div class="col-sm-2"><input type="text" data-field="vantage_id" name="vantage_id[{{ $i }}]" class="form-control input-sm" placeholder="id (e.g. lon-01)" value="{{ $vId }}"></div>
                                <div class="col-sm-2"><input type="text" data-field="vantage_name" name="vantage_name[{{ $i }}]" class="form-control input-sm" placeholder="Display Name" value="{{ $v['name'] ?? '' }}"></div>
                                <div class="col-sm-3"><input type="text" data-field="vantage_url" name="vantage_url[{{ $i }}]" class="form-control input-sm" placeholder="https://10.42.0.5:8765" value="{{ $v['url'] ?? '' }}"></div>
                                <div class="col-sm-2"><input type="password" data-field="vantage_secret" name="vantage_secret[{{ $i }}]" class="form-control input-sm" placeholder="{{ ! empty($v['secret']) ? '•••• (leave blank to keep)' : 'Unique HMAC secret' }}"></div>
                                <div class="col-sm-1"><input type="number" min="0" data-field="vantage_poller_group" name="vantage_poller_group[{{ $i }}]" class="form-control input-sm" placeholder="Grp" title="Optional LibreNMS Poller Group ID for auto-selection" value="{{ $v['poller_group'] ?? '' }}"></div>
                                <div class="col-sm-2 text-right" style="padding-top: 3px; white-space: nowrap;">
                                    <label class="checkbox-inline" style="margin-right: 4px;"><input type="checkbox" data-field="vantage_enabled" name="vantage_enabled[{{ $i }}]" value="1" {{ ! empty($v['enabled']) ? 'checked' : '' }}> On</label>
                                    <label class="checkbox-inline" style="margin-right: 6px;"><input type="checkbox" data-field="vantage_verify_ssl" name="vantage_verify_ssl[{{ $i }}]" value="1" {{ ! empty($v['verify_ssl']) ? 'checked' : '' }}> TLS</label>
                                    <button type="button" class="btn btn-xs btn-default mtr-test-vantage" title="Test remote poller health & HMAC"><i class="fa fa-plug"></i></button>
                                    <button type="button" class="btn btn-xs btn-danger mtr-remove-vantage" title="Remove remote poller"><i class="fa fa-trash"></i></button>
                                </div>
                            </div>
                            <div class="row" style="margin-top: 5px;">
                                <div class="col-sm-2">
                                    <select data-field="vantage_segment" name="vantage_segment[{{ $i }}]" class="form-control input-sm" title="Network Segment">
                                        @foreach ($segmentsCatalog as $segKey => $segName)
                                            <option value="{{ $segKey }}" {{ ($v['segment'] ?? 'general') === $segKey ? 'selected' : '' }}>{{ $segName }}</option>
                                        @endforeach
                                    </select>
                                </div>
                                <div class="col-sm-2"><input type="text" data-field="vantage_allowed_roles" name="vantage_allowed_roles[{{ $i }}]" class="form-control input-sm" placeholder="Roles/users (opt)" title="Authorized LibreNMS roles or usernames (blank = all users; admins always allowed)" value="{{ $v['allowed_roles'] ?? '' }}"></div>
                                <div class="col-sm-3"><input type="text" data-field="vantage_allow_cidrs" name="vantage_allow_cidrs[{{ $i }}]" class="form-control input-sm" style="font-family:monospace;" placeholder="Allow CIDRs (opt)" title="Comma-separated permitted destination CIDRs for this probe" value="{{ $v['allow_cidrs'] ?? '' }}"></div>
                                <div class="col-sm-3"><input type="text" data-field="vantage_deny_cidrs" name="vantage_deny_cidrs[{{ $i }}]" class="form-control input-sm" style="font-family:monospace;" placeholder="Deny CIDRs (opt)" title="Comma-separated blocked destination CIDRs for this probe" value="{{ $v['deny_cidrs'] ?? '' }}"></div>
                                <div class="col-sm-2">
                                    <input type="date" data-field="vantage_secret_expires_at" name="vantage_secret_expires_at[{{ $i }}]" class="form-control input-sm" title="Optional HMAC secret expiration date" value="{{ $vExp }}">
                                </div>
                            </div>
                            <details style="margin-top: 4px; font-size: 11px;">
                                <summary style="cursor: pointer; opacity: 0.78;">
                                    mTLS / CA Certificates &amp; Credential Status
                                    @if (isset($dupSecretMap[$vId]))
                                        <span class="label label-danger" style="margin-left: 4px;">Duplicate Secret</span>
                                    @endif
                                    @if ($vExpDays !== null && $vExpDays < 0)
                                        <span class="label label-danger" style="margin-left: 4px;">Secret Expired</span>
                                    @elseif ($vExpDays !== null && $vExpDays <= 14)
                                        <span class="label label-warning" style="margin-left: 4px;">Expires in {{ $vExpDays }}d</span>
                                    @endif
                                    @if (! empty($v['client_cert_path']))
                                        <span class="label label-success" style="margin-left: 4px;">mTLS</span>
                                    @endif
                                </summary>
                                <div class="row" style="margin-top: 5px;">
                                    <div class="col-sm-4"><input type="text" data-field="vantage_ca_cert_path" name="vantage_ca_cert_path[{{ $i }}]" class="form-control input-sm" style="font-family:monospace;" placeholder="CA bundle PEM path (opt)" value="{{ $v['ca_cert_path'] ?? '' }}"></div>
                                    <div class="col-sm-4"><input type="text" data-field="vantage_client_cert_path" name="vantage_client_cert_path[{{ $i }}]" class="form-control input-sm" style="font-family:monospace;" placeholder="mTLS client cert PEM path (opt)" value="{{ $v['client_cert_path'] ?? '' }}"></div>
                                    <div class="col-sm-4"><input type="text" data-field="vantage_client_key_path" name="vantage_client_key_path[{{ $i }}]" class="form-control input-sm" style="font-family:monospace;" placeholder="mTLS client key PEM path (opt)" value="{{ $v['client_key_path'] ?? '' }}"></div>
                                </div>
                            </details>
                            <div class="mtr-vantage-status" style="font-size: 11px; margin-top: 4px; display: none;"></div>
                        </div>
                    @endforeach
                </div>
                <p id="mtr-vantages-empty" class="text-muted" style="margin: 4px 0 0 0; font-size: 12px; {{ count($vantagesList) > 0 ? 'display:none;' : '' }}">
                    No remote pollers configured. Only the local LibreNMS poller will be used. Click <strong>+ Add Remote Poller</strong> to add one.
                </p>
            </div>
        </div>

        <div style="display: flex; justify-content: flex-end; margin-top: 8px;">
            <button type="submit" class="btn btn-primary" style="background:#2563eb;border-color:#2563eb;font-weight:600;padding:8px 18px;"><i class="fa fa-save"></i> Save Settings</button>
        </div>
    </form>
        </div>
    </div>

<script>
(function () {
    const root = document.getElementById('mtr-settings-root');
    if (!root) return;
    const navBtns = Array.from(root.querySelectorAll('[data-mtr-nav]'));
    const panels = Array.from(root.querySelectorAll('[data-mtr-tab]'));
    function activate(tab) {
        const key = tab || 'general';
        navBtns.forEach((b) => b.classList.toggle('is-active', b.dataset.mtrNav === key));
        panels.forEach((p) => {
            const show = key === 'all' || p.dataset.mtrTab === key;
            p.classList.toggle('mtr-tab-hidden', !show);
        });
        try { sessionStorage.setItem('mtr_settings_tab', key); } catch (e) {}
        if (history.replaceState) { history.replaceState(null, '', '#' + key); }
    }
    navBtns.forEach((b) => b.addEventListener('click', () => activate(b.dataset.mtrNav)));
    const hashTab = (window.location.hash || '').replace('#', '');
    let savedTab = '';
    try { savedTab = sessionStorage.getItem('mtr_settings_tab') || ''; } catch (e) {}
    const validTabs = new Set(navBtns.map((b) => b.dataset.mtrNav));
    activate(validTabs.has(hashTab) ? hashTab : (validTabs.has(savedTab) ? savedTab : 'general'));
})();
</script>
</div>

<script>
(function () {
    const root = document.getElementById('mtr-settings-root');
    if (!root) return;

    const testBtn = document.getElementById('mtr-test-bin-btn');
    const binInput = document.getElementById('mtr-binary-input');
    const binStatus = document.getElementById('mtr-bin-status');
    if (testBtn) {
        testBtn.addEventListener('click', async () => {
            testBtn.disabled = true;
            binStatus.textContent = 'Testing...';
            try {
                const res = await fetch(root.dataset.testUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf },
                    body: JSON.stringify({ mtr_binary: binInput.value })
                });
                const data = await res.json();
                if (data.ok && data.local) {
                    binStatus.innerHTML = '<span class="text-success"><i class="fa fa-check"></i> ' + String(data.local.version || 'OK') + '</span>';
                } else {
                    binStatus.innerHTML = '<span class="text-danger"><i class="fa fa-times"></i> ' + String((data.local && data.local.error) || 'Failed') + '</span>';
                }
            } catch (e) {
                binStatus.innerHTML = '<span class="text-danger">Test request failed</span>';
            } finally {
                testBtn.disabled = false;
            }
        });
    }

    const genBtn = document.getElementById('mtr-gen-secret-btn');
    const secretInput = document.getElementById('mtr-webhook-secret');
    if (genBtn && secretInput) {
        genBtn.addEventListener('click', () => {
            const arr = new Uint8Array(24);
            window.crypto.getRandomValues(arr);
            secretInput.value = Array.from(arr, b => b.toString(16).padStart(2, '0')).join('');
        });
    }

    const addBtn = document.getElementById('mtr-add-vantage-btn');
    const container = document.getElementById('mtr-vantages-container');
    const emptyMsg = document.getElementById('mtr-vantages-empty');

    function reindexVantages() {
        if (!container) return;
        const rows = container.querySelectorAll('.mtr-vantage-row');
        rows.forEach((row, idx) => {
            row.querySelectorAll('[data-field]').forEach(el => {
                el.name = el.dataset.field + '[' + idx + ']';
            });
        });
        if (emptyMsg) {
            emptyMsg.style.display = rows.length === 0 ? '' : 'none';
        }
    }

    if (container) {
        container.addEventListener('click', async (e) => {
            const delBtn = e.target.closest('.mtr-remove-vantage');
            if (delBtn) {
                const row = delBtn.closest('.mtr-vantage-row');
                if (row) {
                    row.remove();
                    reindexVantages();
                }
                return;
            }
            const tBtn = e.target.closest('.mtr-test-vantage');
            if (tBtn) {
                const row = tBtn.closest('.mtr-vantage-row');
                const statusEl = row.querySelector('.mtr-vantage-status');
                const idVal = (row.querySelector('[data-field="vantage_id"]')?.value || '').trim();
                const urlVal = (row.querySelector('[data-field="vantage_url"]')?.value || '').trim();
                const secVal = (row.querySelector('[data-field="vantage_secret"]')?.value || '').trim();
                const sslVal = !!row.querySelector('[data-field="vantage_verify_ssl"]')?.checked;
                const caVal = (row.querySelector('[data-field="vantage_ca_cert_path"]')?.value || '').trim();
                const ccVal = (row.querySelector('[data-field="vantage_client_cert_path"]')?.value || '').trim();
                const ckVal = (row.querySelector('[data-field="vantage_client_key_path"]')?.value || '').trim();
                tBtn.disabled = true;
                statusEl.style.display = 'block';
                statusEl.innerHTML = '<span style="opacity:0.75;"><i class="fa fa-spinner fa-spin"></i> Testing remote poller...</span>';
                try {
                    const res = await fetch(root.dataset.testVantageUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf },
                        body: JSON.stringify({ id: idVal, url: urlVal, secret: secVal, verify_ssl: sslVal, ca_cert_path: caVal, client_cert_path: ccVal, client_key_path: ckVal })
                    });
                    const data = await res.json();
                    statusEl.innerHTML = data.ok
                        ? '<span class="text-success"><i class="fa fa-check"></i> ' + String(data.message || 'OK') + '</span>'
                        : '<span class="text-danger"><i class="fa fa-times"></i> ' + String(data.message || 'Failed') + '</span>';
                } catch (err) {
                    statusEl.innerHTML = '<span class="text-danger"><i class="fa fa-times"></i> Test request failed.</span>';
                } finally {
                    tBtn.disabled = false;
                }
            }
        });
    }

    if (addBtn && container) {
        addBtn.addEventListener('click', () => {
            const idx = container.querySelectorAll('.mtr-vantage-row').length;
            const row = document.createElement('div');
            row.className = 'mtr-vantage-row';
            row.style.cssText = 'margin-bottom:8px;padding-bottom:8px;border-bottom:1px solid rgba(128,128,128,0.15);';
            row.innerHTML =
                '<div class="row">' +
                '<div class="col-sm-2"><input type="text" data-field="vantage_id" name="vantage_id[' + idx + ']" class="form-control input-sm" placeholder="id (e.g. lon-01)"></div>' +
                '<div class="col-sm-2"><input type="text" data-field="vantage_name" name="vantage_name[' + idx + ']" class="form-control input-sm" placeholder="Display Name"></div>' +
                '<div class="col-sm-3"><input type="text" data-field="vantage_url" name="vantage_url[' + idx + ']" class="form-control input-sm" placeholder="https://10.42.0.5:8765"></div>' +
                '<div class="col-sm-2"><input type="password" data-field="vantage_secret" name="vantage_secret[' + idx + ']" class="form-control input-sm" placeholder="Unique HMAC secret"></div>' +
                '<div class="col-sm-1"><input type="number" min="0" data-field="vantage_poller_group" name="vantage_poller_group[' + idx + ']" class="form-control input-sm" placeholder="Grp" title="Optional LibreNMS Poller Group ID"></div>' +
                '<div class="col-sm-2 text-right" style="padding-top:3px;white-space:nowrap;">' +
                '<label class="checkbox-inline" style="margin-right:4px;"><input type="checkbox" data-field="vantage_enabled" name="vantage_enabled[' + idx + ']" value="1" checked> On</label>' +
                '<label class="checkbox-inline" style="margin-right:6px;"><input type="checkbox" data-field="vantage_verify_ssl" name="vantage_verify_ssl[' + idx + ']" value="1" checked> TLS</label>' +
                '<button type="button" class="btn btn-xs btn-default mtr-test-vantage" title="Test remote poller health & HMAC"><i class="fa fa-plug"></i></button> ' +
                '<button type="button" class="btn btn-xs btn-danger mtr-remove-vantage" title="Remove remote poller"><i class="fa fa-trash"></i></button></div></div>' +
                '<div class="row" style="margin-top:5px;">' +
                '<div class="col-sm-2"><select data-field="vantage_segment" name="vantage_segment[' + idx + ']" class="form-control input-sm">' +
                '<option value="general">General</option><option value="corporate_it">Corporate IT</option><option value="wan_backbone">WAN Backbone</option>' +
                '<option value="datacenter">Datacenter</option><option value="internal_ot">Internal OT</option><option value="internet_facing">Internet-Facing</option></select></div>' +
                '<div class="col-sm-2"><input type="text" data-field="vantage_allowed_roles" name="vantage_allowed_roles[' + idx + ']" class="form-control input-sm" placeholder="Roles/users (opt)"></div>' +
                '<div class="col-sm-3"><input type="text" data-field="vantage_allow_cidrs" name="vantage_allow_cidrs[' + idx + ']" class="form-control input-sm" style="font-family:monospace;" placeholder="Allow CIDRs (opt)"></div>' +
                '<div class="col-sm-3"><input type="text" data-field="vantage_deny_cidrs" name="vantage_deny_cidrs[' + idx + ']" class="form-control input-sm" style="font-family:monospace;" placeholder="Deny CIDRs (opt)"></div>' +
                '<div class="col-sm-2"><input type="date" data-field="vantage_secret_expires_at" name="vantage_secret_expires_at[' + idx + ']" class="form-control input-sm" title="Secret expiry date"></div></div>' +
                '<details style="margin-top:4px;font-size:11px;"><summary style="cursor:pointer;opacity:0.78;">mTLS / CA Certificates</summary>' +
                '<div class="row" style="margin-top:5px;">' +
                '<div class="col-sm-4"><input type="text" data-field="vantage_ca_cert_path" name="vantage_ca_cert_path[' + idx + ']" class="form-control input-sm" style="font-family:monospace;" placeholder="CA bundle PEM path (opt)"></div>' +
                '<div class="col-sm-4"><input type="text" data-field="vantage_client_cert_path" name="vantage_client_cert_path[' + idx + ']" class="form-control input-sm" style="font-family:monospace;" placeholder="mTLS client cert PEM path (opt)"></div>' +
                '<div class="col-sm-4"><input type="text" data-field="vantage_client_key_path" name="vantage_client_key_path[' + idx + ']" class="form-control input-sm" style="font-family:monospace;" placeholder="mTLS client key PEM path (opt)"></div></div></details>' +
                '<div class="mtr-vantage-status" style="font-size:11px;margin-top:4px;display:none;"></div>';
            container.appendChild(row);
            reindexVantages();
        });
    }

    // Multi-select chip picker helper for Device Groups & Specific Devices
    function initChipPicker(selectId, addBtnId, hiddenId, chipsId, filterInputId) {
        const sel = document.getElementById(selectId);
        const btn = document.getElementById(addBtnId);
        const hid = document.getElementById(hiddenId);
        const box = document.getElementById(chipsId);
        const flt = filterInputId ? document.getElementById(filterInputId) : null;
        if (!sel || !hid || !box) return;

        let items = (hid.value || '').split(',').map(s => s.trim()).filter(Boolean);
        const allOptions = Array.from(sel.options).slice(1).map(o => ({ value: o.value, text: o.text }));

        function sync() {
            hid.value = items.join(', ');
            if (!items.length) {
                box.innerHTML = '<span style="font-size:11px;opacity:0.6;">None selected</span>';
                return;
            }
            box.innerHTML = items.map((val, idx) =>
                '<span class="mtr-chip"><span>' + val.replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])) +
                '</span><button type="button" data-rm-idx="' + idx + '" title="Remove">&times;</button></span>'
            ).join('');
        }

        function addSelected() {
            const v = (sel.value || '').trim();
            if (v && !items.includes(v)) {
                items.push(v);
                sync();
            }
            sel.value = '';
        }

        if (btn) btn.addEventListener('click', addSelected);
        sel.addEventListener('change', addSelected);
        box.addEventListener('click', (e) => {
            const rm = e.target.closest('button[data-rm-idx]');
            if (!rm) return;
            items.splice(Number(rm.dataset.rmIdx), 1);
            sync();
        });

        if (flt) {
            flt.addEventListener('input', () => {
                const q = flt.value.trim().toLowerCase();
                const placeholder = sel.options[0];
                sel.innerHTML = '';
                sel.appendChild(placeholder);
                allOptions.forEach(opt => {
                    if (!q || opt.text.toLowerCase().includes(q) || opt.value.toLowerCase().includes(q)) {
                        const o = document.createElement('option');
                        o.value = opt.value;
                        o.text = opt.text;
                        sel.appendChild(o);
                    }
                });
            });
        }

        sync();
    }

    initChipPicker('mtr-group-picker', 'mtr-group-add-btn', 'mtr-schedule-groups', 'mtr-group-chips', null);
    initChipPicker('mtr-device-picker', 'mtr-device-add-btn', 'mtr-schedule-devices', 'mtr-device-chips', 'mtr-device-filter');
    initChipPicker('mtr-sched-vantage-picker', 'mtr-sched-vantage-add-btn', 'mtr-schedule-vantages', 'mtr-sched-vantage-chips', null);

    const vModeEl = document.getElementById('mtr-sched-vmode');
    const vWrapEl = document.getElementById('mtr-sched-vantages-wrap');
    if (vModeEl && vWrapEl) {
        vModeEl.addEventListener('change', () => {
            vWrapEl.style.display = vModeEl.value === 'selected' ? '' : 'none';
        });
    }

    const addExtBtn = document.getElementById('mtr-add-ext-btn');
    const extContainer = document.getElementById('mtr-ext-container');
    const extEmpty = document.getElementById('mtr-ext-empty');

    function reindexExt() {
        if (!extContainer) return;
        const rows = extContainer.querySelectorAll('.mtr-ext-row');
        rows.forEach((row, idx) => {
            row.querySelectorAll('[data-field]').forEach(el => {
                el.name = el.dataset.field + '[' + idx + ']';
            });
        });
        if (extEmpty) extEmpty.style.display = rows.length === 0 ? '' : 'none';
    }

    if (extContainer) {
        extContainer.addEventListener('click', (e) => {
            const btn = e.target.closest('.mtr-remove-ext');
            if (!btn) return;
            const row = btn.closest('.mtr-ext-row');
            if (row) { row.remove(); reindexExt(); }
        });
    }

    if (addExtBtn && extContainer) {
        addExtBtn.addEventListener('click', () => {
            const idx = extContainer.querySelectorAll('.mtr-ext-row').length;
            const row = document.createElement('div');
            row.className = 'row mtr-ext-row';
            row.style.cssText = 'margin-bottom:8px;padding-bottom:8px;border-bottom:1px solid rgba(128,128,128,0.15);';
            row.innerHTML =
                '<div class="col-sm-2"><input type="text" data-field="ext_name" name="ext_name[' + idx + ']" class="form-control input-sm" placeholder="Label (e.g. M365)"></div>' +
                '<div class="col-sm-3"><input type="text" data-field="ext_target" name="ext_target[' + idx + ']" class="form-control input-sm" style="font-family:monospace;" placeholder="Host or IP (e.g. 1.1.1.1)"></div>' +
                '<div class="col-sm-1"><select data-field="ext_protocol" name="ext_protocol[' + idx + ']" class="form-control input-sm"><option value="icmp">ICMP</option><option value="tcp">TCP</option><option value="udp">UDP</option></select></div>' +
                '<div class="col-sm-1"><input type="number" min="1" max="65535" data-field="ext_port" name="ext_port[' + idx + ']" class="form-control input-sm" value="443" title="TCP Port"></div>' +
                '<div class="col-sm-2"><input type="number" step="0.1" min="1" max="5000" data-field="ext_warn_rtt" name="ext_warn_rtt[' + idx + ']" class="form-control input-sm" placeholder="Warn RTT ms"></div>' +
                '<div class="col-sm-1"><input type="number" step="0.1" min="0.1" max="100" data-field="ext_deg_loss" name="ext_deg_loss[' + idx + ']" class="form-control input-sm" placeholder="Loss%"></div>' +
                '<div class="col-sm-2 text-right" style="padding-top:3px;white-space:nowrap;">' +
                '<label class="checkbox-inline" style="margin-right:6px;"><input type="checkbox" data-field="ext_enabled" name="ext_enabled[' + idx + ']" value="1" checked> On</label>' +
                '<button type="button" class="btn btn-xs btn-danger mtr-remove-ext" title="Remove target"><i class="fa fa-trash"></i></button></div>';
            extContainer.appendChild(row);
            reindexExt();
        });
    }

    const addGtBtn = document.getElementById('mtr-add-gt-btn');
    const gtContainer = document.getElementById('mtr-gt-container');
    const gtEmpty = document.getElementById('mtr-gt-empty');
    const availGroupsForGt = @json($availableGroups ?? []);

    function reindexGt() {
        if (!gtContainer) return;
        const rows = gtContainer.querySelectorAll('.mtr-gt-row');
        rows.forEach((row, idx) => {
            row.querySelectorAll('[data-field]').forEach(el => {
                el.name = el.dataset.field + '[' + idx + ']';
            });
        });
        if (gtEmpty) gtEmpty.style.display = rows.length === 0 ? '' : 'none';
    }

    if (gtContainer) {
        gtContainer.addEventListener('click', (e) => {
            const btn = e.target.closest('.mtr-remove-gt');
            if (!btn) return;
            const row = btn.closest('.mtr-gt-row');
            if (row) { row.remove(); reindexGt(); }
        });
    }

    if (addGtBtn && gtContainer) {
        addGtBtn.addEventListener('click', () => {
            const idx = gtContainer.querySelectorAll('.mtr-gt-row').length;
            const opts = '<option value="">— Select Device Group —</option>' +
                availGroupsForGt.map(g => '<option value="' + String(g.name || '').replace(/"/g, '&quot;') + '">' + String(g.name || '').replace(/</g, '&lt;') + '</option>').join('');
            const row = document.createElement('div');
            row.className = 'row mtr-gt-row';
            row.style.cssText = 'margin-bottom:8px;padding-bottom:8px;border-bottom:1px solid rgba(128,128,128,0.15);';
            row.innerHTML =
                '<div class="col-sm-5"><select data-field="gt_group" name="gt_group[' + idx + ']" class="form-control input-sm">' + opts + '</select></div>' +
                '<div class="col-sm-3"><input type="number" step="0.1" min="1" max="5000" data-field="gt_warn_rtt" name="gt_warn_rtt[' + idx + ']" class="form-control input-sm" placeholder="Warn RTT (ms)"></div>' +
                '<div class="col-sm-3"><input type="number" step="0.1" min="0.1" max="100" data-field="gt_deg_loss" name="gt_deg_loss[' + idx + ']" class="form-control input-sm" placeholder="Degraded Loss (%)"></div>' +
                '<div class="col-sm-1 text-right" style="padding-top:3px;"><button type="button" class="btn btn-xs btn-danger mtr-remove-gt" title="Remove rule"><i class="fa fa-trash"></i></button></div>';
            gtContainer.appendChild(row);
            reindexGt();
        });
    }

    const tpContainer = document.getElementById('mtr-tp-container');
    const addTpBtn = document.getElementById('mtr-add-tp-btn');
    const runProfStatus = document.getElementById('mtr-run-prof-status');

    function reindexTp() {
        if (!tpContainer) return;
        tpContainer.querySelectorAll('.mtr-tp-row').forEach((row, idx) => {
            row.querySelectorAll('[data-field]').forEach(el => { el.name = el.dataset.field + '[' + idx + ']'; });
        });
    }

    if (tpContainer) {
        tpContainer.addEventListener('click', async (e) => {
            const del = e.target.closest('.mtr-remove-tp');
            if (del) {
                const row = del.closest('.mtr-tp-row');
                if (row) { row.remove(); reindexTp(); }
                return;
            }
            const runBtn = e.target.closest('.mtr-run-tp');
            if (runBtn && runProfStatus) {
                const pid = runBtn.dataset.profileId || '';
                runBtn.disabled = true;
                runProfStatus.textContent = 'Starting profile...';
                try {
                    const res = await fetch(root.dataset.runProfileUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf },
                        body: JSON.stringify({ profile: pid })
                    });
                    const data = await res.json();
                    runProfStatus.style.color = (res.ok && data.ok) ? '#3c763d' : '#a94442';
                    runProfStatus.textContent = (res.ok && data.ok) ? ('✓ ' + (data.message || 'Started')) : ('✗ ' + (data.error || 'Failed'));
                } catch (err) {
                    runProfStatus.style.color = '#a94442';
                    runProfStatus.textContent = '✗ Request failed';
                } finally {
                    runBtn.disabled = false;
                }
            }
        });
    }

    if (addTpBtn && tpContainer) {
        addTpBtn.addEventListener('click', () => {
            const idx = tpContainer.querySelectorAll('.mtr-tp-row').length;
            const row = document.createElement('div');
            row.className = 'mtr-tp-row';
            row.style.cssText = 'margin-bottom:10px;padding-bottom:10px;border-bottom:1px solid rgba(128,128,128,0.18);';
            row.innerHTML =
                '<input type="hidden" data-field="tp_id" name="tp_id[' + idx + ']" value="">' +
                '<div class="row">' +
                '<div class="col-sm-2"><input type="text" data-field="tp_name" name="tp_name[' + idx + ']" class="form-control input-sm" placeholder="Profile Name"></div>' +
                '<div class="col-sm-2"><input type="text" data-field="tp_purpose" name="tp_purpose[' + idx + ']" class="form-control input-sm" placeholder="Purpose"></div>' +
                '<div class="col-sm-1"><select data-field="tp_protocol" name="tp_protocol[' + idx + ']" class="form-control input-sm"><option value="icmp">ICMP</option><option value="tcp">TCP</option><option value="udp">UDP</option></select></div>' +
                '<div class="col-sm-1"><input type="number" min="1" max="65535" data-field="tp_port" name="tp_port[' + idx + ']" class="form-control input-sm" value="443"></div>' +
                '<div class="col-sm-2"><select data-field="tp_tos" name="tp_tos[' + idx + ']" class="form-control input-sm"><option value="0">BE (CS0 / 0)</option><option value="184">EF Voice (184)</option><option value="136">AF41 Video (136)</option><option value="72">AF21 Critical (72)</option><option value="128">CS4 OT/Ctrl (128)</option><option value="32">CS1 Bulk (32)</option></select></div>' +
                '<div class="col-sm-1"><input type="number" min="64" max="1500" data-field="tp_packet_size" name="tp_packet_size[' + idx + ']" class="form-control input-sm" value="64"></div>' +
                '<div class="col-sm-1"><input type="number" min="3" max="50" data-field="tp_count" name="tp_count[' + idx + ']" class="form-control input-sm" value="10"></div>' +
                '<div class="col-sm-2 text-right" style="padding-top:3px;white-space:nowrap;">' +
                '<label class="checkbox-inline" style="margin-right:4px;"><input type="checkbox" data-field="tp_enabled" name="tp_enabled[' + idx + ']" value="1" checked> On</label>' +
                '<button type="button" class="btn btn-xs btn-danger mtr-remove-tp" title="Remove profile"><i class="fa fa-trash"></i></button></div></div>' +
                '<div class="row" style="margin-top:5px;">' +
                '<div class="col-sm-2"><select data-field="tp_schedule" name="tp_schedule[' + idx + ']" class="form-control input-sm"><option value="manual">Manual only</option><option value="hourly">Hourly</option><option value="every_six_hours">Every 6 Hours</option><option value="daily">Daily</option><option value="weekly">Weekly</option></select></div>' +
                '<div class="col-sm-2"><select data-field="tp_vantage" name="tp_vantage[' + idx + ']" class="form-control input-sm"><option value="auto">Probe: Auto</option><option value="local">Probe: Local</option><option value="all">Probe: All</option></select></div>' +
                '<div class="col-sm-3"><input type="text" data-field="tp_targets" name="tp_targets[' + idx + ']" class="form-control input-sm" style="font-family:monospace;" placeholder="group:WAN, host, or IP"></div>' +
                '<div class="col-sm-1"><input type="number" step="0.1" min="1" max="5000" data-field="tp_warn_rtt" name="tp_warn_rtt[' + idx + ']" class="form-control input-sm" placeholder="ms"></div>' +
                '<div class="col-sm-1"><input type="number" step="0.1" min="0.1" max="100" data-field="tp_deg_loss" name="tp_deg_loss[' + idx + ']" class="form-control input-sm" placeholder="%"></div>' +
                '<div class="col-sm-1"><input type="number" min="1" max="365" data-field="tp_retention" name="tp_retention[' + idx + ']" class="form-control input-sm" value="30"></div>' +
                '<div class="col-sm-2" style="padding-top:3px;font-size:11px;white-space:nowrap;">' +
                '<label class="checkbox-inline" style="margin-right:4px;"><input type="checkbox" data-field="tp_exclude_maintenance" name="tp_exclude_maintenance[' + idx + ']" value="1" checked> Maint</label>' +
                '<label class="checkbox-inline" style="margin-right:4px;"><input type="checkbox" data-field="tp_confirm_repeat" name="tp_confirm_repeat[' + idx + ']" value="1"> Confirm</label>' +
                '<input type="hidden" data-field="tp_max_retries" name="tp_max_retries[' + idx + ']" value="1"></div></div>';
            tpContainer.appendChild(row);
            reindexTp();
        });
    }

    const runSchedBtn = document.getElementById('mtr-run-sched-now');
    const runSchedStatus = document.getElementById('mtr-run-sched-status');
    if (runSchedBtn && runSchedStatus) {
        runSchedBtn.addEventListener('click', async () => {
            runSchedBtn.disabled = true;
            runSchedBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Starting...';
            runSchedStatus.textContent = '';
            try {
                const res = await fetch(root.dataset.runScheduleUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf },
                    body: '{}'
                });
                const data = await res.json();
                if (res.ok && data.ok) {
                    runSchedStatus.style.color = '#3c763d';
                    runSchedStatus.textContent = '✓ ' + (data.message || 'Started in background.');
                } else {
                    runSchedStatus.style.color = '#a94442';
                    runSchedStatus.textContent = '✗ ' + (data.error || ('HTTP ' + res.status));
                }
            } catch (e) {
                runSchedStatus.style.color = '#a94442';
                runSchedStatus.textContent = '✗ Request failed';
            } finally {
                runSchedBtn.disabled = false;
                runSchedBtn.innerHTML = '<i class="fa fa-play"></i> Run Now';
            }
        });
    }

    const helpBtn = document.getElementById('mtr-toggle-probe-help');
    const helpBox = document.getElementById('mtr-probe-help-box');
    if (helpBtn && helpBox) {
        helpBtn.addEventListener('click', () => {
            helpBox.style.display = helpBox.style.display === 'none' ? 'block' : 'none';
        });
    }

    const sshToggle = document.getElementById('mtr-toggle-ssh-install');
    const sshBox = document.getElementById('mtr-ssh-install-box');
    if (sshToggle && sshBox) {
        sshToggle.addEventListener('click', () => {
            sshBox.style.display = sshBox.style.display === 'none' ? 'block' : 'none';
        });
    }

    const sshBtn = document.getElementById('mtr-ssh-install-btn');
    const sshStatus = document.getElementById('mtr-ssh-install-status');
    if (sshBtn && sshStatus) {
        sshBtn.addEventListener('click', async () => {
            const host = (document.getElementById('ssh-host')?.value || '').trim();
            const user = (document.getElementById('ssh-user')?.value || '').trim();
            const pass = document.getElementById('ssh-pass')?.value || '';
            if (!host || !user || !pass) {
                sshStatus.style.display = 'block';
                sshStatus.innerHTML = '<div class="alert alert-warning" style="margin:0;padding:8px 10px;">Enter Remote Host, SSH User, and SSH Password.</div>';
                return;
            }
            sshBtn.disabled = true;
            sshBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Installing via SSH...';
            sshStatus.style.display = 'block';
            sshStatus.innerHTML = '<div class="alert alert-info" style="margin:0;padding:8px 10px;">Connecting to ' + host + ' via SSH and deploying mtr-probe.py...</div>';

            try {
                const res = await fetch(root.dataset.installVantageUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf },
                    body: JSON.stringify({
                        host: host,
                        ssh_port: Number(document.getElementById('ssh-port')?.value || 22),
                        ssh_user: user,
                        ssh_password: pass,
                        probe_port: Number(document.getElementById('ssh-probe-port')?.value || 8765),
                        display_name: (document.getElementById('ssh-display-name')?.value || '').trim(),
                        vantage_id: (document.getElementById('ssh-vantage-id')?.value || '').trim(),
                        poller_group: (document.getElementById('ssh-poller-group')?.value || '').trim(),
                        expected_host_key_fingerprint: (document.getElementById('ssh-host-fp')?.value || '').trim(),
                        auto_register: !!document.getElementById('ssh-auto-reg')?.checked
                    })
                });
                const data = await res.json();
                document.getElementById('ssh-pass').value = '';
                const safeOut = String(data.output || data.error || '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
                if (res.ok && data.ok) {
                    sshStatus.innerHTML = '<div class="alert alert-success" style="margin:0;padding:8px 10px;"><strong>Installed &amp; Running!</strong> Endpoint: <code>' + String(data.url || '') + '</code>' +
                        (data.registered ? ' — Auto-registered in Remote Poller Vantages. Reloading...' : '') +
                        '<pre style="margin:6px 0 0 0;font-size:11px;max-height:140px;overflow:auto;">' + safeOut + '</pre></div>';
                    if (data.registered) {
                        setTimeout(() => window.location.reload(), 1200);
                    }
                } else {
                    sshStatus.innerHTML = '<div class="alert alert-danger" style="margin:0;padding:8px 10px;"><strong>Installation failed:</strong><pre style="margin:6px 0 0 0;font-size:11px;max-height:160px;overflow:auto;">' + safeOut + '</pre></div>';
                }
            } catch (e) {
                sshStatus.innerHTML = '<div class="alert alert-danger" style="margin:0;padding:8px 10px;">Request failed: ' + String(e.message || e) + '</div>';
            } finally {
                sshBtn.disabled = false;
                sshBtn.innerHTML = '<i class="fa fa-rocket"></i> Install &amp; Start Probe';
            }
        });
    }
    const copyProbeBtn = document.getElementById('mtr-copy-probe-cmd');
    const probePre = document.getElementById('mtr-probe-install-cmd');
    if (copyProbeBtn && probePre) {
        copyProbeBtn.addEventListener('click', async () => {
            const txt = probePre.textContent || '';
            try {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    await navigator.clipboard.writeText(txt);
                }
                const orig = copyProbeBtn.innerHTML;
                copyProbeBtn.innerHTML = '<i class="fa fa-check"></i> Copied!';
                setTimeout(() => { copyProbeBtn.innerHTML = orig; }, 1600);
            } catch (e) {}
        });
    }
})();
</script>

@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
<style>
.mtr-wrap { margin-top: 10px; }
.mtr-toolbar { display: flex; flex-wrap: wrap; gap: 6px; align-items: flex-end; padding: 10px 12px; border: 1px solid rgba(128,128,128,0.25); border-radius: 6px; margin-bottom: 12px; background: rgba(128,128,128,0.04); }
.mtr-field { display: flex; flex-direction: column; gap: 3px; font-size: 12px; }
.mtr-field label { margin: 0; font-weight: 600; opacity: 0.85; font-size: 11px; }
.mtr-pills { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; align-items: center; }
.mtr-pill { cursor: pointer; font-size: 11px; padding: 3px 10px; border-radius: 12px; border: 1px solid rgba(128,128,128,0.35); background: transparent; color: inherit; }
.mtr-pill:hover, .mtr-pill.active { background: #337ab7; color: #fff; border-color: #337ab7; }
.mtr-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(165px, 1fr)); gap: 10px; margin-bottom: 12px; }
.mtr-kpi { padding: 11px 14px; border: 1px solid rgba(128,128,128,0.25); border-radius: 6px; background: rgba(128,128,128,0.03); }
.mtr-kpi-label { font-size: 11px; opacity: 0.75; }
.mtr-kpi-val { font-size: 18px; font-weight: 700; font-family: monospace; margin-top: 4px; }
.mtr-path-card { border: 1px solid rgba(128,128,128,0.25); border-radius: 6px; padding: 12px 14px; margin-bottom: 12px; background: rgba(128,128,128,0.02); }
.mtr-path-head { display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 8px; margin-bottom: 10px; font-size: 12px; }
.mtr-legend { display: flex; flex-wrap: wrap; gap: 12px; font-size: 11px; opacity: 0.8; }
.mtr-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; vertical-align: middle; margin-right: 4px; }
.mtr-path-strip { display: flex; gap: 8px; overflow-x: auto; padding: 2px 1px 6px 1px; }
.mtr-node { min-width: 125px; flex: 1; padding: 9px 10px; border: 1px solid rgba(128,128,128,0.28); border-radius: 6px; font-size: 11px; background: rgba(128,128,128,0.03); cursor: pointer; text-align: left; transition: border-color 0.15s, background 0.15s; }
.mtr-node:hover { background: rgba(51,122,183,0.06); }
.mtr-node.selected { border-color: #337ab7; box-shadow: 0 0 0 1px #337ab7; background: rgba(51,122,183,0.08); }
.mtr-node-loss { background: rgba(217,83,79,0.08); border-color: rgba(217,83,79,0.45); }
.mtr-node-timeout { opacity: 0.65; }
.mtr-inspector { margin-top: 10px; padding: 10px 12px; border: 1px solid rgba(128,128,128,0.22); border-radius: 5px; background: rgba(128,128,128,0.05); font-size: 12px; display: flex; flex-wrap: wrap; justify-content: space-between; align-items: center; gap: 10px; }
.mtr-badge { display: inline-block; padding: 2px 7px; border-radius: 4px; font-size: 11px; font-weight: 600; }
.mtr-badge-internal { background: rgba(51,122,183,0.16); color: #337ab7; border: 1px solid rgba(51,122,183,0.35); }
.mtr-badge-private { background: rgba(91,192,222,0.16); color: #31b0d5; border: 1px solid rgba(91,192,222,0.35); }
.mtr-badge-isp { background: rgba(240,173,78,0.16); color: #d58512; border: 1px solid rgba(240,173,78,0.35); }
.mtr-badge-loss { background: #d9534f; color: #fff; }
.mtr-badge-ok { background: rgba(92,184,92,0.18); color: #3c763d; border: 1px solid rgba(92,184,92,0.4); }
.mtr-badge-warn { background: rgba(240,173,78,0.2); color: #8a6d3b; border: 1px solid rgba(240,173,78,0.45); }
.mtr-badge-err { background: rgba(217,83,79,0.18); color: #a94442; border: 1px solid rgba(217,83,79,0.45); }
.mtr-badge-rl { background: rgba(128,128,128,0.2); color: inherit; }
.mtr-bar-track { width: 100%; height: 8px; border-radius: 4px; background: rgba(128,128,128,0.18); overflow: hidden; }
.mtr-bar-fill { height: 100%; border-radius: 4px; }
.mtr-mono { font-family: monospace; font-size: 12px; }
.mtr-snap-list { max-height: 280px; overflow-y: auto; }
.mtr-row-selected { background: rgba(51,122,183,0.09) !important; }
.mtr-diff-changed { background: rgba(240,173,78,0.14); }
.mtr-charts-grid { display: grid; grid-template-columns: repeat(auto-fit, minmax(380px, 1fr)); gap: 12px; margin-bottom: 12px; }
.mtr-chart-card { border: 1px solid rgba(128,128,128,0.25); border-radius: 6px; padding: 12px 14px; background: rgba(128,128,128,0.02); min-width: 0; }
.mtr-chart-head { display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap; margin-bottom: 8px; font-size: 12px; }
.mtr-chart-svg { width: 100%; height: auto; display: block; overflow: visible; }
.mtr-vantage-strip { display: grid; grid-template-columns: repeat(auto-fill, minmax(210px, 1fr)); gap: 8px; margin-bottom: 12px; }
.mtr-vcard { padding: 9px 11px; border: 1px solid rgba(128,128,128,0.28); border-radius: 6px; background: rgba(128,128,128,0.03); cursor: pointer; text-align: left; font-size: 12px; transition: border-color 0.15s, background 0.15s; }
.mtr-vcard:hover { background: rgba(51,122,183,0.06); }
.mtr-vcard.active { border-color: #337ab7; box-shadow: 0 0 0 1px #337ab7; background: rgba(51,122,183,0.08); }
.mtr-vcard-bad { border-left: 3px solid #d9534f; }
.mtr-vcard-warn { border-left: 3px solid #f0ad4e; }
.mtr-vcard-ok { border-left: 3px solid #5cb85c; }
.mtr-vpicker-bar { padding: 10px 12px; border: 1px solid rgba(128,128,128,0.25); border-radius: 6px; margin-bottom: 12px; background: rgba(128,128,128,0.04); font-size: 12px; }
.mtr-live-banner { display: none; flex-direction: column; gap: 0; border-radius: 7px; margin-bottom: 12px; background: #0b1120; color: #e2e8f0; border: 1px solid #334155; font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 12px; overflow: hidden; box-shadow: 0 4px 14px rgba(0,0,0,0.22); }
.mtr-live-head { display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; padding: 9px 13px; background: #111827; border-bottom: 1px solid #1f2937; }
.mtr-live-term { padding: 8px 13px 11px 13px; overflow-x: auto; }
.mtr-live-term table { width: 100%; border-collapse: collapse; margin: 0; color: #e2e8f0; font-size: 12px; }
.mtr-live-term th { color: #94a3b8; font-weight: 600; padding: 4px 8px; border-bottom: 1px solid #1f2937; text-align: left; }
.mtr-live-term td { padding: 4px 8px; border-bottom: 1px solid rgba(51,65,85,0.4); }
.mtr-live-term tr:last-child td { border-bottom: none; }
@keyframes mtrPulse { 0%, 100% { opacity: 1; } 50% { opacity: 0.25; } }
.mtr-live-dot { display: inline-block; width: 9px; height: 9px; border-radius: 50%; background: #4ade80; animation: mtrPulse 1s infinite; margin-right: 6px; }
</style>

<div class="mtr-wrap" id="mtr-device-app"
     data-run-url="{{ route('mtr_plugin.device.run', ['device' => $device->device_id]) }}"
     data-vantages-url="{{ route('mtr_plugin.device.vantages', ['device' => $device->device_id]) }}"
     data-snapshots-url="{{ route('mtr_plugin.device.snapshots', ['device' => $device->device_id]) }}"
     data-analytics-url="{{ route('mtr_plugin.device.analytics', ['device' => $device->device_id]) }}"
     data-compare-url="{{ route('mtr_plugin.device.compare', ['device' => $device->device_id]) }}"
     data-bidir-url="{{ route('mtr_plugin.bidirectional') }}"
     data-mtu-url="{{ route('mtr_plugin.mtu') }}"
     data-l2-url="{{ route('mtr_plugin.device.l2_path', ['device' => $device->device_id]) }}"
     data-device-id="{{ $device->device_id }}"
     data-csrf="{{ csrf_token() }}">

    @if (! ($binaryCheck['ok'] ?? false))
        <div class="alert alert-warning">
            <strong>Local MTR binary check failed:</strong> {{ $binaryCheck['error'] ?? 'mtr not executable' }}.
            Verify the binary path under <a href="{{ route('mtr_plugin.settings') }}" class="alert-link">Overview → Plugins → LibreNMS-MTR Settings</a>.
        </div>
    @endif

    {{-- Quick Targets (Device Mgmt + BGP Peers) --}}
    @if (count($quickTargets) > 1)
        <div class="mtr-pills">
            <span style="font-size: 11px; opacity: 0.75;"><i class="fa fa-crosshairs"></i> Quick Targets:</span>
            @foreach ($quickTargets as $idx => $qt)
                <button type="button" class="mtr-pill {{ $idx === 0 ? 'active' : '' }}" data-target="{{ $qt['target'] }}">
                    {{ $qt['label'] }}
                </button>
            @endforeach
        </div>
    @endif

    {{-- Controls Toolbar --}}
    <div class="mtr-toolbar">
        <div class="mtr-field" style="width: 165px;">
            <label for="mtr-vantage">Source Vantage @if (! empty($pinnedVantages)) <span class="label label-primary" style="font-size: 9px; padding: 1px 4px;">{{ count($pinnedVantages) }} Pinned</span> @elseif (($defaultVantage ?? 'local') !== 'local') <span class="label label-info" style="font-size: 9px; padding: 1px 4px;">Grp {{ $devicePollerGroup ?? 0 }}</span> @endif</label>
            <select id="mtr-vantage" class="form-control input-sm">
                @if (count($vantages) > 1)
                    <option value="__all__" {{ count($pinnedVantages ?? []) > 1 ? 'selected' : '' }}>★ All Locations ({{ count($vantages) }})</option>
                @endif
                @foreach ($vantages as $v)
                    <option value="{{ $v['id'] }}" {{ count($pinnedVantages ?? []) <= 1 && (($pinnedVantages[0] ?? ($defaultVantage ?? 'local')) === $v['id']) ? 'selected' : '' }}>{{ $v['name'] }}</option>
                @endforeach
            </select>
        </div>

        <div class="mtr-field" style="width: 160px; flex: 0 1 180px;">
            <label for="mtr-target">Target IP / Hostname</label>
            <input id="mtr-target" type="text" class="form-control input-sm mtr-mono" value="{{ $defaultTarget }}" @if (! $allowCustomTargets) readonly @endif>
        </div>

        <div class="mtr-field" style="width: 72px;">
            <label for="mtr-protocol">Proto</label>
            <select id="mtr-protocol" class="form-control input-sm">
                <option value="icmp" {{ $defaultProtocol === 'icmp' ? 'selected' : '' }}>ICMP</option>
                <option value="tcp" {{ $defaultProtocol === 'tcp' ? 'selected' : '' }}>TCP</option>
                <option value="udp" {{ $defaultProtocol === 'udp' ? 'selected' : '' }}>UDP</option>
            </select>
        </div>

        <div class="mtr-field" id="mtr-port-wrap" style="width: 72px; {{ $defaultProtocol === 'tcp' ? '' : 'display:none;' }}">
            <label for="mtr-port">Port</label>
            <input id="mtr-port" type="number" min="1" max="65535" class="form-control input-sm" value="{{ $defaultTcpPort }}">
        </div>

        <div class="mtr-field" style="width: 78px;">
            <label for="mtr-count">Cycles</label>
            <select id="mtr-count" class="form-control input-sm">
                @foreach ([5, 10, 20, 30, 50] as $c)
                    <option value="{{ $c }}" {{ (int) $defaultCount === $c ? 'selected' : '' }}>{{ $c }} pkts</option>
                @endforeach
            </select>
        </div>

        <div class="mtr-field" style="width: 72px;">
            <label for="mtr-psize">Size</label>
            <select id="mtr-psize" class="form-control input-sm" title="Packet size (use 1400B/1472B to test WAN/VPN MTU)">
                <option value="">64B</option>
                <option value="1400">1400B</option>
                <option value="1472">1472B</option>
            </select>
        </div>

        <div class="mtr-field" style="width: 64px;">
            <label for="mtr-ipver">IP</label>
            <select id="mtr-ipver" class="form-control input-sm">
                <option value="auto">Auto</option>
                <option value="4">IPv4</option>
                <option value="6">IPv6</option>
            </select>
        </div>

        <div class="mtr-field" style="width: 88px;">
            <label for="mtr-tos">QoS</label>
            <select id="mtr-tos" class="form-control input-sm" title="DSCP / ToS class (-Q) for QoS path comparison">
                <option value="0">BE (CS0)</option>
                <option value="184">EF (Voice)</option>
                <option value="136">AF41 (Vid)</option>
                <option value="72">AF21 (Crit)</option>
                <option value="32">CS1 (Bulk)</option>
            </select>
        </div>

        <div class="mtr-field" style="width: 64px;">
            <label for="mtr-autorefresh">Auto <span id="mtr-auto-cd" style="font-weight: normal; color: #5cb85c;"></span></label>
            <select id="mtr-autorefresh" class="form-control input-sm" title="Periodic snapshot auto-refresh interval">
                <option value="0">Off</option>
                <option value="15">15s</option>
                <option value="30">30s</option>
                <option value="60">60s</option>
            </select>
        </div>

        @if (! empty($testProfiles))
            <div class="mtr-field" style="width: 118px; min-width: 112px;">
                <label for="mtr-profile-select">Profile</label>
                <select id="mtr-profile-select" class="form-control input-sm" title="Apply a reusable Named Test Profile preset">
                    <option value="">Custom</option>
                    @foreach ($testProfiles as $tp)
                        <option value="{{ $tp['id'] }}"
                                data-proto="{{ $tp['protocol'] }}"
                                data-port="{{ (int) $tp['port'] }}"
                                data-count="{{ (int) $tp['count'] }}"
                                data-size="{{ (int) $tp['packet_size'] }}"
                                data-tos="{{ (int) $tp['tos'] }}">{{ $tp['name'] }}</option>
                    @endforeach
                </select>
            </div>
        @endif
        <div class="mtr-field" style="flex-direction: row; align-items: center; gap: 4px; padding-bottom: 1px; margin-left: auto;">
            <button type="button" id="mtr-run-btn" class="btn btn-primary btn-sm" title="Run MTR and save snapshot">
                <i class="fa fa-play"></i> Run
            </button>
            <button type="button" id="mtr-live-btn" class="btn btn-success btn-sm" title="Continuous CLI-style live MTR stream until stopped (ephemeral — nothing saved to disk)">
                <i class="fa fa-bolt"></i> Live
            </button>
            <button type="button" id="mtr-qos-matrix-btn" class="btn btn-default btn-sm" title="Run Best Effort (CS0), Voice (EF), and Video (AF41) back-to-back and compare side-by-side">
                <i class="fa fa-columns"></i> QoS
            </button>
            @if (count($vantages) > 1)
                <button type="button" id="mtr-bidir-toggle-btn" class="btn btn-default btn-sm" title="Run coordinated Forward &amp; Reverse MTR between two probes to detect asymmetric routing">
                    <i class="fa fa-exchange"></i> Bidir
                </button>
            @endif
            <button type="button" id="mtr-mtu-btn" class="btn btn-default btn-sm" title="Automated Path MTU Discovery (DF-bit binary search, PMTUD black-hole &amp; VPN/tunnel impact)">
                <i class="fa fa-arrows-h"></i> MTU
            </button>
            <button type="button" id="mtr-l2-btn" class="btn btn-default btn-sm" title="Combined Layer 2 / Layer 3 LAN topology path using LibreNMS LLDP/CDP, FDB, ARP, VLAN &amp; LACP">
                <i class="fa fa-sitemap"></i> L2/L3 Path
            </button>
            <button type="button" id="mtr-baseline-btn" class="btn btn-default btn-sm" title="Run MTR and pin as baseline">
                <i class="fa fa-bookmark-o"></i> Baseline
            </button>
            @if (count($vantages) > 1)
                <button type="button" id="mtr-vpicker-toggle" class="btn btn-default btn-sm" title="Choose & pin specific locations for this device">
                    <i class="fa fa-map-marker"></i>
                </button>
            @endif
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm" title="Fleet MTR Overview">
                <i class="fa fa-globe"></i> Fleet
            </a>
        </div>
    </div>

    {{-- Multi-Location Picker & Per-Device Pinning --}}
    @if (count($vantages) > 1)
        <div class="mtr-vpicker-bar" id="mtr-vpicker-bar" style="display: none;">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 6px;">
                <strong><i class="fa fa-map-marker"></i> Select Locations for {{ $device->hostname }}</strong>
                <div style="display: flex; gap: 6px;">
                    <button type="button" id="mtr-run-selected-btn" class="btn btn-xs btn-primary"><i class="fa fa-play"></i> Run Selected (Parallel)</button>
                    <button type="button" id="mtr-pin-vantages-btn" class="btn btn-xs btn-default"><i class="fa fa-thumb-tack"></i> Pin for This Device</button>
                    <span id="mtr-pin-status" style="font-size: 11px; opacity: 0.8;"></span>
                </div>
            </div>
            <div style="display: flex; flex-wrap: wrap; gap: 12px;">
                @foreach ($vantages as $v)
                    @php
                        $isChecked = ! empty($pinnedVantages) ? in_array($v['id'], $pinnedVantages, true) : true;
                    @endphp
                    <label class="checkbox-inline" style="margin: 0;">
                        <input type="checkbox" class="mtr-vpicker-cb" value="{{ $v['id'] }}" {{ $isChecked ? 'checked' : '' }}> {{ $v['name'] }}
                    </label>
                @endforeach
            </div>
        </div>
    @endif

    @if (count($vantages) > 1)
        <div class="mtr-vpicker-bar" id="mtr-bidir-panel" style="display: none; border-left: 3px solid #337ab7;">
            <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 8px;">
                <strong><i class="fa fa-exchange"></i> Bidirectional MTR (Forward vs. Reverse Path Asymmetry)</strong>
                <div class="form-inline" style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                    <select id="mtr-bidir-src" class="form-control input-sm">
                        @foreach ($vantages as $vi => $v)
                            <option value="{{ $v['id'] }}" {{ $vi === 0 ? 'selected' : '' }}>Probe A: {{ $v['name'] }}</option>
                        @endforeach
                    </select>
                    <span style="font-weight: 700;">⇄</span>
                    <select id="mtr-bidir-dst" class="form-control input-sm">
                        @foreach ($vantages as $vi => $v)
                            <option value="{{ $v['id'] }}" {{ $vi === 1 ? 'selected' : '' }}>Probe B: {{ $v['name'] }}</option>
                        @endforeach
                    </select>
                    <button type="button" id="mtr-bidir-run-btn" class="btn btn-primary btn-sm"><i class="fa fa-play"></i> Run Bidirectional</button>
                    <button type="button" id="mtr-bidir-close-btn" class="btn btn-default btn-xs">Close</button>
                </div>
            </div>
            <div id="mtr-bidir-result" style="display: none;"></div>
        </div>
    @endif

    <div id="mtr-mtu-panel" class="mtr-vpicker-bar" style="display: none; border-left: 3px solid #5bc0de;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
            <strong><i class="fa fa-arrows-h"></i> Automated Path MTU Discovery (DF-Bit Binary Search &amp; Tunnel Impact)</strong>
            <button type="button" id="mtr-mtu-close-btn" class="btn btn-default btn-xs">Close</button>
        </div>
        <div id="mtr-mtu-result"></div>
    </div>

    <div id="mtr-l2-panel" style="display: none; margin-bottom: 12px; background: #14171c; color: #e6edf3; border: 1px solid #2b313a; border-radius: 10px; padding: 16px 18px;">
        <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 10px; margin-bottom: 10px;">
            <div>
                <div style="font-size: 16px; font-weight: 700;">Combined Layer 2 / Layer 3 path</div>
                <div style="font-size: 12px; color: #8b949e;">Enriched LAN troubleshooting view (LibreNMS LLDP/CDP, FDB, ARP, VLAN, LACP + MTR)</div>
            </div>
            <button type="button" id="mtr-l2-close-btn" class="btn btn-default btn-xs">Close</button>
        </div>
        <div id="mtr-l2-result"></div>
    </div>

    <div id="mtr-error-box" class="alert alert-danger" style="display: none;"></div>

    {{-- Live Continuous Stream Terminal (CLI-style ephemeral troubleshooting) --}}
    <div class="mtr-live-banner" id="mtr-live-banner">
        <div class="mtr-live-head">
            <div>
                <span class="mtr-live-dot"></span>
                <strong style="color: #4ade80;">LIVE MTR</strong>
                <span id="mtr-live-meta" style="margin-left: 8px; color: #cbd5e1;"></span>
                <span style="opacity: 0.65; margin-left: 8px; font-size: 11px;">(ephemeral — not saved to disk)</span>
            </div>
            <div style="display: flex; gap: 6px;">
                <button type="button" id="mtr-live-reset" class="btn btn-xs btn-default" title="Reset cumulative packet statistics (like pressing 'r' in CLI mtr)"><i class="fa fa-undo"></i> Reset Stats</button>
                <button type="button" id="mtr-live-stop" class="btn btn-xs btn-danger"><i class="fa fa-stop"></i> Stop</button>
            </div>
        </div>
        <div class="mtr-live-term" id="mtr-live-term">
            <div style="padding: 8px 0; color: #94a3b8;"><i class="fa fa-spinner fa-spin"></i> Waiting for first packet...</div>
        </div>
    </div>

    {{-- Side-by-Side QoS Matrix (BE vs EF vs AF41) --}}
    <div class="panel panel-default" id="mtr-qos-panel" style="display: none;">
        <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
            <span><strong><i class="fa fa-columns"></i> Side-by-Side QoS Matrix (BE vs EF Voice vs AF41 Video)</strong></span>
            <button type="button" id="mtr-qos-close" class="btn btn-xs btn-default"><i class="fa fa-times"></i> Close</button>
        </div>
        <div class="panel-body" id="mtr-qos-body" style="padding: 12px;"></div>
    </div>

    {{-- Multi-Vantage Summary Strip (shows all locations that have probed this device) --}}
    <div class="mtr-vantage-strip" id="mtr-vantage-strip" style="display: none;"></div>

    {{-- KPI Summary --}}
    <div class="mtr-kpis" id="mtr-kpis" style="display: none;">
        <div class="mtr-kpi">
            <div class="mtr-kpi-label">End-to-End Loss</div>
            <div class="mtr-kpi-val" id="kpi-loss">—</div>
        </div>
        <div class="mtr-kpi">
            <div class="mtr-kpi-label">Target Avg RTT</div>
            <div class="mtr-kpi-val" id="kpi-avg">—</div>
        </div>
        <div class="mtr-kpi" title="Standard deviation of RTT measurements reported by MTR (latency variability — distinct from application-level inter-packet arrival jitter)">
            <div class="mtr-kpi-label">RTT Variability (StDev)</div>
            <div class="mtr-kpi-val" id="kpi-jitter">—</div>
        </div>
        <div class="mtr-kpi">
            <div class="mtr-kpi-label">Path Hops (Internal / ISP)</div>
            <div class="mtr-kpi-val" id="kpi-hops">—</div>
        </div>
    </div>

    {{-- Visual Hop Path Card + Interactive Hop Inspector --}}
    <div class="mtr-path-card" id="mtr-path-card" style="display: none;">
        <div class="mtr-path-head">
            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                <strong style="font-size: 13px;">Hop-by-Hop Path &amp; Latency Delta</strong>
                <span id="mtr-status-pill" class="mtr-badge mtr-badge-ok"></span>
                <span id="mtr-corr-pill" class="mtr-badge mtr-badge-private" style="display: none;"></span>
            </div>
            <div class="mtr-legend">
                <span><span class="mtr-dot" style="background: #337ab7;"></span>LibreNMS Device</span>
                <span><span class="mtr-dot" style="background: #5bc0de;"></span>Internal / Private</span>
                <span><span class="mtr-dot" style="background: #f0ad4e;"></span>ISP / Transit</span>
                <span><span class="mtr-dot" style="background: #d9534f;"></span>Loss / Spike</span>
            </div>
        </div>
        <div class="mtr-path-strip" id="mtr-path-strip"></div>
        <div class="mtr-inspector" id="mtr-hop-inspector" style="display: none;"></div>
    </div>

    {{-- MTR Graphs: Per-Hop Range Whiskers + Historical RTT & Loss Trend --}}
    <div class="mtr-charts-grid" id="mtr-charts-grid" style="display: none;">
        <div class="mtr-chart-card">
            <div class="mtr-chart-head">
                <strong><i class="fa fa-sliders"></i> Per-Hop Latency Range (Best — ● Avg — Worst)</strong>
                <small style="opacity: 0.7;">Click a hop to inspect</small>
            </div>
            <div id="mtr-hop-chart"></div>
        </div>
        <div class="mtr-chart-card">
            <div class="mtr-chart-head">
                <strong><i class="fa fa-area-chart"></i> Adaptive Latency Baseline &amp; Packet Loss Trend</strong>
                <small style="opacity: 0.7;">Observed RTT vs. Rolling Median + MAD Band</small>
            </div>
            <div id="mtr-history-chart"></div>
            <div id="mtr-adaptive-anomalies" style="margin-top: 6px; font-size: 11.5px; display: none;"></div>
        </div>
    </div>

    {{-- Advanced Analytics: Combined Multi-Vantage Topology + Hop x Time Heatmap --}}
    <div class="mtr-charts-grid" id="mtr-analytics-grid" style="display: none;">
        <div class="mtr-chart-card" id="mtr-topo-card" style="display: none;">
            <div class="mtr-chart-head">
                <strong><i class="fa fa-share-alt"></i> Combined Multi-Vantage Path Topology</strong>
                <small style="opacity: 0.7;">Shared hops merged across all pollers</small>
            </div>
            <div id="mtr-topo-chart" style="overflow-x: auto;"></div>
        </div>
        <div class="mtr-chart-card" id="mtr-heatmap-card" style="display: none;">
            <div class="mtr-chart-head">
                <strong><i class="fa fa-th"></i> Hop × Time Latency &amp; Loss Heatmap</strong>
                <div style="display: flex; gap: 6px; align-items: center;">
                    <span id="mtr-ecmp-badge" class="mtr-badge mtr-badge-private" style="font-size: 10px; display: none;"></span>
                    <span id="mtr-path-changes-badge" class="mtr-badge mtr-badge-ok" style="font-size: 10px;">0 path changes</span>
                </div>
            </div>
            <div id="mtr-heatmap-chart" style="overflow-x: auto;"></div>
        </div>
    </div>

    {{-- Path Change History (Route-Flip Timeline) --}}
    <div class="panel panel-default" id="mtr-path-history-panel" style="display: none;">
        <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
            <span><strong><i class="fa fa-exchange"></i> Path Change History (Route-Flip Timeline)</strong></span>
            <small style="opacity: 0.75;">Detected BGP / ISP hop transitions for this location</small>
        </div>
        <div class="table-responsive">
            <table class="table table-condensed table-hover" style="margin-bottom: 0; font-size: 12px;">
                <thead>
                    <tr>
                        <th>Detected (UTC)</th>
                        <th>Location</th>
                        <th>Hop Transition(s)</th>
                        <th class="text-right">RTT Impact</th>
                        <th class="text-right">Action</th>
                    </tr>
                </thead>
                <tbody id="mtr-path-history-body"></tbody>
            </table>
        </div>
    </div>

    {{-- Detailed MTR Table --}}
    <div class="panel panel-default" id="mtr-result-panel" style="display: none;">
        <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
            <span><strong><i class="fa fa-random"></i> Hop-by-Hop Report</strong> <small id="mtr-meta-label" style="opacity: 0.75; margin-left: 6px;"></small></span>
            <div id="mtr-export-links" style="display: none;">
                <button type="button" id="mtr-copy-note" class="btn btn-xs btn-default" title="Copy formatted plain-text work note for ServiceNow / Teams"><i class="fa fa-clipboard"></i> Copy Work Note</button>
                <button type="button" id="mtr-export-png" class="btn btn-xs btn-default" title="Download high-resolution PNG report"><i class="fa fa-image"></i> PNG</button>
                <button type="button" id="mtr-export-pdf" class="btn btn-xs btn-default" title="Print or Save as PDF report"><i class="fa fa-file-pdf-o"></i> PDF</button>
                <a id="mtr-export-csv" href="#" class="btn btn-xs btn-default"><i class="fa fa-download"></i> CSV</a>
                <a id="mtr-export-json" href="#" class="btn btn-xs btn-default"><i class="fa fa-code"></i> JSON</a>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                <thead>
                    <tr>
                        <th>#</th>
                        <th>Host / IP</th>
                        <th>Enrichment</th>
                        <th class="text-right">Loss %</th>
                        <th class="text-right">Snt</th>
                        <th class="text-right">Last</th>
                        <th class="text-right">Avg</th>
                        <th class="text-right">Best</th>
                        <th class="text-right">Wrst</th>
                        <th class="text-right">StDev</th>
                        <th style="width: 115px;">Latency</th>
                    </tr>
                </thead>
                <tbody id="mtr-table-body"></tbody>
            </table>
        </div>
    </div>

    {{-- Snapshots & Diff Panel --}}
    <div class="panel panel-default">
        <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
            <span><strong><i class="fa fa-history"></i> Saved &amp; Alert-Triggered Snapshots</strong></span>
            <div style="display: flex; gap: 6px; align-items: center; flex-wrap: wrap;">
                <select id="mtr-diff-base" class="form-control input-sm" style="width: 175px; display: inline-block;">
                    <option value="">Base snapshot...</option>
                </select>
                <select id="mtr-diff-compare" class="form-control input-sm" style="width: 175px; display: inline-block;">
                    <option value="">Compare snapshot...</option>
                </select>
                <button type="button" id="mtr-diff-btn" class="btn btn-xs btn-default"><i class="fa fa-exchange"></i> Compare</button>
            </div>
        </div>
        <div id="mtr-diff-output" style="display: none; padding: 10px; border-bottom: 1px solid rgba(128,128,128,0.2);"></div>
        <div class="table-responsive mtr-snap-list">
            <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Captured (UTC)</th>
                        <th>Trigger</th>
                        <th>Target / Vantage</th>
                        <th>Status</th>
                        <th class="text-right">Loss %</th>
                        <th class="text-right">Avg RTT</th>
                        <th class="text-right">Actions</th>
                    </tr>
                </thead>
                <tbody id="mtr-snapshots-body"></tbody>
            </table>
        </div>
    </div>
</div>

<script>
(function () {
    const app = document.getElementById('mtr-device-app');
    if (!app) return;

    const runUrl = app.dataset.runUrl;
    const vantagesUrl = app.dataset.vantagesUrl;
    const snapshotsUrl = app.dataset.snapshotsUrl;
    const analyticsUrl = app.dataset.analyticsUrl;
    const compareUrl = app.dataset.compareUrl;
    const csrf = app.dataset.csrf;
    const initialSnap = @json($latestSnapshot);
    let currentSnapshots = @json($snapshots);
    let currentVantageSummaries = @json($vantageSummaries ?? []);
    let currentTrace = null;
    let currentSnapshotId = null;
    let selectedHopIdx = 0;
    let currentEcmpByHop = {};

    const protoEl = document.getElementById('mtr-protocol');
    const portWrap = document.getElementById('mtr-port-wrap');
    protoEl.addEventListener('change', () => {
        portWrap.style.display = protoEl.value === 'tcp' ? '' : 'none';
    });

    document.querySelectorAll('.mtr-pill[data-target]').forEach(btn => {
        btn.addEventListener('click', () => {
            document.querySelectorAll('.mtr-pill').forEach(b => b.classList.remove('active'));
            btn.classList.add('active');
            document.getElementById('mtr-target').value = btn.dataset.target;
        });
    });

    function esc(str) {
        return String(str ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
    }

    function hopColor(h) {
        const isLoss = h.loss_classification === 'loss_origin' || h.loss_classification === 'loss_propagated' || h.loss_classification === 'target_unreachable';
        if (isLoss) return '#d9534f';
        if (h.is_timeout) return '#777';
        if (h.kind === 'internal') return '#337ab7';
        if (h.kind === 'private') return '#5bc0de';
        return '#f0ad4e';
    }

    function selectHop(idx) {
        if (!currentTrace || !Array.isArray(currentTrace.hops) || !currentTrace.hops[idx]) return;
        selectedHopIdx = idx;
        renderPathAndInspector();
        renderHopRangeChart();
        renderTable();
    }

    function renderHopRangeChart() {
        const wrap = document.getElementById('mtr-hop-chart');
        if (!wrap || !currentTrace || !Array.isArray(currentTrace.hops)) return;
        const hops = currentTrace.hops;
        const maxMs = Math.max(...hops.map(h => Number(h.wrst || h.avg || 0)), 5) * 1.08;
        const W = 520, padL = 110, padR = 46, padT = 10, padB = 22, rowH = 26;
        const H = Math.max(120, padT + hops.length * rowH + padB);
        const plotW = W - padL - padR;

        let svg = '<svg class="mtr-chart-svg" viewBox="0 0 ' + W + ' ' + H + '">';
        // Vertical grid lines
        [0, 0.25, 0.5, 0.75, 1].forEach(frac => {
            const x = padL + plotW * frac;
            const val = (maxMs * frac).toFixed(maxMs >= 20 ? 0 : 1);
            svg += '<line x1="' + x.toFixed(1) + '" y1="' + padT + '" x2="' + x.toFixed(1) + '" y2="' + (H - padB) + '" stroke="rgba(128,128,128,0.2)" stroke-dasharray="2,3" />';
            svg += '<text x="' + x.toFixed(1) + '" y="' + (H - 6) + '" text-anchor="middle" font-size="10" fill="currentColor" opacity="0.65" font-family="monospace">' + val + 'ms</text>';
        });

        hops.forEach((h, i) => {
            const y = padT + i * rowH + rowH / 2;
            const col = hopColor(h);
            const isSel = i === selectedHopIdx;
            const label = '#' + h.hop + ' ' + String(h.host || '???').slice(0, 13);

            svg += '<g class="mtr-svg-hop" data-hop-idx="' + i + '" style="cursor:pointer;">';
            svg += '<title>Hop #' + esc(h.hop) + ' ' + esc(h.host) + ' — Best: ' + Number(h.best || 0).toFixed(1) + 'ms | Avg: ' + Number(h.avg || 0).toFixed(1) + 'ms | Worst: ' + Number(h.wrst || 0).toFixed(1) + 'ms | StDev: ' + Number(h.stdev || 0).toFixed(1) + 'ms | Loss: ' + Number(h.loss || 0).toFixed(1) + '%</title>';
            if (isSel) {
                svg += '<rect x="0" y="' + (y - rowH / 2 + 1) + '" width="' + W + '" height="' + (rowH - 2) + '" rx="3" fill="rgba(51,122,183,0.12)" />';
            }
            svg += '<text x="' + (padL - 8) + '" y="' + (y + 3.5) + '" text-anchor="end" font-size="10.5" fill="currentColor" opacity="' + (isSel ? '1' : '0.82') + '" font-family="monospace" font-weight="' + (isSel ? '700' : '400') + '">' + esc(label) + '</text>';

            if (!h.is_timeout && Number(h.wrst || h.avg || 0) > 0) {
                const xBest = padL + (Number(h.best || 0) / maxMs) * plotW;
                const xAvg = padL + (Number(h.avg || 0) / maxMs) * plotW;
                const xWrst = padL + (Number(h.wrst || 0) / maxMs) * plotW;

                // Range line (Best -> Worst)
                svg += '<line x1="' + xBest.toFixed(1) + '" y1="' + y + '" x2="' + xWrst.toFixed(1) + '" y2="' + y + '" stroke="' + col + '" stroke-width="3" stroke-linecap="round" opacity="0.5" />';
                // End caps
                svg += '<line x1="' + xBest.toFixed(1) + '" y1="' + (y - 4) + '" x2="' + xBest.toFixed(1) + '" y2="' + (y + 4) + '" stroke="' + col + '" stroke-width="1.5" />';
                svg += '<line x1="' + xWrst.toFixed(1) + '" y1="' + (y - 4) + '" x2="' + xWrst.toFixed(1) + '" y2="' + (y + 4) + '" stroke="' + col + '" stroke-width="1.5" />';
                // Avg dot
                svg += '<circle cx="' + xAvg.toFixed(1) + '" cy="' + y + '" r="' + (isSel ? '5' : '4') + '" fill="' + col + '" stroke="#fff" stroke-width="1" />';
                svg += '<text x="' + (W - 4) + '" y="' + (y + 3.5) + '" text-anchor="end" font-size="10" fill="currentColor" opacity="0.75" font-family="monospace">' + Number(h.avg || 0).toFixed(1) + '</text>';
            } else {
                svg += '<text x="' + (padL + 6) + '" y="' + (y + 3.5) + '" font-size="10" fill="currentColor" opacity="0.5" font-family="monospace">timeout</text>';
            }
            svg += '</g>';
        });
        svg += '</svg>';
        wrap.innerHTML = svg;
        wrap.querySelectorAll('.mtr-svg-hop[data-hop-idx]').forEach(el => {
            el.addEventListener('click', () => selectHop(Number(el.dataset.hopIdx)));
        });
    }

    function renderVantageStrip() {
        const strip = document.getElementById('mtr-vantage-strip');
        if (!strip) return;
        if (!currentVantageSummaries || currentVantageSummaries.length < 2) {
            strip.style.display = 'none';
            return;
        }
        strip.style.display = 'grid';
        const activeVid = currentTrace ? (currentTrace.vantage_id || 'local') : '';
        strip.innerHTML = currentVantageSummaries.map(s => {
            const st = String(s.status || 'healthy').toLowerCase();
            const cls = 'mtr-vcard ' + (st === 'healthy' ? 'mtr-vcard-ok' : (st === 'warning' ? 'mtr-vcard-warn' : 'mtr-vcard-bad')) + (s.vantage_id === activeVid ? ' active' : '');
            const badgeCls = st === 'healthy' ? 'mtr-badge-ok' : (st === 'warning' ? 'mtr-badge-warn' : 'mtr-badge-err');
            return '<button type="button" class="' + cls + '" data-snap-id="' + esc(s.id) + '">' +
                '<div style="display:flex;justify-content:space-between;align-items:center;gap:6px;margin-bottom:4px;">' +
                '<strong style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">' + esc(s.vantage_name || s.vantage_id) + '</strong>' +
                '<span class="mtr-badge ' + badgeCls + '" style="font-size:10px;">' + esc(st.toUpperCase()) + '</span></div>' +
                '<div class="mtr-mono" style="display:flex;justify-content:space-between;">' +
                '<span style="' + (Number(s.end_to_end_loss || 0) > 0 ? 'color:#d9534f;font-weight:700;' : 'color:#5cb85c;') + '">' + Number(s.end_to_end_loss || 0).toFixed(1) + '% loss</span>' +
                '<strong>' + Number(s.avg_rtt || 0).toFixed(1) + ' ms</strong></div>' +
                '<div style="font-size:10px;opacity:0.65;margin-top:2px;">' + esc(String(s.created_at || '').slice(0, 16).replace('T', ' ')) + ' UTC</div>' +
                '</button>';
        }).join('');

        strip.querySelectorAll('.mtr-vcard[data-snap-id]').forEach(btn => {
            btn.addEventListener('click', async () => {
                const res = await fetch(snapshotsUrl + '/' + btn.dataset.snapId, { headers: { 'Accept': 'application/json' } });
                const data = await res.json();
                if (data.ok && data.snapshot) {
                    renderTrace(data.snapshot.payload, data.snapshot.id);
                }
            });
        });
    }

    function renderHistoryChart() {
        const wrap = document.getElementById('mtr-history-chart');
        if (!wrap) return;
        const activeVid = currentTrace ? (currentTrace.vantage_id || 'local') : null;
        const filtered = activeVid
            ? (currentSnapshots || []).filter(s => (s.vantage_id || 'local') === activeVid)
            : (currentSnapshots || []);
        const pts = filtered.slice(0, 30).reverse();
        if (!pts.length) {
            wrap.innerHTML = '<div style="padding:28px;text-align:center;opacity:0.65;font-size:12px;">No snapshots yet.</div>';
            return;
        }

        const W = 520, H = 185, padL = 44, padR = 16, padT = 16, padB = 34;
        const plotW = W - padL - padR;
        const plotH = H - padT - padB;

        // Compute rolling median & MAD adaptive expected band client-side across pts
        const medianOf = (arr) => {
            if (!arr.length) return 0;
            const s = arr.slice().sort((a, b) => a - b);
            const m = Math.floor(s.length / 2);
            return s.length % 2 ? s[m] : (s[m - 1] + s[m]) / 2;
        };
        const rollWin = [];
        const adaptive = pts.map(p => {
            const obs = Number(p.avg_rtt || 0);
            const loss = Number(p.end_to_end_loss || 0);
            let exp = obs, bLow = Math.max(0, obs * 0.8), bHigh = Math.max(obs + 8, obs * 1.3);
            if (rollWin.length) {
                exp = medianOf(rollWin);
                const mad = medianOf(rollWin.map(v => Math.abs(v - exp)));
                const sigma = Math.max(1, 1.4826 * mad);
                bLow = Math.max(0, exp - Math.max(3, 2.5 * sigma));
                bHigh = Math.max(exp + Math.max(8, 3 * sigma), exp * 1.3);
            }
            const isAnom = (rollWin.length >= 3 && obs > bHigh) || loss >= 1;
            if (loss <= 0 && obs > 0 && (rollWin.length < 3 || obs <= bHigh * 1.5)) {
                rollWin.push(obs);
                if (rollWin.length > 10) rollWin.shift();
            }
            return { exp, bLow, bHigh, isAnom };
        });

        const maxRtt = Math.max(
            ...pts.map((p, i) => Math.max(Number(p.worst_rtt || 0), Number(p.avg_rtt || 0), adaptive[i].bHigh)),
            10
        ) * 1.12;

        const xAt = (i) => pts.length === 1 ? (padL + plotW / 2) : (padL + (i / (pts.length - 1)) * plotW);
        const yAt = (ms) => padT + plotH * (1 - Math.min(1, Number(ms || 0) / maxRtt));

        let svg = '<svg class="mtr-chart-svg" viewBox="0 0 ' + W + ' ' + H + '">';
        // Horizontal grid
        [0, 0.5, 1].forEach(frac => {
            const y = padT + plotH * (1 - frac);
            const val = (maxRtt * frac).toFixed(maxRtt >= 20 ? 0 : 1);
            svg += '<line x1="' + padL + '" y1="' + y.toFixed(1) + '" x2="' + (W - padR) + '" y2="' + y.toFixed(1) + '" stroke="rgba(128,128,128,0.2)" stroke-dasharray="2,3" />';
            svg += '<text x="' + (padL - 6) + '" y="' + (y + 3.5).toFixed(1) + '" text-anchor="end" font-size="10" fill="currentColor" opacity="0.65" font-family="monospace">' + val + 'ms</text>';
        });

        // Loss bars (red bars at bottom proportional to loss %)
        pts.forEach((p, i) => {
            const loss = Number(p.end_to_end_loss || 0);
            if (loss > 0) {
                const bh = Math.max(4, (Math.min(100, loss) / 100) * plotH * 0.5);
                const x = xAt(i);
                svg += '<rect x="' + (x - 4).toFixed(1) + '" y="' + (padT + plotH - bh).toFixed(1) + '" width="8" height="' + bh.toFixed(1) + '" fill="rgba(217,83,79,0.55)" rx="1" />';
            }
        });

        if (pts.length >= 2) {
            // Shaded Adaptive Baseline Expected Band (MAD / P95 normal envelope)
            let bandPoly = adaptive.map((a, i) => xAt(i).toFixed(1) + ',' + yAt(a.bHigh).toFixed(1)).join(' ');
            bandPoly += ' ' + adaptive.slice().reverse().map((a, ri) => xAt(pts.length - 1 - ri).toFixed(1) + ',' + yAt(a.bLow).toFixed(1)).join(' ');
            svg += '<polygon points="' + bandPoly + '" fill="rgba(92,184,92,0.14)" />';

            // Expected RTT (Rolling Median) green line
            const expPts = adaptive.map((a, i) => xAt(i).toFixed(1) + ',' + yAt(a.exp).toFixed(1)).join(' ');
            svg += '<polyline fill="none" stroke="#5cb85c" stroke-width="1.6" stroke-dasharray="4,2" points="' + expPts + '" />';

            // Observed Avg RTT solid blue line
            const avgPts = pts.map((p, i) => xAt(i).toFixed(1) + ',' + yAt(p.avg_rtt).toFixed(1)).join(' ');
            svg += '<polyline fill="none" stroke="#337ab7" stroke-width="2" points="' + avgPts + '" />';
        }

        // Clickable points
        pts.forEach((p, i) => {
            const x = xAt(i), y = yAt(p.avg_rtt);
            const active = currentSnapshotId && Number(currentSnapshotId) === Number(p.id);
            const col = Number(p.end_to_end_loss || 0) > 0 ? '#d9534f' : (adaptive[i].isAnom ? '#f0ad4e' : (Number(p.is_baseline) === 1 ? '#5cb85c' : '#337ab7'));
            svg += '<circle class="mtr-hist-pt" data-snap-id="' + esc(p.id) + '" cx="' + x.toFixed(1) + '" cy="' + y.toFixed(1) + '" r="' + (active ? '5.5' : '3.8') + '" fill="' + col + '" stroke="' + (active ? '#fff' : 'none') + '" stroke-width="1.5" style="cursor:pointer;">' +
                '<title>#' + esc(p.id) + ' (' + esc(String(p.created_at || '').slice(0, 16)) + ') — Observed: ' + Number(p.avg_rtt || 0).toFixed(1) + 'ms | Expected: ' + adaptive[i].exp.toFixed(1) + 'ms (band ' + adaptive[i].bLow.toFixed(1) + '–' + adaptive[i].bHigh.toFixed(1) + 'ms) | Loss: ' + Number(p.end_to_end_loss || 0).toFixed(1) + '%</title></circle>';
        });

        // X axis first & last timestamps + legend
        svg += '<text x="' + padL + '" y="' + (H - 18) + '" font-size="10" fill="currentColor" opacity="0.65" font-family="monospace">' + esc(String(pts[0].created_at || '').slice(5, 16).replace('T', ' ')) + '</text>';
        if (pts.length > 1) {
            svg += '<text x="' + (W - padR) + '" y="' + (H - 18) + '" text-anchor="end" font-size="10" fill="currentColor" opacity="0.65" font-family="monospace">' + esc(String(pts[pts.length - 1].created_at || '').slice(5, 16).replace('T', ' ')) + '</text>';
        }
        svg += '<circle cx="' + (padL + 4) + '" cy="' + (H - 5) + '" r="3" fill="#337ab7" /><text x="' + (padL + 11) + '" y="' + (H - 2) + '" font-size="9.5" fill="currentColor" opacity="0.75">Observed RTT</text>';
        svg += '<circle cx="' + (padL + 98) + '" cy="' + (H - 5) + '" r="3" fill="#5cb85c" /><text x="' + (padL + 105) + '" y="' + (H - 2) + '" font-size="9.5" fill="currentColor" opacity="0.75">Expected RTT (Rolling Median + MAD Band)</text>';
        svg += '</svg>';

        wrap.innerHTML = svg + (pts.length < 2 ? '<div style="font-size:11px;opacity:0.65;text-align:center;margin-top:2px;">Run more traces or enable Scheduled Captures to build the adaptive baseline.</div>' : '');

        // Render adaptive baseline anomalies for current trace if detected
        const anomWrap = document.getElementById('mtr-adaptive-anomalies');
        if (anomWrap) {
            const ab = currentTrace && currentTrace.adaptive_baseline ? currentTrace.adaptive_baseline : null;
            if (ab && Array.isArray(ab.anomalies) && ab.anomalies.length > 0) {
                anomWrap.style.display = 'block';
                anomWrap.innerHTML = ab.anomalies.map(a =>
                    '<div style="padding:4px 8px;margin-top:4px;border-radius:4px;border-left:3px solid ' + (a.severity === 'critical' ? '#d9534f' : '#f0ad4e') + ';background:rgba(240,173,78,0.10);">' +
                    '<strong>' + esc(a.title || 'Anomaly') + ':</strong> ' + esc(a.detail || '') + '</div>'
                ).join('');
            } else if (ab && ab.expected_rtt_ms !== null && ab.expected_rtt_ms !== undefined) {
                anomWrap.style.display = 'block';
                anomWrap.innerHTML = '<div style="opacity:0.75;">Adaptive baseline (' + esc(ab.samples || 0) + ' samples' + (ab.time_of_day_active ? ', time-of-day' : '') + '): Expected <strong>' + Number(ab.expected_rtt_ms).toFixed(1) + ' ms</strong> · MAD ' + Number(ab.mad_ms || 0).toFixed(1) + ' ms · P95 ' + Number(ab.p95_rtt_ms || 0).toFixed(1) + ' ms · P99 ' + Number(ab.p99_rtt_ms || 0).toFixed(1) + ' ms</div>';
            } else {
                anomWrap.style.display = 'none';
            }
        }
        wrap.querySelectorAll('.mtr-hist-pt[data-snap-id]').forEach(el => {
            el.addEventListener('click', async () => {
                const res = await fetch(snapshotsUrl + '/' + el.dataset.snapId, { headers: { 'Accept': 'application/json' } });
                const data = await res.json();
                if (data.ok && data.snapshot) {
                    renderTrace(data.snapshot.payload, data.snapshot.id);
                }
            });
        });
    }

    function renderPathAndInspector() {
        if (!currentTrace || !Array.isArray(currentTrace.hops)) return;
        const hops = currentTrace.hops;
        const strip = document.getElementById('mtr-path-strip');
        strip.innerHTML = hops.map((h, i) => {
            const isLoss = h.loss_classification === 'loss_origin' || h.loss_classification === 'loss_propagated' || h.loss_classification === 'target_unreachable';
            const cls = [
                'mtr-node',
                isLoss ? 'mtr-node-loss' : '',
                h.is_timeout ? 'mtr-node-timeout' : '',
                i === selectedHopIdx ? 'selected' : ''
            ].join(' ');
            const dot = hopColor(h);
            return '<button type="button" class="' + cls + '" data-hop-idx="' + i + '">' +
                '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:3px;">' +
                '<strong class="mtr-mono">#' + esc(h.hop) + '</strong>' +
                '<span class="mtr-dot" style="margin:0;background:' + dot + ';"></span>' +
                '</div>' +
                '<div class="mtr-mono" style="font-weight:600;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="' + esc(h.host) + '">' + esc(h.host) + '</div>' +
                '<div class="mtr-mono" style="opacity:0.75;margin-top:2px;">+' + Number(h.delta_ms || 0).toFixed(1) + ' ms</div>' +
                '<div class="mtr-mono" style="margin-top:2px;' + (isLoss ? 'color:#d9534f;font-weight:700;' : 'opacity:0.85;') + '">' +
                (Number(h.loss || 0) > 0 ? (Number(h.loss).toFixed(1) + '% loss') : (Number(h.avg || 0).toFixed(1) + ' ms avg')) +
                '</div></button>';
        }).join('');

        strip.querySelectorAll('.mtr-node[data-hop-idx]').forEach(el => {
            el.addEventListener('click', () => selectHop(Number(el.dataset.hopIdx)));
        });

        // Inspector bar for selected hop
        const sel = hops[selectedHopIdx] || hops[0];
        const insp = document.getElementById('mtr-hop-inspector');
        if (!sel) { insp.style.display = 'none'; return; }
        insp.style.display = 'flex';

        let extra = 'Best ' + Number(sel.best || 0).toFixed(1) + ' ms · Avg ' + Number(sel.avg || 0).toFixed(1) + ' ms · Worst ' + Number(sel.wrst || 0).toFixed(1) + ' ms · Jitter ' + Number(sel.stdev || 0).toFixed(1) + ' ms';
        if (sel.loss_classification === 'loss_origin') {
            extra = 'ANOMALY ORIGIN: ' + Number(sel.loss).toFixed(1) + '% packet loss starts here and propagates downstream · ' + extra;
        } else if (sel.loss_classification === 'rate_limited') {
            extra = 'Intermediate ICMP TTL-exceeded rate limiting (downstream hops unaffected) · ' + extra;
        }

        let actionBtns = '<span class="mtr-badge mtr-badge-' + esc(sel.kind || 'isp') + '">' + esc(sel.owner_label || '') + '</span>';
        if (sel.ip && sel.ip !== '???') {
            actionBtns += ' <a href="/plugin/mtr/hops/show?ip=' + encodeURIComponent(sel.ip) + '" class="btn btn-xs btn-default" title="Open in Global Hop Explorer"><i class="fa fa-share-alt"></i> Hop Explorer</a>';
        }
        if (sel.device_id) {
            actionBtns += ' <a href="/device/' + esc(sel.device_id) + '" class="btn btn-xs btn-default">Open Device</a>' +
                          ' <a href="/device/' + esc(sel.device_id) + '/mtr" class="btn btn-xs btn-default">MTR Tab</a>';
        }

        let corrHtml = '';
        if (sel.librenms_metrics && typeof sel.librenms_metrics === 'object') {
            const lm = sel.librenms_metrics;
            const iface = lm.interface || null;
            const diag = lm.diagnosis || {};
            const mapConf = lm.mapping_confidence || 'device_only';
            const mapTag = mapConf === 'confirmed'
                ? '<span class="label label-success" style="font-size:10px;">Confirmed Interface Mapping</span>'
                : (mapConf === 'inferred'
                    ? '<span class="label label-warning" style="font-size:10px;">Inferred Interface Mapping</span>'
                    : '<span class="label label-default" style="font-size:10px;">Device-Level Only</span>');
            const chips = [];
            if (iface) {
                chips.push('<strong>' + esc(iface.ifName || '') + '</strong>' + (iface.speed_human ? ' (' + esc(iface.speed_human) + ')' : ''));
                chips.push('Util: <strong>' + Number(iface.max_util_pct || 0).toFixed(1) + '%</strong>');
                chips.push('Err: ' + (iface.in_errors_delta || 0) + '/' + (iface.out_errors_delta || 0) + (iface.crc_errors ? ' (CRC ' + iface.crc_errors + ')' : ''));
                chips.push('Discards: ' + (iface.in_discards_delta || 0) + '/' + (iface.out_discards_delta || 0));
            }
            if (lm.optical) {
                chips.push('Optical RX/TX: ' + (lm.optical.rx_dbm ?? 'n/a') + '/' + (lm.optical.tx_dbm ?? 'n/a') + ' dBm');
            }
            if (lm.cpu_pct !== null && lm.cpu_pct !== undefined) {
                chips.push('CPU: ' + Number(lm.cpu_pct).toFixed(1) + '%');
            }
            if (lm.uptime_human) {
                chips.push('Uptime: ' + esc(lm.uptime_human));
            }
            if (lm.bgp) {
                chips.push('BGP: ' + (lm.bgp.established || 0) + '/' + (lm.bgp.total || 0) + ' up');
            }
            if (Array.isArray(lm.active_alerts) && lm.active_alerts.length > 0) {
                chips.push('<span class="text-danger"><strong>' + lm.active_alerts.length + ' active alert(s)</strong></span>');
            }
            corrHtml = '<div style="width:100%;margin-top:8px;padding-top:8px;border-top:1px solid rgba(128,128,128,0.22);">' +
                '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;margin-bottom:4px;">' +
                '<strong><i class="fa fa-stethoscope"></i> Correlated LibreNMS Telemetry:</strong> ' + mapTag +
                ' <span style="opacity:0.85;">' + chips.join(' · ') + '</span></div>' +
                (diag.narrative ? '<div style="font-size:11.5px;opacity:0.9;"><strong>' + esc(diag.suspected_cause || 'Diagnosis') + ':</strong> ' + esc(diag.narrative) + '</div>' : '') +
                '</div>';
        }

        insp.innerHTML = '<div><strong>Hop #' + esc(sel.hop) + ':</strong> <span class="mtr-mono">' + esc(sel.host) + '</span>' +
            (sel.ip && sel.ip !== sel.host ? ' <span class="mtr-mono" style="opacity:0.7;">(' + esc(sel.ip) + ')</span>' : '') +
            '<div style="opacity:0.8;margin-top:2px;">' + esc(extra) + '</div></div>' +
            '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">' + actionBtns + '</div>' + corrHtml;
    }

    function renderTable() {
        if (!currentTrace || !Array.isArray(currentTrace.hops)) return;
        const hops = currentTrace.hops;
        const maxAvg = Math.max(...hops.map(h => Number(h.avg || 0)), 10);
        const tbody = document.getElementById('mtr-table-body');
        tbody.innerHTML = hops.map((h, i) => {
            const pct = Math.min(100, (Number(h.avg || 0) / maxAvg) * 100);
            const isRealLoss = h.loss_classification === 'loss_origin' || h.loss_classification === 'loss_propagated';
            const barCol = hopColor(h);
            let ownerHtml = '<span class="mtr-badge mtr-badge-' + esc(h.kind || 'isp') + '">' + esc(h.owner_label || '') + '</span>';
            if (h.device_id) {
                ownerHtml = '<a href="/device/' + esc(h.device_id) + '">' + ownerHtml + '</a>';
            }
            if (h.loss_type === 'mixed_forwarding_and_icmp_loss') {
                ownerHtml += ' <span class="mtr-badge mtr-badge-warn" title="Mixed loss: ~' + Number(h.forwarding_loss_pct || 0).toFixed(1) + '% forwarding loss + ~' + Number(h.icmp_excess_loss_pct || 0).toFixed(1) + '% ICMP control-plane rate-limiting">Mixed (' + Number(h.forwarding_loss_pct || 0).toFixed(0) + '% Fwd + ' + Number(h.icmp_excess_loss_pct || 0).toFixed(0) + '% ICMP)</span>';
            } else if (h.loss_type === 'destination_filtered') {
                ownerHtml += ' <span class="mtr-badge mtr-badge-warn" title="Destination did not reply to probe while penultimate hop responded cleanly (likely ICMP/firewall filtering)">Dest Filtered</span>';
            } else if (h.loss_type === 'incomplete_path') {
                ownerHtml += ' <span class="mtr-badge mtr-badge-warn" title="Trace reached max TTL without reaching requested destination">Incomplete (Max TTL)</span>';
            } else if (h.loss_classification === 'rate_limited') {
                ownerHtml += ' <span class="mtr-badge mtr-badge-rl" title="ICMP TTL-exceeded response loss on intermediate router; downstream hops unaffected">ICMP Response Loss</span>';
            } else if (h.loss_classification === 'loss_origin') {
                ownerHtml += ' <span class="mtr-badge mtr-badge-loss" title="Suspected forwarding-plane loss origin">Suspected Fwd Origin</span>';
            }
            if (h.inconsistent_response) {
                ownerHtml += ' <span class="mtr-badge mtr-badge-rl" title="High jitter or transient spike detected on this hop">Volatile</span>';
            }
            const ecmpInfo = currentEcmpByHop[Number(h.hop)];
            if (ecmpInfo && ecmpInfo.path_count >= 2) {
                ownerHtml += ' <span class="mtr-badge mtr-badge-private" title="ECMP multi-path IPs seen at this hop: ' + esc((ecmpInfo.ips || []).join(', ')) + '">ECMP (' + ecmpInfo.path_count + ' paths)</span>';
            }
            return '<tr data-hop-idx="' + i + '" style="cursor:pointer;" class="' + (i === selectedHopIdx ? 'mtr-row-selected' : '') + '">' +
                '<td class="mtr-mono"><strong>' + esc(h.hop) + '</strong></td>' +
                '<td class="mtr-mono">' + esc(h.host) + (h.ip && h.ip !== h.host ? '<br><small style="opacity:0.7;">' + esc(h.ip) + '</small>' : '') + '</td>' +
                '<td>' + ownerHtml + '</td>' +
                '<td class="text-right mtr-mono" style="' + (isRealLoss ? 'color:#d9534f;font-weight:700;' : '') + '">' + Number(h.loss || 0).toFixed(1) + '%</td>' +
                '<td class="text-right mtr-mono">' + esc(h.snt) + '</td>' +
                '<td class="text-right mtr-mono">' + Number(h.last || 0).toFixed(1) + '</td>' +
                '<td class="text-right mtr-mono"><strong>' + Number(h.avg || 0).toFixed(1) + '</strong></td>' +
                '<td class="text-right mtr-mono">' + Number(h.best || 0).toFixed(1) + '</td>' +
                '<td class="text-right mtr-mono">' + Number(h.wrst || 0).toFixed(1) + '</td>' +
                '<td class="text-right mtr-mono">' + Number(h.stdev || 0).toFixed(1) + '</td>' +
                '<td><div class="mtr-bar-track"><div class="mtr-bar-fill" style="width:' + pct + '%;background:' + barCol + ';"></div></div></td>' +
                '</tr>';
        }).join('');

        tbody.querySelectorAll('tr[data-hop-idx]').forEach(tr => {
            tr.addEventListener('click', (e) => {
                if (e.target.closest('a')) return;
                selectHop(Number(tr.dataset.hopIdx));
            });
        });
    }

    function renderCombinedTopology(vantageTraces) {
        const card = document.getElementById('mtr-topo-card');
        const wrap = document.getElementById('mtr-topo-chart');
        if (!card || !wrap) return;
        if (!Array.isArray(vantageTraces) || vantageTraces.length < 2) {
            card.style.display = 'none';
            return;
        }
        card.style.display = 'block';

        // Assign each node to a column layer (0 = poller source, 1..N = hop index)
        const nodes = new Map();
        const edges = [];
        vantageTraces.forEach((vt, vIdx) => {
            const srcKey = 'src:' + vt.vantage_id;
            const cleanSrc = String(vt.vantage_name || vt.vantage_id).replace(/\s*\(.*$/, '').trim().slice(0, 15) || vt.vantage_id;
            nodes.set(srcKey, {
                key: srcKey, col: 0, label: cleanSrc, sub: 'Poller',
                metric: Number(vt.avg_rtt || 0).toFixed(1) + ' ms avg',
                color: '#337ab7', kind: 'src', order: vIdx,
                avg: Number(vt.avg_rtt || 0), loss: Number(vt.end_to_end_loss || 0)
            });
            let prevKey = srcKey;
            (vt.hops || []).forEach((h, hIdx) => {
                const ip = (h.ip || '').trim();
                const nodeKey = ip ? ('ip:' + ip) : ('to:' + vt.vantage_id + ':' + h.hop);
                const col = hIdx + 1;
                const lastMs = Number(h.last || h.avg || 0);
                const lossPct = Number(h.loss || 0);
                const metricStr = h.is_timeout
                    ? 'timeout'
                    : (lastMs.toFixed(1) + ' ms' + (lossPct > 0 ? (' · ' + lossPct.toFixed(0) + '%') : ''));
                if (!nodes.has(nodeKey)) {
                    nodes.set(nodeKey, {
                        key: nodeKey,
                        col: col,
                        label: (h.device_hostname || h.host || '???').slice(0, 16),
                        sub: ip || 'timeout',
                        metric: metricStr,
                        color: hopColor(h),
                        loss: lossPct,
                        avg: Number(h.avg || 0),
                        last: lastMs,
                        order: vIdx
                    });
                } else {
                    const ex = nodes.get(nodeKey);
                    ex.col = Math.max(ex.col, col);
                    if (lossPct > (ex.loss || 0)) {
                        ex.loss = lossPct;
                        ex.color = '#d9534f';
                        ex.metric = metricStr;
                    } else if (!h.is_timeout && lastMs > 0 && (!ex.last || lastMs > ex.last)) {
                        ex.last = lastMs;
                        ex.metric = metricStr;
                    }
                }
                edges.push({ from: prevKey, to: nodeKey, loss: lossPct, avg: Number(h.avg || 0) });
                prevKey = nodeKey;
            });
        });

        const cols = {};
        let maxCol = 0;
        nodes.forEach(n => {
            maxCol = Math.max(maxCol, n.col);
            if (!cols[n.col]) cols[n.col] = [];
            cols[n.col].push(n);
        });
        const maxRows = Math.max(...Object.values(cols).map(c => c.length), 1);
        const colW = 158, rowH = 66, padX = 16, padY = 18;
        const W = Math.max(480, (maxCol + 1) * colW + padX * 2);
        const H = Math.max(150, maxRows * rowH + padY * 2);

        Object.keys(cols).forEach(cIdx => {
            const list = cols[cIdx];
            const totalH = list.length * rowH;
            const startY = (H - totalH) / 2 + rowH / 2;
            list.forEach((n, rIdx) => {
                n.x = padX + Number(cIdx) * colW + 62;
                n.y = startY + rIdx * rowH;
            });
        });

        let svg = '<svg class="mtr-chart-svg" style="min-width:' + W + 'px;" viewBox="0 0 ' + W + ' ' + H + '">';
        edges.forEach(e => {
            const a = nodes.get(e.from), b = nodes.get(e.to);
            if (!a || !b) return;
            const mx = (a.x + b.x) / 2;
            const stroke = e.loss > 0 ? '#d9534f' : 'rgba(128,128,128,0.45)';
            svg += '<path d="M ' + (a.x + 58) + ' ' + a.y + ' C ' + mx + ' ' + a.y + ', ' + mx + ' ' + b.y + ', ' + (b.x - 58) + ' ' + b.y + '" fill="none" stroke="' + stroke + '" stroke-width="' + (e.loss > 0 ? '2' : '1.4') + '" />';
        });
        nodes.forEach(n => {
            const mCol = (n.loss || 0) > 0 ? '#d9534f' : '#337ab7';
            svg += '<g><title>' + esc(n.label) + ' (' + esc(n.sub) + ')' + (n.last ? (' — Last ' + n.last.toFixed(1) + 'ms, Avg ' + (n.avg || 0).toFixed(1) + 'ms, Loss ' + (n.loss || 0).toFixed(1) + '%') : '') + '</title>';
            svg += '<rect x="' + (n.x - 58) + '" y="' + (n.y - 24) + '" width="116" height="48" rx="5" fill="rgba(128,128,128,0.06)" stroke="' + n.color + '" stroke-width="1.6" />';
            svg += '<text x="' + n.x + '" y="' + (n.y - 8) + '" text-anchor="middle" font-size="10" font-weight="600" fill="currentColor" font-family="monospace">' + esc(n.label) + '</text>';
            svg += '<text x="' + n.x + '" y="' + (n.y + 5) + '" text-anchor="middle" font-size="9" fill="currentColor" opacity="0.68" font-family="monospace">' + esc(n.sub) + '</text>';
            svg += '<text x="' + n.x + '" y="' + (n.y + 18) + '" text-anchor="middle" font-size="9.5" font-weight="700" fill="' + mCol + '" font-family="monospace">' + esc(n.metric || '') + '</text>';
            svg += '</g>';
        });
        svg += '</svg>';
        wrap.innerHTML = svg;
    }

    function renderHopHeatmap(heatmapRuns, pathChanges) {
        const card = document.getElementById('mtr-heatmap-card');
        const wrap = document.getElementById('mtr-heatmap-chart');
        const badge = document.getElementById('mtr-path-changes-badge');
        if (!card || !wrap) return;
        if (!Array.isArray(heatmapRuns) || heatmapRuns.length < 2) {
            card.style.display = 'none';
            return;
        }
        card.style.display = 'block';
        if (badge) {
            badge.textContent = pathChanges + ' path change' + (pathChanges === 1 ? '' : 's');
            badge.className = 'mtr-badge ' + (pathChanges > 0 ? 'mtr-badge-warn' : 'mtr-badge-ok');
        }

        const maxHops = Math.max(...heatmapRuns.map(r => (r.hops || []).length), 1);
        const maxRtt = Math.max(...heatmapRuns.flatMap(r => (r.hops || []).map(h => Number(h.avg || 0))), 20);
        const cellW = 24, cellH = 20, padL = 46, padT = 16, padB = 22;
        const gridW = heatmapRuns.length * cellW;
        const W = Math.max(320, padL + gridW + 14);
        const H = padT + maxHops * cellH + padB;

        let svg = '<svg class="mtr-chart-svg" style="max-width:' + Math.max(W, 460) + 'px;" viewBox="0 0 ' + W + ' ' + H + '">';
        for (let hi = 0; hi < maxHops; hi++) {
            const y = padT + hi * cellH;
            svg += '<text x="' + (padL - 6) + '" y="' + (y + 14) + '" text-anchor="end" font-size="10" fill="currentColor" opacity="0.75" font-family="monospace">#' + (hi + 1) + '</text>';
        }

        heatmapRuns.forEach((run, ci) => {
            const x = padL + ci * cellW;
            if (run.path_changed) {
                svg += '<rect x="' + x + '" y="2" width="' + (cellW - 2) + '" height="8" rx="2" fill="#f0ad4e"><title>Path changed at ' + esc(run.created_at) + '</title></rect>';
            }
            for (let hi = 0; hi < maxHops; hi++) {
                const y = padT + hi * cellH;
                const h = (run.hops || [])[hi];
                let fill = 'rgba(128,128,128,0.12)';
                let tip = 'No hop #' + (hi + 1);
                if (h) {
                    const loss = Number(h.loss || 0);
                    const avg = Number(h.avg || 0);
                    tip = '#' + h.hop + ' ' + h.host + ' · ' + String(run.created_at || '').slice(5, 16) + ' · ' + avg.toFixed(1) + 'ms · ' + loss.toFixed(1) + '% loss';
                    if (h.is_timeout) fill = 'rgba(128,128,128,0.35)';
                    else if (loss >= 5) fill = '#d9534f';
                    else if (loss > 0) fill = '#f0ad4e';
                    else {
                        const ratio = avg / maxRtt;
                        fill = ratio > 0.85 ? '#f0ad4e' : (ratio > 0.55 ? '#5bc0de' : '#5cb85c');
                    }
                }
                svg += '<rect x="' + x + '" y="' + y + '" width="' + (cellW - 2) + '" height="' + (cellH - 2) + '" rx="2" fill="' + fill + '" opacity="0.88"><title>' + esc(tip) + '</title></rect>';
            }
        });

        const firstTs = String(heatmapRuns[0].created_at || '').slice(5, 16).replace('T', ' ');
        const lastTs = String(heatmapRuns[heatmapRuns.length - 1].created_at || '').slice(5, 16).replace('T', ' ');
        if (gridW >= 165) {
            svg += '<text x="' + padL + '" y="' + (H - 5) + '" font-size="9.5" fill="currentColor" opacity="0.65" font-family="monospace">' + esc(firstTs) + '</text>';
            svg += '<text x="' + (padL + gridW - 2) + '" y="' + (H - 5) + '" text-anchor="end" font-size="9.5" fill="currentColor" opacity="0.65" font-family="monospace">' + esc(lastTs) + '</text>';
        } else {
            const rangeLbl = firstTs === lastTs ? firstTs : (firstTs + ' → ' + lastTs.slice(6));
            svg += '<text x="' + padL + '" y="' + (H - 5) + '" font-size="9.5" fill="currentColor" opacity="0.65" font-family="monospace">' + esc(rangeLbl) + '</text>';
        }
        svg += '</svg>';
        wrap.innerHTML = svg;
    }

    async function loadAnalytics() {
        const grid = document.getElementById('mtr-analytics-grid');
        if (!analyticsUrl || !grid) return;
        const vid = currentTrace ? (currentTrace.vantage_id || 'local') : '';
        try {
            const res = await fetch(analyticsUrl + (vid ? ('?vantage=' + encodeURIComponent(vid)) : ''), { headers: { 'Accept': 'application/json' } });
            const data = await res.json();
            if (!data.ok || !data.analytics) return;
            const a = data.analytics;
            currentEcmpByHop = {};
            (a.ecmp_hops || []).forEach(eh => { currentEcmpByHop[Number(eh.hop)] = eh; });
            const ecmpBadge = document.getElementById('mtr-ecmp-badge');
            if (ecmpBadge) {
                if ((a.ecmp_hops || []).length > 0) {
                    ecmpBadge.style.display = 'inline-block';
                    ecmpBadge.textContent = 'ECMP: ' + a.ecmp_hops.length + ' hop' + (a.ecmp_hops.length === 1 ? '' : 's');
                    ecmpBadge.title = a.ecmp_hops.map(e => 'Hop #' + e.hop + ' (' + e.path_count + ' paths: ' + (e.ips || []).join(', ') + ')').join('\n');
                } else {
                    ecmpBadge.style.display = 'none';
                }
            }
            const corrPill = document.getElementById('mtr-corr-pill');
            if (corrPill) {
                const corr = a.multi_vantage_correlation;
                if (corr && corr.summary && corr.classification !== 'single_probe' && corr.classification !== 'all_healthy') {
                    corrPill.style.display = 'inline-block';
                    corrPill.textContent = corr.summary;
                    corrPill.className = 'mtr-badge ' + (corr.classification === 'corroborated_shared_fault' ? 'mtr-badge-err' : 'mtr-badge-warn');
                } else {
                    corrPill.style.display = 'none';
                }
            }
            renderCombinedTopology(a.vantage_traces || []);
            renderHopHeatmap(a.heatmap_runs || [], Number(a.path_changes || 0));
            renderPathChangeHistory(a.path_change_events || []);
            if (currentTrace) renderTable();
            const show = (a.vantage_traces && a.vantage_traces.length >= 2) || (a.heatmap_runs && a.heatmap_runs.length >= 2);
            grid.style.display = show ? 'grid' : 'none';
        } catch (e) {}
    }

    function renderPathChangeHistory(events) {
        const panel = document.getElementById('mtr-path-history-panel');
        const tbody = document.getElementById('mtr-path-history-body');
        if (!panel || !tbody) return;
        if (!Array.isArray(events) || !events.length) {
            panel.style.display = 'none';
            return;
        }
        panel.style.display = 'block';
        tbody.innerHTML = events.map(ev => {
            const hopsHtml = (ev.changed_hops || []).map(ch =>
                '<div><span class="label label-warning" style="font-size:10px;">#' + esc(ch.hop) + '</span> ' +
                '<span class="mtr-mono" style="opacity:0.8;">' + esc(ch.from_host) + '</span> → ' +
                '<strong class="mtr-mono">' + esc(ch.to_host) + '</strong></div>'
            ).join('') || '<span style="opacity:0.7;">Hop sequence changed</span>';
            const rttD = Number(ev.rtt_delta_ms || 0);
            const rttCol = rttD > 10 ? '#d9534f' : (rttD < -5 ? '#5cb85c' : 'inherit');
            let clsTag = '';
            if (ev.classification === 'provider_change' || ev.provider_changed) {
                clsTag = ' <span class="label label-danger" style="font-size:10px;" title="Transit ASN / ISP provider changed">Unexpected Provider Change</span>';
            } else if (ev.is_ecmp_only || ev.classification === 'expected_ecmp') {
                clsTag = ' <span class="label label-info" style="font-size:10px;" title="All changed hops are expected ECMP load-balanced alternatives">Expected ECMP</span>';
            } else {
                clsTag = ' <span class="label label-warning" style="font-size:10px;">Route Change</span>';
            }
            const persTag = ev.persistence === 'persistent'
                ? ' <span class="label label-danger" style="font-size:9.5px;" title="Confirmed across repeated consecutive traces">Persistent</span>'
                : (ev.persistence === 'temporary'
                    ? ' <span class="label label-default" style="font-size:9.5px;" title="Reverted on the following trace">Temporary Flap</span>'
                    : '');
            const asnHtml = (ev.provider_changed && ev.prev_asn_path && ev.curr_asn_path)
                ? '<div style="font-size:11px;margin-bottom:3px;opacity:0.9;"><span class="mtr-mono">' + esc(ev.prev_asn_path) + '</span> → <strong class="mtr-mono" style="color:#d9534f;">' + esc(ev.curr_asn_path) + '</strong></div>'
                : '';
            return '<tr>' +
                '<td class="mtr-mono">' + esc(String(ev.timestamp || '').slice(0, 19)) + '</td>' +
                '<td>' + esc(ev.vantage_name || ev.vantage_id) + clsTag + persTag + '</td>' +
                '<td>' + asnHtml + hopsHtml + '</td>' +
                '<td class="text-right mtr-mono" style="color:' + rttCol + ';font-weight:600;">' + (rttD >= 0 ? '+' : '') + rttD.toFixed(1) + ' ms</td>' +
                '<td class="text-right"><button type="button" class="btn btn-xs btn-default mtr-flip-diff" data-base="' + esc(ev.prev_snapshot_id) + '" data-cmp="' + esc(ev.snapshot_id) + '"><i class="fa fa-exchange"></i> Diff</button></td>' +
                '</tr>';
        }).join('');
        tbody.querySelectorAll('.mtr-flip-diff').forEach(btn => {
            btn.addEventListener('click', () => {
                document.getElementById('mtr-diff-base').value = btn.dataset.base;
                document.getElementById('mtr-diff-compare').value = btn.dataset.cmp;
                document.getElementById('mtr-diff-btn').click();
                document.getElementById('mtr-diff-output')?.scrollIntoView({ behavior: 'smooth', block: 'center' });
            });
        });
    }

    function renderTrace(trace, snapshotId) {
        if (!trace || !Array.isArray(trace.hops)) return;
        currentTrace = trace;
        currentSnapshotId = snapshotId || null;
        const sum = trace.summary || {};

        // Default-select anomaly hop if present, otherwise target hop
        selectedHopIdx = Math.max(0, trace.hops.length - 1);
        if (sum.anomaly_hop) {
            const idx = trace.hops.findIndex(h => Number(h.hop) === Number(sum.anomaly_hop));
            if (idx >= 0) selectedHopIdx = idx;
        }

        document.getElementById('mtr-error-box').style.display = 'none';
        document.getElementById('mtr-kpis').style.display = 'grid';
        document.getElementById('mtr-path-card').style.display = 'block';
        document.getElementById('mtr-charts-grid').style.display = 'grid';
        document.getElementById('mtr-result-panel').style.display = 'block';

        const pill = document.getElementById('mtr-status-pill');
        pill.textContent = (sum.status || 'healthy').toUpperCase() + ' · ' + (sum.anomaly_reason || '');
        pill.className = 'mtr-badge ' + (sum.status === 'healthy' ? 'mtr-badge-ok' : (sum.status === 'warning' ? 'mtr-badge-warn' : 'mtr-badge-err'));

        const lossVal = Number(sum.end_to_end_loss || 0);
        const kpiLoss = document.getElementById('kpi-loss');
        kpiLoss.textContent = lossVal.toFixed(1) + '%';
        kpiLoss.style.color = lossVal > 0 ? '#d9534f' : '#5cb85c';

        const avgVal = Number(sum.avg_rtt || 0);
        const kpiAvg = document.getElementById('kpi-avg');
        kpiAvg.textContent = avgVal.toFixed(1) + ' ms';
        kpiAvg.style.color = avgVal > 100 ? '#f0ad4e' : '';

        const jitVal = Number(sum.jitter || 0);
        const kpiJit = document.getElementById('kpi-jitter');
        kpiJit.textContent = jitVal.toFixed(1) + ' ms';
        kpiJit.style.color = jitVal > 10 ? '#f0ad4e' : '';

        document.getElementById('kpi-hops').textContent = (sum.hop_count || trace.hops.length) + ' (' + (trace.internal_count || 0) + ' Int / ' + (trace.isp_count || 0) + ' ISP)';
        const dscpPart = Number(trace.tos || 0) > 0 ? (' · ' + (trace.dscp_label || ('ToS ' + trace.tos))) : '';
        document.getElementById('mtr-meta-label').textContent = (trace.vantage_name || 'local') + ' → ' + (trace.target || '') + ' · ' + String(trace.protocol || 'icmp').toUpperCase() + dscpPart + ' · ' + (trace.captured_at || '');

        const expWrap = document.getElementById('mtr-export-links');
        if (snapshotId) {
            expWrap.style.display = 'inline-block';
            document.getElementById('mtr-export-csv').href = snapshotsUrl + '/' + snapshotId + '/export?format=csv';
            document.getElementById('mtr-export-json').href = snapshotsUrl + '/' + snapshotId + '/export?format=json';
        } else {
            expWrap.style.display = 'none';
        }

        renderVantageStrip();
        renderPathAndInspector();
        renderHopRangeChart();
        renderTable();
        renderSnapshotsTable(currentSnapshots);
        renderHistoryChart();
        loadAnalytics();
    }

    function populateDiffSelects(list) {
        const bSel = document.getElementById('mtr-diff-base');
        const cSel = document.getElementById('mtr-diff-compare');
        const opts = list.map(s => '<option value="' + esc(s.id) + '">#' + esc(s.id) + ' · ' + esc(String(s.created_at || '').slice(0, 16)) + ' (' + esc(s.trigger_type) + ')</option>').join('');
        bSel.innerHTML = '<option value="">Base snapshot...</option>' + opts;
        cSel.innerHTML = '<option value="">Compare snapshot...</option>' + opts;
    }

    function renderSnapshotsTable(list) {
        currentSnapshots = list || [];
        populateDiffSelects(currentSnapshots);
        const tbody = document.getElementById('mtr-snapshots-body');
        if (!currentSnapshots.length) {
            tbody.innerHTML = '<tr><td colspan="8" class="text-center" style="opacity:0.7;padding:16px;">No MTR snapshots yet. Click <strong>Run MTR</strong> above to capture the first trace.</td></tr>';
            return;
        }
        tbody.innerHTML = currentSnapshots.map(s => {
            const isBase = Number(s.is_baseline) === 1;
            const badge = isBase ? '<span class="label label-primary">Baseline</span>'
                : (s.trigger_type === 'alert' ? '<span class="label label-danger">Alert</span>'
                : (s.trigger_type === 'maintenance' ? '<span class="label label-warning" title="Captured during LibreNMS Maintenance Window — excluded from SLA penalties">Maint</span>'
                : (s.trigger_type === 'scheduled' ? '<span class="label label-info">Scheduled</span>' : '<span class="label label-default">Manual</span>')));
            const active = currentSnapshotId && Number(currentSnapshotId) === Number(s.id);
            return '<tr class="' + (active ? 'mtr-row-selected' : '') + '">' +
                '<td class="mtr-mono">#' + esc(s.id) + '</td>' +
                '<td class="mtr-mono">' + esc(String(s.created_at || '').slice(0, 19)) + '</td>' +
                '<td>' + badge + '</td>' +
                '<td class="mtr-mono">' + esc(s.target) + ' <small style="opacity:0.7;">(' + esc(s.vantage_id) + ')</small></td>' +
                '<td>' + esc(String(s.status || '').toUpperCase()) + '</td>' +
                '<td class="text-right mtr-mono">' + Number(s.end_to_end_loss || 0).toFixed(1) + '%</td>' +
                '<td class="text-right mtr-mono">' + Number(s.avg_rtt || 0).toFixed(1) + ' ms</td>' +
                '<td class="text-right" style="white-space:nowrap;">' +
                '<button type="button" class="btn btn-xs btn-default mtr-load-snap" data-id="' + esc(s.id) + '">View</button> ' +
                '<button type="button" class="btn btn-xs ' + (isBase ? 'btn-primary' : 'btn-default') + ' mtr-pin-snap" data-id="' + esc(s.id) + '" data-base="' + (isBase ? '0' : '1') + '" title="' + (isBase ? 'Unpin baseline' : 'Pin as baseline') + '"><i class="fa fa-bookmark"></i></button> ' +
                '<button type="button" class="btn btn-xs btn-danger mtr-del-snap" data-id="' + esc(s.id) + '" title="Delete snapshot"><i class="fa fa-trash"></i></button>' +
                '</td></tr>';
        }).join('');

        tbody.querySelectorAll('.mtr-load-snap').forEach(btn => {
            btn.addEventListener('click', async () => {
                const res = await fetch(snapshotsUrl + '/' + btn.dataset.id, { headers: { 'Accept': 'application/json' } });
                const data = await res.json();
                if (data.ok && data.snapshot) {
                    renderTrace(data.snapshot.payload, data.snapshot.id);
                }
            });
        });

        tbody.querySelectorAll('.mtr-pin-snap').forEach(btn => {
            btn.addEventListener('click', async () => {
                const res = await fetch(snapshotsUrl + '/' + btn.dataset.id + '/baseline', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ is_baseline: btn.dataset.base === '1' })
                });
                if (res.ok) await refreshSnapshots();
            });
        });

        tbody.querySelectorAll('.mtr-del-snap').forEach(btn => {
            btn.addEventListener('click', async () => {
                const res = await fetch(snapshotsUrl + '/' + btn.dataset.id, {
                    method: 'DELETE',
                    headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf }
                });
                if (res.ok) await refreshSnapshots();
            });
        });
    }

    async function refreshSnapshots() {
        const res = await fetch(snapshotsUrl, { headers: { 'Accept': 'application/json' } });
        const data = await res.json();
        if (data.ok) {
            if (Array.isArray(data.vantage_summaries)) {
                currentVantageSummaries = data.vantage_summaries;
            }
            renderVantageStrip();
            renderSnapshotsTable(data.snapshots || []);
            renderHistoryChart();
        }
    }

    async function executeRun(asBaseline, explicitVantages) {
        const profileSelect = document.getElementById('mtr-profile-select');
    if (profileSelect) {
        profileSelect.addEventListener('change', () => {
            const opt = profileSelect.options[profileSelect.selectedIndex];
            if (!opt || !opt.value) return;
            const protoEl = document.getElementById('mtr-protocol');
            const portEl = document.getElementById('mtr-port');
            const countEl = document.getElementById('mtr-count');
            const sizeEl = document.getElementById('mtr-size');
            const tosEl = document.getElementById('mtr-tos');
            if (protoEl && opt.dataset.proto) { protoEl.value = opt.dataset.proto; protoEl.dispatchEvent(new Event('change')); }
            if (portEl && opt.dataset.port) portEl.value = opt.dataset.port;
            if (countEl && opt.dataset.count) countEl.value = opt.dataset.count;
            if (sizeEl && opt.dataset.size) sizeEl.value = opt.dataset.size;
            if (tosEl && opt.dataset.tos !== undefined) tosEl.value = opt.dataset.tos;
        });
    }

    const bidirToggle = document.getElementById('mtr-bidir-toggle-btn');
    const bidirPanel = document.getElementById('mtr-bidir-panel');
    const bidirClose = document.getElementById('mtr-bidir-close-btn');
    const bidirRun = document.getElementById('mtr-bidir-run-btn');
    const bidirRes = document.getElementById('mtr-bidir-result');
    const bidirUrl = app.dataset.bidirUrl || '';

    if (bidirToggle && bidirPanel) {
        bidirToggle.addEventListener('click', () => {
            bidirPanel.style.display = bidirPanel.style.display === 'none' ? 'block' : 'none';
        });
    }
    if (bidirClose && bidirPanel) {
        bidirClose.addEventListener('click', () => { bidirPanel.style.display = 'none'; });
    }
    if (bidirRun && bidirRes && bidirUrl) {
        bidirRun.addEventListener('click', async () => {
            const src = document.getElementById('mtr-bidir-src')?.value || '';
            const dst = document.getElementById('mtr-bidir-dst')?.value || '';
            if (!src || !dst || src === dst) {
                bidirRes.style.display = 'block';
                bidirRes.innerHTML = '<div class="alert alert-warning" style="margin:0;padding:8px 10px;">Select two distinct probes (Probe A and Probe B).</div>';
                return;
            }
            bidirRun.disabled = true;
            bidirRun.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Running...';
            bidirRes.style.display = 'block';
            bidirRes.innerHTML = '<div style="padding:10px;opacity:0.8;"><i class="fa fa-spinner fa-spin"></i> Running coordinated Forward &amp; Reverse MTR between probes...</div>';

            try {
                const res = await fetch(bidirUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({
                        source_vantage: src,
                        remote_vantage: dst,
                        protocol: document.getElementById('mtr-protocol')?.value || 'icmp',
                        count: Number(document.getElementById('mtr-count')?.value || 10),
                        port: Number(document.getElementById('mtr-port')?.value || 443),
                        tos: Number(document.getElementById('mtr-tos')?.value || 0),
                    })
                });
                const data = await res.json();
                if (!res.ok || !data.ok) {
                    bidirRes.innerHTML = '<div class="alert alert-danger" style="margin:0;padding:8px 10px;">' + esc(data.error || 'Bidirectional MTR failed.') + '</div>';
                    return;
                }
                const cmp = data.comparison || {};
                const srcName = (data.source_node && data.source_node.name) || src;
                const dstName = (data.remote_node && data.remote_node.name) || dst;
                const fwdCol = cmp.forward_status !== 'healthy' ? '#ef4444' : '#38bdf8';
                const revCol = cmp.reverse_status !== 'healthy' ? '#ef4444' : '#38bdf8';

                const badges = [];
                if (cmp.asymmetric_routing) badges.push('<span class="label label-warning">Asymmetric Routing (' + Number(cmp.symmetry_pct || 0).toFixed(0) + '% overlap)</span>');
                else badges.push('<span class="label label-success">Symmetric Path</span>');
                if (cmp.different_isps) badges.push('<span class="label label-warning">Different Transit ISPs</span>');
                if (cmp.hop_count_diff > 0) badges.push('<span class="label label-info">Hop Count Diff: ' + cmp.hop_count_diff + '</span>');
                if (cmp.one_way_degradation) badges.push('<span class="label label-danger">One-Way Degradation (' + esc(String(cmp.degradation_direction || '').replace('_', ' ')) + ')</span>');

                const diagram = '<div style="background:#0f172a;color:#e2e8f0;border-radius:8px;padding:12px;margin-bottom:10px;">' +
                    '<svg viewBox="0 0 760 116" style="width:100%;max-width:760px;height:auto;display:block;margin:0 auto;">' +
                    '<rect x="14" y="28" width="176" height="60" rx="10" fill="#1e3a5f" stroke="#38bdf8" stroke-width="1.4" />' +
                    '<text x="102" y="63" text-anchor="middle" fill="#f8fafc" font-size="13" font-weight="600">' + esc(srcName.slice(0, 22)) + '</text>' +
                    '<rect x="570" y="28" width="176" height="60" rx="10" fill="#1e3a5f" stroke="#38bdf8" stroke-width="1.4" />' +
                    '<text x="658" y="63" text-anchor="middle" fill="#f8fafc" font-size="13" font-weight="600">' + esc(dstName.slice(0, 22)) + '</text>' +
                    '<line x1="190" y1="42" x2="570" y2="42" stroke="' + fwdCol + '" stroke-width="2" />' +
                    '<polygon points="570,42 560,37 560,47" fill="' + fwdCol + '" />' +
                    '<rect x="275" y="24" width="210" height="32" rx="14" fill="#0f2942" stroke="' + fwdCol + '" stroke-width="1.4" />' +
                    '<text x="380" y="44" text-anchor="middle" fill="#f8fafc" font-size="12" font-weight="600">Forward MTR: ' + Number(cmp.forward_rtt_ms || 0).toFixed(1) + ' ms · ' + Number(cmp.forward_loss_pct || 0).toFixed(1) + '%</text>' +
                    '<line x1="570" y1="76" x2="190" y2="76" stroke="' + revCol + '" stroke-width="2" />' +
                    '<polygon points="190,76 200,71 200,81" fill="' + revCol + '" />' +
                    '<rect x="275" y="60" width="210" height="32" rx="14" fill="#0f2942" stroke="' + revCol + '" stroke-width="1.4" />' +
                    '<text x="380" y="80" text-anchor="middle" fill="#f8fafc" font-size="12" font-weight="600">Reverse MTR: ' + Number(cmp.reverse_rtt_ms || 0).toFixed(1) + ' ms · ' + Number(cmp.reverse_loss_pct || 0).toFixed(1) + '%</text>' +
                    '</svg>' +
                    '<div style="margin-top:8px;display:flex;gap:6px;flex-wrap:wrap;align-items:center;">' + badges.join(' ') + '</div>' +
                    '<div style="margin-top:6px;font-size:12px;color:#cbd5e1;">' + esc(cmp.summary || '') + '</div></div>';

                const renderHopsCol = (title, traceObj, uniqueSet) => {
                    const hs = (traceObj && Array.isArray(traceObj.hops)) ? traceObj.hops : [];
                    return '<div class="col-md-6"><strong style="font-size:12px;">' + esc(title) + ' (' + hs.length + ' hops)</strong>' +
                        '<table class="table table-condensed table-striped" style="font-size:11.5px;margin-top:4px;margin-bottom:0;"><thead><tr><th>#</th><th>Host / IP</th><th>Owner</th><th>Loss</th><th>Avg</th></tr></thead><tbody>' +
                        hs.map(h => {
                            const isDiv = h.ip && uniqueSet.has(String(h.ip).toLowerCase());
                            return '<tr style="' + (isDiv ? 'background:rgba(240,173,78,0.12);' : '') + '"><td>' + esc(h.hop) + '</td><td class="mtr-mono">' + esc(h.ip || h.host) + (isDiv ? ' <span class="label label-warning" style="font-size:9px;">asym</span>' : '') + '</td><td>' + esc(h.owner_label || '') + '</td><td>' + Number(h.loss || 0).toFixed(1) + '%</td><td class="mtr-mono">' + Number(h.avg || 0).toFixed(1) + 'ms</td></tr>';
                        }).join('') +
                        '</tbody></table></div>';
                };
                const fwdOnlySet = new Set((cmp.forward_only_hops || []).map(x => String(x).toLowerCase()));
                const revOnlySet = new Set((cmp.reverse_only_hops || []).map(x => String(x).toLowerCase()));

                bidirRes.innerHTML = diagram + '<div class="row">' +
                    renderHopsCol('Forward: ' + srcName + ' → ' + dstName, data.forward, fwdOnlySet) +
                    renderHopsCol('Reverse: ' + dstName + ' → ' + srcName, data.reverse, revOnlySet) +
                    '</div>';
            } catch (e) {
                bidirRes.innerHTML = '<div class="alert alert-danger" style="margin:0;padding:8px 10px;">Bidirectional MTR request failed.</div>';
            } finally {
                bidirRun.disabled = false;
                bidirRun.innerHTML = '<i class="fa fa-play"></i> Run Bidirectional';
            }
        });
    }

    const mtuBtn = document.getElementById('mtr-mtu-btn');
    const mtuPanel = document.getElementById('mtr-mtu-panel');
    const mtuClose = document.getElementById('mtr-mtu-close-btn');
    const mtuRes = document.getElementById('mtr-mtu-result');
    const mtuUrl = app.dataset.mtuUrl || '';

    if (mtuClose && mtuPanel) {
        mtuClose.addEventListener('click', () => { mtuPanel.style.display = 'none'; });
    }
    if (mtuBtn && mtuPanel && mtuRes && mtuUrl) {
        mtuBtn.addEventListener('click', async () => {
            const target = (document.getElementById('mtr-target')?.value || '').trim();
            let vantage = document.getElementById('mtr-vantage')?.value || 'local';
            if (vantage === '__all__') vantage = 'local';
            const ipVer = document.getElementById('mtr-ip-version')?.value || '4';
            mtuBtn.disabled = true;
            mtuPanel.style.display = 'block';
            mtuRes.innerHTML = '<div style="padding:8px;opacity:0.8;"><i class="fa fa-spinner fa-spin"></i> Running DF-bit Path MTU binary search to ' + esc(target) + ' via ' + esc(vantage) + '...</div>';
            try {
                const res = await fetch(mtuUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({ target: target, vantage: vantage, ip_version: ipVer === 'auto' ? '4' : ipVer })
                });
                const d = await res.json();
                if (!res.ok || !d.ok) {
                    mtuRes.innerHTML = '<div class="alert alert-warning" style="margin:0;padding:8px 10px;">' + esc(d.diagnosis || d.error || 'MTU discovery failed.') + '</div>';
                    return;
                }
                const stCls = d.pmtud_black_hole_suspected ? 'alert-danger' : (d.suspected_path_mtu < 1500 ? 'alert-warning' : 'alert-success');
                const vpn = d.vpn_impact || {};
                const tunnels = vpn.tunnels ? Object.values(vpn.tunnels).map(t =>
                    '<span class="label ' + (t.fits ? 'label-success' : 'label-danger') + '" style="margin-right:4px;">' + (t.fits ? '✓ ' : '✗ ') + esc(t.label) + '</span>'
                ).join(' ') : '';
                const probesRows = (d.probes || []).map(p =>
                    '<tr><td>' + esc(p.phase) + '</td><td class="mtr-mono">' + esc(p.payload_bytes) + ' B (+' + esc(d.header_overhead_bytes) + 'B)</td><td><span class="label ' + (p.outcome === 'ok' ? 'label-success' : (p.outcome === 'frag_needed' ? 'label-warning' : 'label-danger')) + '">' + esc(p.outcome) + '</span></td><td class="mtr-mono">' + (p.rtt_ms !== null && p.rtt_ms !== undefined ? (Number(p.rtt_ms).toFixed(1) + ' ms') : (p.next_hop_mtu ? ('MTU ' + p.next_hop_mtu + 'B') : '—')) + '</td></tr>'
                ).join('');
                mtuRes.innerHTML =
                    '<div class="alert ' + stCls + '" style="margin-bottom:8px;padding:8px 10px;"><strong>' + esc(d.diagnosis || '') + '</strong>' +
                    (vpn.summary ? '<div style="margin-top:3px;font-size:12px;">' + esc(vpn.summary) + '</div>' : '') + '</div>' +
                    '<div style="display:flex;gap:18px;flex-wrap:wrap;font-size:12px;margin-bottom:8px;">' +
                    '<span><strong>Suspected Path MTU:</strong> ' + esc(d.suspected_path_mtu) + ' B</span>' +
                    '<span><strong>Max Payload:</strong> ' + esc(d.largest_payload_bytes) + ' B</span>' +
                    '<span><strong>Recommended TCP MSS:</strong> ' + esc(vpn.recommended_tcp_mss || '—') + ' B</span>' +
                    '<span><strong>ICMP Frag-Needed:</strong> ' + (d.frag_needed_received ? 'Yes' + (d.reported_next_hop_mtu ? ' (MTU ' + d.reported_next_hop_mtu + 'B)' : '') : 'No') + '</span>' +
                    '<span><strong>PMTUD Black Hole:</strong> ' + (d.pmtud_black_hole_suspected ? '<span class="text-danger"><strong>Suspected</strong></span>' : 'No') + '</span></div>' +
                    (tunnels ? '<div style="margin-bottom:8px;">' + tunnels + '</div>' : '') +
                    '<details style="font-size:11.5px;"><summary style="cursor:pointer;">Binary-search DF-ping probe log (' + (d.probes || []).length + ' steps)</summary>' +
                    '<table class="table table-condensed" style="margin-top:4px;margin-bottom:0;font-size:11px;"><thead><tr><th>Phase</th><th>Size</th><th>Outcome</th><th>Detail</th></tr></thead><tbody>' + probesRows + '</tbody></table></details>';
            } catch (e) {
                mtuRes.innerHTML = '<div class="alert alert-danger" style="margin:0;padding:8px 10px;">MTU discovery request failed.</div>';
            } finally {
                mtuBtn.disabled = false;
            }
        });
    }

    const l2Btn = document.getElementById('mtr-l2-btn');
    const l2Panel = document.getElementById('mtr-l2-panel');
    const l2Close = document.getElementById('mtr-l2-close-btn');
    const l2Res = document.getElementById('mtr-l2-result');
    const l2Url = app.dataset.l2Url || '';

    if (l2Close && l2Panel) {
        l2Close.addEventListener('click', () => { l2Panel.style.display = 'none'; });
    }
    if (l2Btn && l2Panel && l2Res && l2Url) {
        l2Btn.addEventListener('click', async () => {
            l2Btn.disabled = true;
            l2Panel.style.display = 'block';
            l2Res.innerHTML = '<div style="padding:8px;color:#8b949e;"><i class="fa fa-spinner fa-spin"></i> Correlating LibreNMS LLDP/CDP, FDB, ARP, VLAN &amp; LACP topology...</div>';
            try {
                const res = await fetch(l2Url, { headers: { 'Accept': 'application/json' } });
                const data = await res.json();
                if (!res.ok || !data.ok || !data.l2_path) {
                    l2Res.innerHTML = '<div style="color:#f85149;">Failed to load L2/L3 correlation.</div>';
                    return;
                }
                const p = data.l2_path;
                const roleIcon = (r) => {
                    if (r === 'endpoint') return 'fa-desktop';
                    if (r === 'access' || r === 'distribution') return 'fa-sitemap';
                    if (r === 'core') return 'fa-server';
                    if (r === 'firewall') return 'fa-shield';
                    if (r === 'wan') return 'fa-globe';
                    return 'fa-random';
                };
                const nodes = Array.isArray(p.nodes) ? p.nodes : [];
                let html = '';
                const rState = p.replay_state || (p.replayed_from_snapshot ? 'preserved' : 'live_requested');
                if (p.replayed_from_snapshot) {
                    const isPartial = rState === 'partial';
                    const bBg = isPartial ? 'rgba(210,153,34,0.16);border:1px solid rgba(210,153,34,0.4);color:#e3b341;' : 'rgba(88,166,255,0.14);border:1px solid rgba(88,166,255,0.35);color:#79c0ff;';
                    html += '<div style="margin-bottom:10px;padding:6px 10px;border-radius:6px;background:' + bBg + 'font-size:12px;"><i class="fa fa-history"></i> <strong>Historical Incident Replay (' + (isPartial ? 'Partial' : 'Preserved') + '):</strong> Replaying preserved L2/L3 telemetry captured at ' + esc(p.telemetry_captured_at || 'incident time') + ' (snapshot #' + esc(data.snapshot_id || '') + ').</div>';
                } else if (rState === 'failed') {
                    html += '<div style="margin-bottom:10px;padding:6px 10px;border-radius:6px;background:rgba(248,81,73,0.16);border:1px solid rgba(248,81,73,0.4);color:#ff7b72;font-size:12px;"><i class="fa fa-exclamation-circle"></i> <strong>Incident telemetry preservation failed:</strong> ' + esc(p.incident_telemetry_error || 'Topology collection failed') + '. Displaying live state is suppressed for historical accuracy.</div>';
                } else if (rState === 'not_requested' || rState === 'pre_preservation') {
                    const reason = rState === 'not_requested' ? 'preservation was not requested for this healthy snapshot' : 'snapshot was created before incident telemetry preservation was supported';
                    html += '<div style="margin-bottom:10px;padding:6px 10px;border-radius:6px;background:rgba(139,148,158,0.14);border:1px solid rgba(139,148,158,0.35);color:#8b949e;font-size:12px;"><i class="fa fa-clock-o"></i> <strong>Live telemetry shown:</strong> ' + esc(reason) + ' — current switch counters may differ from snapshot time.</div>';
                }
                html += '<div style="margin-top:6px;">';
                nodes.forEach((n, idx) => {
                    const isErr = n.status === 'degraded';
                    const isWarn = n.status === 'warning';
                    const iconColor = isErr ? '#f85149' : (isWarn ? '#d29922' : (n.layer === 'L2' || n.role === 'firewall' ? '#3fb950' : '#c9d1d9'));
                    const layerPill = n.layer === 'L2'
                        ? '<span style="font-size:10px;padding:1px 6px;border-radius:10px;background:rgba(88,166,255,0.16);color:#79c0ff;margin-left:6px;">Inferred L2 · ' + esc(n.discovery_protocol || 'LLDP') + '</span>'
                        : (n.layer === 'L3' ? '<span style="font-size:10px;padding:1px 6px;border-radius:10px;background:rgba(139,148,158,0.18);color:#8b949e;margin-left:6px;">Observed L3 · MTR</span>' : '');
                    const statusPill = n.badge
                        ? '<span style="font-size:11px;font-weight:600;padding:2px 8px;border-radius:12px;margin-left:8px;background:' + (isErr ? 'rgba(248,81,73,0.22);color:#ff7b72;' : 'rgba(210,153,34,0.22);color:#e3b341;') + '">' + esc(n.badge) + '</span>'
                        : '';
                    const titleHtml = n.device_id
                        ? '<a href="/device/device=' + encodeURIComponent(n.device_id) + '/" style="color:#e6edf3;text-decoration:none;">' + esc(n.title) + '</a>'
                        : esc(n.title);
                    html += '<div style="display:flex;align-items:flex-start;gap:12px;">';
                    html += '<div style="display:flex;flex-direction:column;align-items:center;width:22px;flex-shrink:0;">';
                    html += '<i class="fa ' + roleIcon(n.role) + '" style="font-size:15px;color:' + iconColor + ';margin-top:2px;"></i>';
                    if (idx < nodes.length - 1) {
                        html += '<div style="width:2px;height:28px;background:#30363d;margin:4px 0;"></div>';
                    }
                    html += '</div>';
                    html += '<div style="padding-bottom:10px;">';
                    html += '<div style="font-weight:600;font-size:14px;line-height:1.3;">' + titleHtml + statusPill + layerPill + '</div>';
                    if (n.subtitle) {
                        html += '<div style="font-size:12px;color:#8b949e;margin-top:2px;">' + esc(n.subtitle) + '</div>';
                    }
                    html += '</div></div>';
                });
                html += '</div>';
                const verdictColor = p.fault_layer === 'L2' || p.fault_layer === 'L3' ? '#ff7b72' : '#3fb950';
                html += '<div style="border-top:1px solid #2b313a;margin-top:8px;padding-top:10px;font-size:13px;font-weight:600;color:' + verdictColor + ';">' + esc(p.suspected_problem || '') + '</div>';
                if (p.telemetry_complete === false && Array.isArray(p.warnings) && p.warnings.length > 0) {
                    html += '<div style="margin-top:8px;padding:8px 10px;border-radius:6px;background:rgba(210,153,34,0.16);border:1px solid rgba(210,153,34,0.4);color:#e3b341;font-size:12px;">';
                    html += '<strong><i class="fa fa-exclamation-triangle"></i> Partial telemetry (' + esc((p.unavailable_sources || []).join(', ')) + '):</strong> ' + esc(p.warnings.join('; '));
                    html += '</div>';
                }
                html += '<div style="font-size:11px;color:#8b949e;margin-top:6px;"><i class="fa fa-info-circle"></i> ' + esc(p.inference_note || '') + '</div>';

                if (p.device_health_card) {
                    const hc = p.device_health_card;
                    const ifc = hc.interface || {};
                    const diag = hc.diagnosis || {};
                    const isDeg = diag.severity === 'critical' || diag.severity === 'warning';
                    const rowHtml = (label, val, color) => '<div style="display:flex;justify-content:space-between;padding:5px 0;border-bottom:1px solid rgba(48,54,61,0.45);font-size:13px;"><span style="color:#8b949e;">' + esc(label) + '</span><span style="font-weight:600;color:' + color + ';">' + esc(val) + '</span></div>';
                    html += '<div style="margin-top:14px;background:#1b2028;border:1px solid #30363d;border-radius:10px;padding:14px 16px;">';
                    html += '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:10px;gap:8px;flex-wrap:wrap;">';
                    html += '<div><div style="font-size:15px;font-weight:700;color:#e6edf3;"><i class="fa fa-sitemap" style="margin-right:6px;"></i>' + esc(hc.hostname || 'Switch') + '</div>';
                    html += '<div style="font-size:12px;color:#8b949e;">' + esc((ifc.ifName ? 'Interface ' + ifc.ifName : 'Device telemetry') + (ifc.speed_human ? ' · ' + ifc.speed_human : '')) + '</div></div>';
                    html += '<div style="display:flex;align-items:center;gap:6px;">';
                    if (hc.device_id) {
                        html += '<a href="/device/device=' + encodeURIComponent(hc.device_id) + '/tab=graylog/" target="_blank" class="btn btn-default btn-xs" style="background:#21262d;border-color:#30363d;color:#c9d1d9;" title="Open Graylog events for this switch"><i class="fa fa-file-text-o"></i> Graylog</a>';
                    }
                    html += '<span style="font-size:11px;font-weight:600;padding:3px 10px;border-radius:12px;background:' + (isDeg ? 'rgba(248,81,73,0.22);color:#ff7b72;' : 'rgba(63,185,80,0.22);color:#3fb950;') + '">' + (isDeg ? 'Degraded' : 'Healthy') + '</span></div>';
                    html += '</div>';
                    if (ifc.oper_status) {
                        const up = String(ifc.oper_status).toLowerCase() === 'up';
                        html += rowHtml('Interface status', String(ifc.oper_status).toUpperCase(), up ? '#3fb950' : '#f85149');
                    }
                    if (typeof ifc.max_util_pct === 'number') {
                        html += rowHtml('Utilization', ifc.max_util_pct + '%', ifc.max_util_pct >= 85 ? '#f0883e' : '#3fb950');
                    }
                    if (typeof ifc.crc_errors === 'number') {
                        html += rowHtml('CRC errors', ifc.crc_errors > 0 ? '+' + ifc.crc_errors.toLocaleString() : '0', ifc.crc_errors > 0 ? '#f85149' : '#3fb950');
                    }
                    if (typeof ifc.out_discards_delta === 'number') {
                        html += rowHtml('Output discards', ifc.out_discards_delta > 0 ? '+' + ifc.out_discards_delta.toLocaleString() : '0', ifc.out_discards_delta > 0 ? '#f85149' : '#3fb950');
                    }
                    if (hc.optical && hc.optical.rx_dbm !== null && hc.optical.rx_dbm !== undefined) {
                        html += rowHtml('Optical RX power', hc.optical.rx_dbm + ' dBm', hc.optical.status === 'low_optical_power' ? '#f0883e' : '#3fb950');
                    }
                    if (hc.cpu_pct !== null && hc.cpu_pct !== undefined) {
                        html += rowHtml('CPU utilization', hc.cpu_pct + '%', hc.cpu_pct >= 85 ? '#f85149' : '#3fb950');
                    }
                    if (hc.memory_pct !== null && hc.memory_pct !== undefined) {
                        html += rowHtml('Memory utilization', hc.memory_pct + '%', hc.memory_pct >= 90 ? '#f85149' : '#3fb950');
                    }
                    if (hc.lacp && hc.lacp.label) {
                        html += rowHtml('LACP members', hc.lacp.label, hc.lacp.degraded ? '#f85149' : '#3fb950');
                    }
                    if (ifc.speed_duplex_human) {
                        html += rowHtml('Speed / duplex', ifc.speed_duplex_human, String(ifc.duplex).toLowerCase() === 'half' ? '#f0883e' : '#3fb950');
                    }
                    if (hc.stp) {
                        html += rowHtml('STP topology changes', String(hc.stp.topology_changes) + (hc.stp.recent_tc ? ' (recent)' : ''), hc.stp.recent_tc ? '#f0883e' : '#3fb950');
                    }
                    if (hc.uptime_human) {
                        html += rowHtml('Device uptime', hc.uptime_human, '#c9d1d9');
                    }
                    html += '<div style="font-size:11px;color:#8b949e;margin-top:8px;">Optical thresholds are evaluated from applicable LibreNMS sensor limits · ' + esc(diag.narrative || '') + '</div>';
                    html += '</div>';
                }

                if (p.responsibility_summary && Array.isArray(p.responsibility_summary.stages)) {
                    const rs = p.responsibility_summary;
                    html += '<div style="margin-top:14px;background:#1b2028;border:1px solid #30363d;border-radius:10px;padding:14px 16px;">';
                    html += '<div style="font-size:15px;font-weight:700;color:#e6edf3;margin-bottom:2px;">Network diagnostics summary</div>';
                    html += '<div style="font-size:12px;color:#8b949e;margin-bottom:10px;">LAN vs. Firewall vs. WAN responsibility boundary check</div>';
                    rs.stages.forEach((st) => {
                        const isDeg = st.status === 'degraded';
                        const isWarn = st.status === 'warning';
                        const isOk = st.status === 'healthy';
                        const icon = isDeg || isWarn ? 'fa-exclamation-circle' : (isOk ? 'fa-check-circle-o' : 'fa-circle-o');
                        const color = isDeg ? '#f85149' : (isWarn ? '#d29922' : (isOk ? '#3fb950' : '#6e7681'));
                        html += '<div style="display:flex;justify-content:space-between;align-items:center;padding:5px 0;font-size:13px;">';
                        html += '<span><i class="fa ' + icon + '" style="color:' + color + ';margin-right:8px;"></i>' + esc(st.label) + '</span>';
                        html += '<span style="font-weight:600;color:' + color + ';">' + esc(st.detail) + '</span>';
                        html += '</div>';
                    });
                    const escBg = rs.escalation_required ? 'rgba(240,136,62,0.22);color:#f0883e;' : 'rgba(63,185,80,0.22);color:#3fb950;';
                    html += '<div style="border-top:1px solid #2b313a;margin-top:10px;padding-top:10px;">';
                    html += '<span style="display:inline-block;font-size:12px;font-weight:600;padding:3px 10px;border-radius:12px;background:' + escBg + '">Recommended escalation: ' + esc(rs.recommended_team || 'None') + '</span>';
                    html += '<div style="font-size:12px;color:#c9d1d9;margin-top:8px;">' + esc(rs.summary || '') + '</div>';
                    html += '</div></div>';
                }
                l2Res.innerHTML = html;
            } catch (e) {
                l2Res.innerHTML = '<div style="color:#f85149;">L2/L3 correlation request failed.</div>';
            } finally {
                l2Btn.disabled = false;
            }
        });
    }

    const runBtn = document.getElementById('mtr-run-btn');
        const baseBtn = document.getElementById('mtr-baseline-btn');
        const errBox = document.getElementById('mtr-error-box');
        errBox.style.display = 'none';
        runBtn.disabled = true;
        baseBtn.disabled = true;
        const cyclesVal = Number(document.getElementById('mtr-count').value || 10);
        const estMs = Math.max(2500, cyclesVal * 1050);
        const startedAt = Date.now();
        runBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> 0%';
        const pctTimer = setInterval(() => {
            const pct = Math.min(95, Math.floor(((Date.now() - startedAt) / estMs) * 95));
            runBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> ' + pct + '%';
        }, 250);

        try {
            const psizeVal = document.getElementById('mtr-psize')?.value || '';
            const payload = {
                vantage: document.getElementById('mtr-vantage').value,
                target: document.getElementById('mtr-target').value,
                protocol: document.getElementById('mtr-protocol').value,
                port: Number(document.getElementById('mtr-port').value || 443),
                count: Number(document.getElementById('mtr-count').value || 10),
                packet_size: psizeVal !== '' ? Number(psizeVal) : null,
                ip_version: document.getElementById('mtr-ipver')?.value || 'auto',
                tos: Number(document.getElementById('mtr-tos')?.value || 0),
                as_baseline: !!asBaseline,
                save: true
            };
            if (Array.isArray(explicitVantages) && explicitVantages.length > 0) {
                payload.vantages = explicitVantages;
            }
            const res = await fetch(runUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify(payload)
            });
            const data = await res.json();
            if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));

            if (data.multi && Array.isArray(data.results)) {
                if (Array.isArray(data.vantage_summaries)) {
                    currentVantageSummaries = data.vantage_summaries;
                }
                const errs = data.results.filter(r => !r.ok).map(r => (r.vantage_name || r.vantage_id) + ': ' + (r.error || 'failed'));
                if (errs.length) {
                    errBox.textContent = 'Some locations failed: ' + errs.join(' | ');
                    errBox.style.display = 'block';
                }
                const firstOk = data.results.find(r => r.ok);
                if (firstOk) {
                    renderTrace(firstOk, firstOk.snapshot_id);
                }
            } else {
                renderTrace(data, data.snapshot_id);
            }
            await refreshSnapshots();
        } catch (err) {
            errBox.textContent = err.message || 'MTR execution failed.';
            errBox.style.display = 'block';
        } finally {
            clearInterval(pctTimer);
            runBtn.disabled = false;
            baseBtn.disabled = false;
            runBtn.innerHTML = '<i class="fa fa-play"></i> Run';
        }
    }

    document.getElementById('mtr-run-btn').addEventListener('click', () => executeRun(false, null));
    document.getElementById('mtr-baseline-btn').addEventListener('click', () => executeRun(true, null));

    // CLI-Style Continuous Live MTR Stream (1-packet ticks, rolling Welford stats, zero storage)
    const liveBtn = document.getElementById('mtr-live-btn');
    const liveBanner = document.getElementById('mtr-live-banner');
    const liveMeta = document.getElementById('mtr-live-meta');
    const liveResetBtn = document.getElementById('mtr-live-reset');
    const liveStopBtn = document.getElementById('mtr-live-stop');
    let liveActive = false;
    let liveAbort = null;
    let liveTicks = 0;
    let liveStartTs = 0;
    let liveClockTimer = null;
    let liveHopState = {};

    function resetLiveStats() {
        liveTicks = 0;
        liveHopState = {};
        liveStartTs = Date.now();
    }

    function updateLiveMeta(vName, tgt) {
        if (!liveMeta) return;
        const elapsed = Math.max(0, Math.floor((Date.now() - liveStartTs) / 1000));
        const mm = String(Math.floor(elapsed / 60)).padStart(2, '0');
        const ss = String(elapsed % 60).padStart(2, '0');
        liveMeta.textContent = (vName || 'local') + ' → ' + (tgt || '') + ' · Snt: ' + liveTicks + ' · ' + mm + ':' + ss;
    }

    function mergeLiveTick(tick) {
        liveTicks++;
        const hops = Array.isArray(tick.hops) ? tick.hops : [];
        let maxHopNum = Math.max(0, ...Object.keys(liveHopState).map(Number));
        hops.forEach(h => {
            const hn = Number(h.hop || 0);
            if (hn <= 0) return;
            maxHopNum = Math.max(maxHopNum, hn);
            if (!liveHopState[hn]) {
                liveHopState[hn] = {
                    hop: hn, host: h.host || '???', ip: h.ip || '', kind: h.kind || 'isp',
                    owner_label: h.owner_label || '', device_id: h.device_id || null,
                    snt: 0, recv: 0, lost: 0, last: 0, mean: 0, m2: 0, best: null, wrst: null
                };
            }
            const st = liveHopState[hn];
            if (h.ip && !st.ip) {
                st.host = h.host || st.host;
                st.ip = h.ip;
                st.kind = h.kind || st.kind;
                st.owner_label = h.owner_label || st.owner_label;
                st.device_id = h.device_id || st.device_id;
            }
            const tickSnt = Math.max(1, Number(h.snt || 1));
            const rtt = Number(h.last || h.avg || 0);
            const isResp = !h.is_timeout && Number(h.loss || 0) < 100 && rtt > 0;
            st.snt += tickSnt;
            if (isResp) {
                st.recv += 1;
                st.last = rtt;
                const d = rtt - st.mean;
                st.mean += d / st.recv;
                st.m2 += d * (rtt - st.mean);
                st.best = st.best === null ? rtt : Math.min(st.best, rtt);
                st.wrst = st.wrst === null ? rtt : Math.max(st.wrst, rtt);
            } else {
                st.lost += tickSnt;
            }
        });

        const mergedHops = [];
        let prevAvg = 0;
        for (let hn = 1; hn <= maxHopNum; hn++) {
            const st = liveHopState[hn];
            if (!st) continue;
            const lossPct = st.snt > 0 ? (st.lost / st.snt) * 100 : 0;
            const avg = st.recv > 0 ? st.mean : 0;
            const stdev = st.recv > 1 ? Math.sqrt(st.m2 / st.recv) : 0;
            const delta = st.recv > 0 ? Math.max(0, avg - prevAvg) : 0;
            if (st.recv > 0) prevAvg = avg;
            mergedHops.push({
                hop: st.hop, host: st.host, ip: st.ip, kind: st.kind,
                owner_label: st.owner_label, device_id: st.device_id,
                is_timeout: st.recv === 0,
                loss: Number(lossPct.toFixed(1)), snt: st.snt,
                last: Number((st.last || 0).toFixed(1)),
                avg: Number(avg.toFixed(1)),
                best: Number((st.best || 0).toFixed(1)),
                wrst: Number((st.wrst || 0).toFixed(1)),
                stdev: Number(stdev.toFixed(1)),
                delta_ms: Number(delta.toFixed(1)),
                loss_classification: lossPct > 0 ? 'loss_origin' : 'none'
            });
        }

        const lastHop = mergedHops.length ? mergedHops[mergedHops.length - 1] : null;
        const e2eLoss = lastHop ? lastHop.loss : 100;
        const avgRtt = lastHop ? lastHop.avg : 0;
        const jitter = lastHop ? lastHop.stdev : 0;
        const status = e2eLoss >= 100 ? 'unreachable' : (e2eLoss >= 5 ? 'degraded' : (e2eLoss > 0 || avgRtt > 150 ? 'warning' : 'healthy'));
        mergedHops.forEach((mh, idx) => {
            if (e2eLoss === 0 && mh.loss > 0 && idx < mergedHops.length - 1) {
                mh.loss_classification = 'rate_limited';
            }
        });

        return {
            ok: true,
            target: tick.target,
            vantage_id: tick.vantage_id,
            vantage_name: tick.vantage_name,
            protocol: tick.protocol,
            captured_at: 'LIVE (' + liveTicks + ' pkts)',
            internal_count: tick.internal_count || 0,
            isp_count: tick.isp_count || 0,
            hops: mergedHops,
            summary: {
                status: status,
                end_to_end_loss: e2eLoss,
                avg_rtt: avgRtt,
                jitter: jitter,
                hop_count: mergedHops.length,
                anomaly_reason: status === 'healthy'
                    ? 'Live stream healthy (0% end-to-end loss across ' + liveTicks + ' packets).'
                    : ('Live stream: ' + e2eLoss.toFixed(1) + '% end-to-end loss across ' + liveTicks + ' packets.')
            }
        };
    }

    function stopLiveStream() {
        liveActive = false;
        if (liveAbort) { try { liveAbort.abort(); } catch (e) {} liveAbort = null; }
        if (liveClockTimer) { clearInterval(liveClockTimer); liveClockTimer = null; }
        if (liveBanner) liveBanner.style.display = 'none';
        if (liveBtn) {
            liveBtn.className = 'btn btn-success btn-sm';
            liveBtn.innerHTML = '<i class="fa fa-bolt"></i> Live';
        }
        document.getElementById('mtr-run-btn').disabled = false;
        document.getElementById('mtr-baseline-btn').disabled = false;
    }

    async function startLiveStream() {
        stopAutoRefresh();
        if (autoSel) autoSel.value = '0';
        liveActive = true;
        resetLiveStats();
        const errBox = document.getElementById('mtr-error-box');
        errBox.style.display = 'none';
        document.getElementById('mtr-run-btn').disabled = true;
        document.getElementById('mtr-baseline-btn').disabled = true;
        liveBtn.className = 'btn btn-danger btn-sm';
        liveBtn.innerHTML = '<i class="fa fa-stop"></i> Stop Live';
        liveBanner.style.display = 'flex';

        let selVantage = document.getElementById('mtr-vantage').value;
        if (selVantage === '__all__') {
            selVantage = currentTrace?.vantage_id || 'local';
        }
        const targetNow = document.getElementById('mtr-target').value;
        let lastVName = selVantage;
        updateLiveMeta(lastVName, targetNow);
        liveClockTimer = setInterval(() => updateLiveMeta(lastVName, targetNow), 1000);

        while (liveActive) {
            liveAbort = new AbortController();
            try {
                const psizeVal = document.getElementById('mtr-psize')?.value || '';
                const res = await fetch(runUrl, {
                    method: 'POST',
                    signal: liveAbort.signal,
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                    body: JSON.stringify({
                        vantage: selVantage,
                        target: document.getElementById('mtr-target').value,
                        protocol: document.getElementById('mtr-protocol').value,
                        port: Number(document.getElementById('mtr-port').value || 443),
                        count: 1,
                        packet_size: psizeVal !== '' ? Number(psizeVal) : null,
                        ip_version: document.getElementById('mtr-ipver')?.value || 'auto',
                        tos: Number(document.getElementById('mtr-tos')?.value || 0),
                        resolve_dns: liveTicks === 0,
                        live: true,
                        save: false
                    })
                });
                const data = await res.json();
                if (!liveActive) break;
                if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));
                lastVName = data.vantage_name || selVantage;
                const merged = mergeLiveTick(data);
                updateLiveMeta(lastVName, merged.target);

                const termEl = document.getElementById('mtr-live-term');
                if (termEl) {
                    termEl.innerHTML = '<table><thead><tr>' +
                        '<th>#</th><th>Host</th><th>Enrichment</th>' +
                        '<th class="text-right">Loss%</th><th class="text-right">Snt</th>' +
                        '<th class="text-right">Last</th><th class="text-right">Avg</th>' +
                        '<th class="text-right">Best</th><th class="text-right">Wrst</th><th class="text-right">StDev</th>' +
                        '</tr></thead><tbody>' +
                        merged.hops.map(h => {
                            const bad = h.loss > 0 && h.loss_classification !== 'rate_limited';
                            const hostTxt = h.is_timeout ? '(waiting for reply)' : (h.host + (h.ip && h.ip !== h.host ? ' (' + h.ip + ')' : ''));
                            return '<tr>' +
                                '<td style="color:#94a3b8;">' + esc(h.hop) + '.</td>' +
                                '<td style="' + (h.is_timeout ? 'color:#64748b;' : 'color:#f8fafc;') + '">' + esc(hostTxt) + '</td>' +
                                '<td style="color:#38bdf8;font-size:11px;">' + esc(h.owner_label || '') + '</td>' +
                                '<td class="text-right" style="' + (bad ? 'color:#f87171;font-weight:700;' : 'color:#4ade80;') + '">' + Number(h.loss || 0).toFixed(1) + '%</td>' +
                                '<td class="text-right">' + esc(h.snt) + '</td>' +
                                '<td class="text-right">' + (h.is_timeout ? '—' : Number(h.last || 0).toFixed(1)) + '</td>' +
                                '<td class="text-right"><strong>' + (h.is_timeout ? '—' : Number(h.avg || 0).toFixed(1)) + '</strong></td>' +
                                '<td class="text-right">' + (h.is_timeout ? '—' : Number(h.best || 0).toFixed(1)) + '</td>' +
                                '<td class="text-right">' + (h.is_timeout ? '—' : Number(h.wrst || 0).toFixed(1)) + '</td>' +
                                '<td class="text-right">' + (h.is_timeout ? '—' : Number(h.stdev || 0).toFixed(1)) + '</td>' +
                                '</tr>';
                        }).join('') + '</tbody></table>';
                }

                currentTrace = merged;
                currentSnapshotId = null;
                document.getElementById('mtr-kpis').style.display = 'grid';
                document.getElementById('mtr-path-card').style.display = 'block';
                document.getElementById('mtr-charts-grid').style.display = 'grid';
                document.getElementById('mtr-result-panel').style.display = 'block';
                document.getElementById('mtr-export-links').style.display = 'none';
                const sum = merged.summary;
                const pill = document.getElementById('mtr-status-pill');
                pill.textContent = sum.status.toUpperCase() + ' · ' + sum.anomaly_reason;
                pill.className = 'mtr-badge ' + (sum.status === 'healthy' ? 'mtr-badge-ok' : (sum.status === 'warning' ? 'mtr-badge-warn' : 'mtr-badge-err'));
                document.getElementById('kpi-loss').textContent = sum.end_to_end_loss.toFixed(1) + '%';
                document.getElementById('kpi-loss').style.color = sum.end_to_end_loss > 0 ? '#d9534f' : '#5cb85c';
                document.getElementById('kpi-avg').textContent = sum.avg_rtt.toFixed(1) + ' ms';
                document.getElementById('kpi-jitter').textContent = sum.jitter.toFixed(1) + ' ms';
                document.getElementById('kpi-hops').textContent = sum.hop_count + ' (' + merged.internal_count + ' Int / ' + merged.isp_count + ' ISP)';
                document.getElementById('mtr-meta-label').textContent = (merged.vantage_name || 'local') + ' → ' + merged.target + ' · ' + String(merged.protocol || 'icmp').toUpperCase() + ' · LIVE (' + liveTicks + ' pkts)';
                if (selectedHopIdx >= merged.hops.length) selectedHopIdx = Math.max(0, merged.hops.length - 1);
                renderPathAndInspector();
                renderHopRangeChart();
                renderTable();
            } catch (err) {
                if (!liveActive || err.name === 'AbortError') break;
                errBox.textContent = 'Live stream error: ' + (err.message || 'failed');
                errBox.style.display = 'block';
                stopLiveStream();
                break;
            }
            if (liveActive) {
                await new Promise(r => setTimeout(r, 150));
            }
        }
    }

    if (liveBtn) {
        liveBtn.addEventListener('click', () => liveActive ? stopLiveStream() : startLiveStream());
    }
    if (liveStopBtn) liveStopBtn.addEventListener('click', stopLiveStream);
    if (liveResetBtn) liveResetBtn.addEventListener('click', resetLiveStats);
    window.addEventListener('beforeunload', stopLiveStream);

    // Side-by-Side QoS Matrix Run (BE vs EF Voice vs AF41 Video)
    const qosBtn = document.getElementById('mtr-qos-matrix-btn');
    const qosPanel = document.getElementById('mtr-qos-panel');
    const qosBody = document.getElementById('mtr-qos-body');
    document.getElementById('mtr-qos-close')?.addEventListener('click', () => { if (qosPanel) qosPanel.style.display = 'none'; });

    if (qosBtn && qosPanel && qosBody) {
        qosBtn.addEventListener('click', async () => {
            if (liveActive) stopLiveStream();
            const classes = [
                { key: 'be', label: 'Best Effort (CS0)', tos: 0 },
                { key: 'ef', label: 'Voice (EF / DSCP 46)', tos: 184 },
                { key: 'af41', label: 'Video (AF41 / DSCP 34)', tos: 136 }
            ];
            let selVantage = document.getElementById('mtr-vantage').value;
            if (selVantage === '__all__') selVantage = currentTrace?.vantage_id || 'local';
            const psizeVal = document.getElementById('mtr-psize')?.value || '';
            qosBtn.disabled = true;
            qosPanel.style.display = 'block';
            qosBody.innerHTML = '<div style="padding:10px;opacity:0.8;"><i class="fa fa-spinner fa-spin"></i> Running 3 QoS classes back-to-back (BE → EF → AF41)...</div>';

            const results = {};
            try {
                for (let i = 0; i < classes.length; i++) {
                    const c = classes[i];
                    qosBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> ' + (i + 1) + '/3 ' + c.key.toUpperCase();
                    const res = await fetch(runUrl, {
                        method: 'POST',
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                        body: JSON.stringify({
                            vantage: selVantage,
                            target: document.getElementById('mtr-target').value,
                            protocol: document.getElementById('mtr-protocol').value,
                            port: Number(document.getElementById('mtr-port').value || 443),
                            count: Math.min(10, Number(document.getElementById('mtr-count').value || 5)),
                            packet_size: psizeVal !== '' ? Number(psizeVal) : null,
                            ip_version: document.getElementById('mtr-ipver')?.value || 'auto',
                            tos: c.tos,
                            save: false
                        })
                    });
                    const data = await res.json();
                    if (!res.ok || !data.ok) throw new Error(c.label + ': ' + (data.error || ('HTTP ' + res.status)));
                    results[c.key] = data;
                }

                const cardsHtml = '<div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:10px;margin-bottom:12px;">' +
                    classes.map(c => {
                        const r = results[c.key];
                        const s = r.summary || {};
                        const loss = Number(s.end_to_end_loss || 0);
                        return '<div class="mtr-kpi"><div class="mtr-kpi-label">' + esc(c.label) + '</div>' +
                            '<div class="mtr-kpi-val" style="font-size:15px;">' + Number(s.avg_rtt || 0).toFixed(1) + ' ms · ' +
                            '<span style="color:' + (loss > 0 ? '#d9534f' : '#5cb85c') + ';">' + loss.toFixed(1) + '% loss</span></div>' +
                            '<div style="font-size:11px;opacity:0.7;">Jitter ±' + Number(s.jitter || 0).toFixed(1) + 'ms · ' + (r.hops || []).length + ' hops</div></div>';
                    }).join('') + '</div>';

                const maxH = Math.max(...classes.map(c => (results[c.key].hops || []).length), 0);
                let rowsHtml = '';
                for (let hi = 0; hi < maxH; hi++) {
                    const hb = (results.be.hops || [])[hi] || null;
                    const he = (results.ef.hops || [])[hi] || null;
                    const ha = (results.af41.hops || [])[hi] || null;
                    const fmt = (h) => h ? ('<div class="mtr-mono" style="font-size:11px;">' + esc(h.host) + '</div><div class="mtr-mono" style="font-size:11px;opacity:0.85;"><strong>' + Number(h.avg || 0).toFixed(1) + 'ms</strong> · <span style="' + (Number(h.loss || 0) > 0 ? 'color:#d9534f;font-weight:700;' : '') + '">' + Number(h.loss || 0).toFixed(1) + '%</span></div>') : '<span style="opacity:0.4;">—</span>';
                    const ips = [hb?.ip, he?.ip, ha?.ip].filter(Boolean);
                    const diverged = new Set(ips).size > 1;
                    const lossDiff = Math.max(Number(he?.loss || 0), Number(ha?.loss || 0)) > Number(hb?.loss || 0) + 1;
                    const rttDiff = hb && ((he && Number(he.avg || 0) - Number(hb.avg || 0) >= 10) || (ha && Number(ha.avg || 0) - Number(hb.avg || 0) >= 10));
                    let flags = '';
                    if (diverged) flags += '<span class="label label-warning">Path Diverged</span> ';
                    if (lossDiff) flags += '<span class="label label-danger">QoS Loss</span> ';
                    if (rttDiff) flags += '<span class="label label-warning">+RTT Delta</span> ';
                    if (!flags) flags = '<span class="label label-success">Match</span>';
                    rowsHtml += '<tr class="' + (diverged || lossDiff ? 'mtr-diff-changed' : '') + '"><td class="mtr-mono"><strong>#' + (hi + 1) + '</strong></td><td>' + fmt(hb) + '</td><td>' + fmt(he) + '</td><td>' + fmt(ha) + '</td><td>' + flags + '</td></tr>';
                }
                qosBody.innerHTML = cardsHtml +
                    '<div class="table-responsive"><table class="table table-condensed table-hover" style="margin:0;font-size:12px;">' +
                    '<thead><tr><th>Hop</th><th>Best Effort (CS0)</th><th>Voice (EF / 46)</th><th>Video (AF41 / 34)</th><th>Comparison</th></tr></thead><tbody>' + rowsHtml + '</tbody></table></div>';
            } catch (err) {
                qosBody.innerHTML = '<div class="alert alert-danger" style="margin:0;">QoS Matrix failed: ' + esc(err.message) + '</div>';
            } finally {
                qosBtn.disabled = false;
                qosBtn.innerHTML = '<i class="fa fa-columns"></i> QoS';
            }
        });
    }

    // Live Continuous Auto-Refresh (Off / 15s / 30s / 60s)
    const autoSel = document.getElementById('mtr-autorefresh');
    const autoCd = document.getElementById('mtr-auto-cd');
    let autoTimer = null;
    let autoRemaining = 0;
    let autoInFlight = false;

    function stopAutoRefresh() {
        if (autoTimer) {
            clearInterval(autoTimer);
            autoTimer = null;
        }
        if (autoCd) autoCd.textContent = '';
    }

    if (autoSel) {
        autoSel.addEventListener('change', () => {
            stopAutoRefresh();
            const sec = Number(autoSel.value || 0);
            if (sec <= 0) return;
            autoRemaining = sec;
            if (autoCd) autoCd.textContent = '(' + autoRemaining + 's)';
            autoTimer = setInterval(async () => {
                if (autoInFlight) return;
                autoRemaining--;
                if (autoRemaining <= 0) {
                    autoInFlight = true;
                    if (autoCd) autoCd.textContent = '(live)';
                    try {
                        await executeRun(false, null);
                    } finally {
                        autoInFlight = false;
                        autoRemaining = Number(autoSel.value || 0);
                        if (autoCd && autoRemaining > 0) autoCd.textContent = '(' + autoRemaining + 's)';
                    }
                } else if (autoCd) {
                    autoCd.textContent = '(' + autoRemaining + 's)';
                }
            }, 1000);
        });
    }

    const vpToggle = document.getElementById('mtr-vpicker-toggle');
    const vpBar = document.getElementById('mtr-vpicker-bar');
    if (vpToggle && vpBar) {
        vpToggle.addEventListener('click', () => {
            vpBar.style.display = vpBar.style.display === 'none' ? 'block' : 'none';
        });
    }
    const runSelBtn = document.getElementById('mtr-run-selected-btn');
    if (runSelBtn) {
        runSelBtn.addEventListener('click', () => {
            const chosen = Array.from(document.querySelectorAll('.mtr-vpicker-cb:checked')).map(cb => cb.value);
            if (chosen.length) executeRun(false, chosen);
        });
    }
    const pinBtn = document.getElementById('mtr-pin-vantages-btn');
    if (pinBtn) {
        pinBtn.addEventListener('click', async () => {
            const chosen = Array.from(document.querySelectorAll('.mtr-vpicker-cb:checked')).map(cb => cb.value);
            const st = document.getElementById('mtr-pin-status');
            st.textContent = 'Saving...';
            const res = await fetch(vantagesUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({ vantages: chosen })
            });
            st.textContent = res.ok ? ('Pinned ' + chosen.length + ' location(s) for this device.') : 'Failed to save.';
        });
    }

    const copyBtn = document.getElementById('mtr-copy-note');
    if (copyBtn) {
        copyBtn.addEventListener('click', async () => {
            if (!currentTrace) return;
            const text = currentTrace.text_summary || '';
            if (!text) return;
            try {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    await navigator.clipboard.writeText(text);
                } else {
                    const ta = document.createElement('textarea');
                    ta.value = text;
                    document.body.appendChild(ta);
                    ta.select();
                    document.execCommand('copy');
                    ta.remove();
                }
                const orig = copyBtn.innerHTML;
                copyBtn.innerHTML = '<i class="fa fa-check"></i> Copied!';
                setTimeout(() => { copyBtn.innerHTML = orig; }, 1600);
            } catch (e) {}
        });
    }

    function exportReportPng() {
        if (!currentTrace || !Array.isArray(currentTrace.hops)) return;
        const hops = currentTrace.hops;
        const sum = currentTrace.summary || {};
        const dpr = 2;
        const W = 1160;
        const rowH = 30;
        const H = 235 + (hops.length * rowH) + 32;

        const canvas = document.createElement('canvas');
        canvas.width = W * dpr;
        canvas.height = H * dpr;
        const ctx = canvas.getContext('2d');
        ctx.scale(dpr, dpr);

        // Clean light report background
        ctx.fillStyle = '#ffffff';
        ctx.fillRect(0, 0, W, H);

        // Header banner
        ctx.fillStyle = '#1e293b';
        ctx.fillRect(0, 0, W, 62);
        ctx.fillStyle = '#ffffff';
        ctx.font = 'bold 18px sans-serif';
        ctx.fillText('LibreNMS MTR Path Report — {{ $device->hostname }}', 24, 28);
        ctx.fillStyle = '#cbd5e1';
        ctx.font = '12px monospace';
        ctx.fillText((currentTrace.vantage_name || 'Local Poller') + '  ->  ' + (currentTrace.target || '') + '   |   ' + String(currentTrace.protocol || 'icmp').toUpperCase() + '   |   ' + (currentTrace.captured_at || ''), 24, 48);

        // Status pill
        const st = String(sum.status || 'healthy').toUpperCase();
        const stBg = sum.status === 'healthy' ? '#dcfce7' : (sum.status === 'warning' ? '#fef3c7' : '#fee2e2');
        const stFg = sum.status === 'healthy' ? '#166534' : (sum.status === 'warning' ? '#92400e' : '#991b1b');
        ctx.fillStyle = stBg;
        ctx.fillRect(24, 76, W - 48, 30);
        ctx.fillStyle = stFg;
        ctx.font = 'bold 12px sans-serif';
        ctx.fillText(st + ': ' + (sum.anomaly_reason || ''), 36, 95);

        // KPI cards
        const kpis = [
            { l: 'End-to-End Loss', v: Number(sum.end_to_end_loss || 0).toFixed(1) + '%', c: Number(sum.end_to_end_loss || 0) > 0 ? '#dc2626' : '#16a34a' },
            { l: 'Target Avg RTT', v: Number(sum.avg_rtt || 0).toFixed(1) + ' ms', c: '#0f172a' },
            { l: 'RTT Variability (StDev)', v: Number(sum.rtt_stdev ?? sum.jitter ?? 0).toFixed(1) + ' ms', c: '#0f172a' },
            { l: 'Path Hops (Int / ISP)', v: (sum.hop_count || hops.length) + ' (' + (currentTrace.internal_count || 0) + ' / ' + (currentTrace.isp_count || 0) + ')', c: '#0f172a' }
        ];
        const cardW = (W - 48 - 36) / 4;
        kpis.forEach((k, idx) => {
            const x = 24 + idx * (cardW + 12);
            ctx.fillStyle = '#f8fafc';
            ctx.fillRect(x, 118, cardW, 56);
            ctx.strokeStyle = '#e2e8f0';
            ctx.strokeRect(x, 118, cardW, 56);
            ctx.fillStyle = '#64748b';
            ctx.font = '11px sans-serif';
            ctx.fillText(k.l, x + 12, 136);
            ctx.fillStyle = k.c;
            ctx.font = 'bold 18px monospace';
            ctx.fillText(k.v, x + 12, 161);
        });

        // Table header
        let y = 192;
        ctx.fillStyle = '#f1f5f9';
        ctx.fillRect(24, y, W - 48, 28);
        ctx.fillStyle = '#334155';
        ctx.font = 'bold 11px sans-serif';
        const cols = [
            ['#', 32], ['Host / IP', 66], ['Enrichment', 330], ['Loss%', 615], ['Snt', 675],
            ['Last', 725], ['Avg', 785], ['Best', 845], ['Wrst', 905], ['StDev', 965], ['Latency', 1025]
        ];
        cols.forEach(([label, cx]) => ctx.fillText(label, cx, y + 18));

        // Table rows
        y += 28;
        const maxAvg = Math.max(...hops.map(h => Number(h.avg || 0)), 10);
        hops.forEach((h, idx) => {
            if (idx % 2 === 1) {
                ctx.fillStyle = '#f8fafc';
                ctx.fillRect(24, y, W - 48, rowH);
            }
            ctx.strokeStyle = '#e2e8f0';
            ctx.beginPath();
            ctx.moveTo(24, y + rowH);
            ctx.lineTo(W - 24, y + rowH);
            ctx.stroke();

            const isLoss = h.loss_classification === 'loss_origin' || h.loss_classification === 'loss_propagated';
            ctx.fillStyle = '#0f172a';
            ctx.font = '12px monospace';
            ctx.fillText(String(h.hop), 32, y + 19);
            const hostTxt = (h.host || '???') + (h.ip && h.ip !== h.host ? ' (' + h.ip + ')' : '');
            ctx.fillText(hostTxt.slice(0, 34), 66, y + 19);

            ctx.fillStyle = hopColor(h);
            ctx.font = '11px sans-serif';
            ctx.fillText(String(h.owner_label || '').slice(0, 38), 330, y + 19);

            ctx.font = '12px monospace';
            ctx.fillStyle = isLoss ? '#dc2626' : '#0f172a';
            ctx.fillText(Number(h.loss || 0).toFixed(1) + '%', 615, y + 19);
            ctx.fillStyle = '#0f172a';
            ctx.fillText(String(h.snt || 0), 675, y + 19);
            ctx.fillText(Number(h.last || 0).toFixed(1), 725, y + 19);
            ctx.font = 'bold 12px monospace';
            ctx.fillText(Number(h.avg || 0).toFixed(1), 785, y + 19);
            ctx.font = '12px monospace';
            ctx.fillText(Number(h.best || 0).toFixed(1), 845, y + 19);
            ctx.fillText(Number(h.wrst || 0).toFixed(1), 905, y + 19);
            ctx.fillText(Number(h.stdev || 0).toFixed(1), 965, y + 19);

            // Latency bar
            const bw = 100;
            const pct = Math.min(1, Number(h.avg || 0) / maxAvg);
            ctx.fillStyle = '#e2e8f0';
            ctx.fillRect(1025, y + 11, bw, 8);
            ctx.fillStyle = hopColor(h);
            ctx.fillRect(1025, y + 11, Math.max(2, bw * pct), 8);

            y += rowH;
        });

        const a = document.createElement('a');
        a.download = 'mtr-{{ preg_replace('/[^A-Za-z0-9_.-]/', '_', (string) $device->hostname) }}' + (currentSnapshotId ? ('-' + currentSnapshotId) : '') + '.png';
        a.href = canvas.toDataURL('image/png');
        a.click();
    }

    function exportReportPdf() {
        if (!currentTrace || !Array.isArray(currentTrace.hops)) return;
        const hops = currentTrace.hops;
        const sum = currentTrace.summary || {};
        const maxAvg = Math.max(...hops.map(h => Number(h.avg || 0)), 10);
        const w = window.open('', '_blank', 'width=1100,height=780');
        if (!w) return;

        const rowsHtml = hops.map(h => {
            const pct = Math.min(100, (Number(h.avg || 0) / maxAvg) * 100);
            const col = hopColor(h);
            return '<tr><td><strong>' + esc(h.hop) + '</strong></td>' +
                '<td class="m">' + esc(h.host) + (h.ip && h.ip !== h.host ? '<br><small>' + esc(h.ip) + '</small>' : '') + '</td>' +
                '<td><span class="b" style="border-color:' + col + ';color:' + col + ';">' + esc(h.owner_label) + '</span></td>' +
                '<td class="r m">' + Number(h.loss || 0).toFixed(1) + '%</td>' +
                '<td class="r m">' + esc(h.snt) + '</td>' +
                '<td class="r m">' + Number(h.last || 0).toFixed(1) + '</td>' +
                '<td class="r m"><strong>' + Number(h.avg || 0).toFixed(1) + '</strong></td>' +
                '<td class="r m">' + Number(h.best || 0).toFixed(1) + '</td>' +
                '<td class="r m">' + Number(h.wrst || 0).toFixed(1) + '</td>' +
                '<td class="r m">' + Number(h.stdev || 0).toFixed(1) + '</td>' +
                '<td><div class="bt"><div class="bf" style="width:' + pct + '%;background:' + col + ';"></div></div></td></tr>';
        }).join('');

        w.document.write('<!DOCTYPE html><html><head><title>MTR Report — {{ $device->hostname }}</title><style>' +
            '@page{size:landscape;margin:12mm;}body{font-family:-apple-system,BlinkMacSystemFont,Segoe UI,Roboto,sans-serif;color:#0f172a;margin:0;padding:16px;}' +
            '.hd{background:#1e293b;color:#fff;padding:14px 18px;border-radius:6px;margin-bottom:12px;}.hd h2{margin:0 0 4px 0;font-size:17px;}.hd .sub{font-family:monospace;font-size:12px;color:#cbd5e1;}' +
            '.diag{padding:9px 12px;border-radius:5px;font-size:12px;margin-bottom:12px;background:#f1f5f9;border-left:4px solid #337ab7;}' +
            '.kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:14px;}.kpi{border:1px solid #cbd5e1;border-radius:5px;padding:8px 12px;}.kpi small{color:#64748b;display:block;font-size:11px;}.kpi strong{font-family:monospace;font-size:16px;}' +
            'table{width:100%;border-collapse:collapse;font-size:12px;}th,td{padding:6px 8px;border-bottom:1px solid #e2e8f0;text-align:left;}th{background:#f8fafc;color:#475569;font-size:11px;}.r{text-align:right;}.m{font-family:monospace;}' +
            '.b{display:inline-block;padding:1px 6px;border-radius:3px;border:1px solid;font-size:11px;font-weight:600;}.bt{width:90px;height:7px;background:#e2e8f0;border-radius:3px;overflow:hidden;}.bf{height:100%;}' +
            '</style></head><body>' +
            '<div class="hd"><h2>LibreNMS MTR Path Report — {{ $device->hostname }}</h2><div class="sub">' + esc(currentTrace.vantage_name || 'Local Poller') + ' → ' + esc(currentTrace.target) + ' · ' + esc(String(currentTrace.protocol || 'icmp').toUpperCase()) + ' · ' + esc(currentTrace.captured_at) + '</div></div>' +
            '<div class="diag"><strong>' + esc(String(sum.status || 'healthy').toUpperCase()) + ':</strong> ' + esc(sum.anomaly_reason) + '</div>' +
            '<div class="kpis"><div class="kpi"><small>End-to-End Loss</small><strong>' + Number(sum.end_to_end_loss || 0).toFixed(1) + '%</strong></div>' +
            '<div class="kpi"><small>Target Avg RTT</small><strong>' + Number(sum.avg_rtt || 0).toFixed(1) + ' ms</strong></div>' +
            '<div class="kpi"><small>RTT Variability (StDev)</small><strong>' + Number(sum.rtt_stdev ?? sum.jitter ?? 0).toFixed(1) + ' ms</strong></div>' +
            '<div class="kpi"><small>Path Hops (Int / ISP)</small><strong>' + esc(sum.hop_count || hops.length) + ' (' + esc(currentTrace.internal_count || 0) + ' / ' + esc(currentTrace.isp_count || 0) + ')</strong></div></div>' +
            '<table><thead><tr><th>#</th><th>Host / IP</th><th>Enrichment</th><th class="r">Loss%</th><th class="r">Snt</th><th class="r">Last</th><th class="r">Avg</th><th class="r">Best</th><th class="r">Wrst</th><th class="r">StDev</th><th>Latency</th></tr></thead><tbody>' + rowsHtml + '</tbody></table>' +
            '</body></html>');
        w.document.close();
        w.focus();
        setTimeout(() => w.print(), 250);
    }

    document.getElementById('mtr-export-png')?.addEventListener('click', exportReportPng);
    document.getElementById('mtr-export-pdf')?.addEventListener('click', exportReportPdf);

    document.getElementById('mtr-diff-btn').addEventListener('click', async () => {
        const b = document.getElementById('mtr-diff-base').value;
        const c = document.getElementById('mtr-diff-compare').value;
        const out = document.getElementById('mtr-diff-output');
        if (!b || !c) return;
        const res = await fetch(compareUrl + '?base=' + encodeURIComponent(b) + '&compare=' + encodeURIComponent(c), { headers: { 'Accept': 'application/json' } });
        const data = await res.json();
        if (!data.ok || !data.diff) return;
        const d = data.diff;
        out.style.display = 'block';
        let tcHtml = '';
        if (d.telemetry_comparison && Array.isArray(d.telemetry_comparison.rows) && d.telemetry_comparison.rows.length > 0) {
            tcHtml = '<div style="margin:8px 0 10px;background:#14171c;color:#e6edf3;border:1px solid #2b313a;border-radius:8px;padding:10px 14px;">' +
                '<div style="font-size:12px;font-weight:700;margin-bottom:6px;">Before vs. During Incident Telemetry Comparison</div>' +
                '<table class="table table-condensed" style="margin:0;color:#e6edf3;font-size:12px;background:transparent;"><thead><tr style="border-bottom:1px solid #2b313a;"><th style="border:none;color:#8b949e;">Measurement</th><th style="border:none;color:#8b949e;">Before (#' + esc(d.base_id) + ')</th><th style="border:none;color:#8b949e;">During (#' + esc(d.compare_id) + ')</th></tr></thead><tbody>' +
                d.telemetry_comparison.rows.map(r => '<tr style="' + (r.worsened ? 'background:rgba(248,81,73,0.12);' : '') + '"><td style="border-color:#2b313a;">' + esc(r.metric) + '</td><td style="border-color:#2b313a;">' + esc(r.before) + '</td><td style="border-color:#2b313a;font-weight:' + (r.changed ? '700' : '400') + ';color:' + (r.worsened ? '#ff7b72' : '#e6edf3') + ';">' + esc(r.during) + '</td></tr>').join('') +
                '</tbody></table></div>';
        }
        out.innerHTML = '<div style="margin-bottom:6px;"><strong>Diff #' + esc(d.base_id) + ' vs #' + esc(d.compare_id) + '</strong> · ' +
            (d.path_changed ? '<span class="label label-warning">Path Changed</span>' : '<span class="label label-success">Same Path</span>') +
            ' · RTT Delta: <strong class="mtr-mono">' + (d.end_to_end_rtt_delta_ms >= 0 ? '+' : '') + esc(d.end_to_end_rtt_delta_ms) + ' ms</strong>' +
            ' · Loss Delta: <strong class="mtr-mono">' + (d.end_to_end_loss_delta_pct >= 0 ? '+' : '') + esc(d.end_to_end_loss_delta_pct) + '%</strong></div>' +
            tcHtml +
            '<table class="table table-condensed mtr-mono" style="margin:0;"><thead><tr><th>Hop</th><th>Base Host</th><th>Compare Host</th><th>RTT Delta</th><th>Loss Delta</th></tr></thead><tbody>' +
            d.rows.map(r => '<tr class="' + (r.path_changed ? 'mtr-diff-changed' : '') + '"><td>' + esc(r.hop) + '</td><td>' + esc(r.base_host) + '</td><td>' + esc(r.compare_host) + '</td><td>' + (r.rtt_delta_ms === null ? '—' : ((r.rtt_delta_ms >= 0 ? '+' : '') + r.rtt_delta_ms + ' ms')) + '</td><td>' + (r.loss_delta_pct === null ? '—' : ((r.loss_delta_pct >= 0 ? '+' : '') + r.loss_delta_pct + '%')) + '</td></tr>').join('') +
            '</tbody></table>';
    });

    renderSnapshotsTable(currentSnapshots);
    if (initialSnap && initialSnap.payload) {
        renderTrace(initialSnap.payload, initialSnap.id);
    }
})();
</script>
</x-device.page>
@endsection

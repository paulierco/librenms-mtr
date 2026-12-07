@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
<style>
.mtr-wrap { margin-top: 10px; }
.mtr-toolbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; padding: 12px; border: 1px solid rgba(128,128,128,0.25); border-radius: 6px; margin-bottom: 12px; background: rgba(128,128,128,0.04); }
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
</style>

<div class="mtr-wrap" id="mtr-device-app"
     data-run-url="{{ route('mtr_plugin.device.run', ['device' => $device->device_id]) }}"
     data-snapshots-url="{{ route('mtr_plugin.device.snapshots', ['device' => $device->device_id]) }}"
     data-compare-url="{{ route('mtr_plugin.device.compare', ['device' => $device->device_id]) }}"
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
        <div class="mtr-field" style="min-width: 190px;">
            <label for="mtr-vantage">Source Vantage @if (($defaultVantage ?? 'local') !== 'local') <span class="label label-info" style="font-size: 9px; padding: 1px 4px;">Poller Grp {{ $devicePollerGroup ?? 0 }}</span> @endif</label>
            <select id="mtr-vantage" class="form-control input-sm">
                @foreach ($vantages as $v)
                    <option value="{{ $v['id'] }}" {{ ($defaultVantage ?? 'local') === $v['id'] ? 'selected' : '' }}>{{ $v['name'] }}</option>
                @endforeach
            </select>
        </div>

        <div class="mtr-field" style="min-width: 210px; flex: 1;">
            <label for="mtr-target">Target IP / Hostname</label>
            <input id="mtr-target" type="text" class="form-control input-sm mtr-mono" value="{{ $defaultTarget }}" @if (! $allowCustomTargets) readonly @endif>
        </div>

        <div class="mtr-field" style="width: 100px;">
            <label for="mtr-protocol">Protocol</label>
            <select id="mtr-protocol" class="form-control input-sm">
                <option value="icmp" {{ $defaultProtocol === 'icmp' ? 'selected' : '' }}>ICMP</option>
                <option value="tcp" {{ $defaultProtocol === 'tcp' ? 'selected' : '' }}>TCP</option>
                <option value="udp" {{ $defaultProtocol === 'udp' ? 'selected' : '' }}>UDP</option>
            </select>
        </div>

        <div class="mtr-field" id="mtr-port-wrap" style="width: 85px; {{ $defaultProtocol === 'tcp' ? '' : 'display:none;' }}">
            <label for="mtr-port">TCP Port</label>
            <input id="mtr-port" type="number" min="1" max="65535" class="form-control input-sm" value="{{ $defaultTcpPort }}">
        </div>

        <div class="mtr-field" style="width: 90px;">
            <label for="mtr-count">Cycles</label>
            <select id="mtr-count" class="form-control input-sm">
                @foreach ([5, 10, 20, 30, 50] as $c)
                    <option value="{{ $c }}" {{ (int) $defaultCount === $c ? 'selected' : '' }}>{{ $c }} pkts</option>
                @endforeach
            </select>
        </div>

        <div class="mtr-field" style="flex-direction: row; align-items: center; gap: 6px; padding-bottom: 1px;">
            <button type="button" id="mtr-run-btn" class="btn btn-primary btn-sm">
                <i class="fa fa-play"></i> Run MTR
            </button>
            <button type="button" id="mtr-baseline-btn" class="btn btn-default btn-sm" title="Run MTR and pin as baseline">
                <i class="fa fa-bookmark-o"></i> Save Baseline
            </button>
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm" title="Fleet MTR Overview">
                <i class="fa fa-globe"></i> Fleet
            </a>
        </div>
    </div>

    <div id="mtr-error-box" class="alert alert-danger" style="display: none;"></div>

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
        <div class="mtr-kpi">
            <div class="mtr-kpi-label">Jitter (StDev)</div>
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

    {{-- Detailed MTR Table --}}
    <div class="panel panel-default" id="mtr-result-panel" style="display: none;">
        <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
            <span><strong><i class="fa fa-random"></i> Hop-by-Hop Report</strong> <small id="mtr-meta-label" style="opacity: 0.75; margin-left: 6px;"></small></span>
            <div id="mtr-export-links" style="display: none;">
                <button type="button" id="mtr-copy-note" class="btn btn-xs btn-default" title="Copy formatted plain-text work note for ServiceNow / Teams"><i class="fa fa-clipboard"></i> Copy Work Note</button>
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
    const snapshotsUrl = app.dataset.snapshotsUrl;
    const compareUrl = app.dataset.compareUrl;
    const csrf = app.dataset.csrf;
    const initialSnap = @json($latestSnapshot);
    let currentSnapshots = @json($snapshots);
    let currentTrace = null;
    let currentSnapshotId = null;
    let selectedHopIdx = 0;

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
        renderTable();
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
        if (sel.device_id) {
            actionBtns += ' <a href="/device/' + esc(sel.device_id) + '" class="btn btn-xs btn-default">Open Device</a>' +
                          ' <a href="/device/' + esc(sel.device_id) + '/mtr" class="btn btn-xs btn-default">MTR Tab</a>';
        }

        insp.innerHTML = '<div><strong>Hop #' + esc(sel.hop) + ':</strong> <span class="mtr-mono">' + esc(sel.host) + '</span>' +
            (sel.ip && sel.ip !== sel.host ? ' <span class="mtr-mono" style="opacity:0.7;">(' + esc(sel.ip) + ')</span>' : '') +
            '<div style="opacity:0.8;margin-top:2px;">' + esc(extra) + '</div></div>' +
            '<div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">' + actionBtns + '</div>';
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
            if (h.loss_classification === 'rate_limited') {
                ownerHtml += ' <span class="mtr-badge mtr-badge-rl" title="ICMP TTL-exceeded rate-limited on intermediate router; downstream hops unaffected">ICMP Rate-Limited</span>';
            } else if (h.loss_classification === 'loss_origin') {
                ownerHtml += ' <span class="mtr-badge mtr-badge-loss">Loss Origin</span>';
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
        document.getElementById('mtr-meta-label').textContent = (trace.vantage_name || 'local') + ' → ' + (trace.target || '') + ' · ' + String(trace.protocol || 'icmp').toUpperCase() + ' · ' + (trace.captured_at || '');

        const expWrap = document.getElementById('mtr-export-links');
        if (snapshotId) {
            expWrap.style.display = 'inline-block';
            document.getElementById('mtr-export-csv').href = snapshotsUrl + '/' + snapshotId + '/export?format=csv';
            document.getElementById('mtr-export-json').href = snapshotsUrl + '/' + snapshotId + '/export?format=json';
        } else {
            expWrap.style.display = 'none';
        }

        renderPathAndInspector();
        renderTable();
        renderSnapshotsTable(currentSnapshots);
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
                : (s.trigger_type === 'alert' ? '<span class="label label-danger">Alert</span>' : '<span class="label label-default">Manual</span>');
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
        if (data.ok) renderSnapshotsTable(data.snapshots || []);
    }

    async function executeRun(asBaseline) {
        const runBtn = document.getElementById('mtr-run-btn');
        const baseBtn = document.getElementById('mtr-baseline-btn');
        const errBox = document.getElementById('mtr-error-box');
        errBox.style.display = 'none';
        runBtn.disabled = true;
        baseBtn.disabled = true;
        runBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Running MTR...';

        try {
            const res = await fetch(runUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({
                    vantage: document.getElementById('mtr-vantage').value,
                    target: document.getElementById('mtr-target').value,
                    protocol: document.getElementById('mtr-protocol').value,
                    port: Number(document.getElementById('mtr-port').value || 443),
                    count: Number(document.getElementById('mtr-count').value || 10),
                    as_baseline: !!asBaseline,
                    save: true
                })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) throw new Error(data.error || ('HTTP ' + res.status));
            renderTrace(data, data.snapshot_id);
            await refreshSnapshots();
        } catch (err) {
            errBox.textContent = err.message || 'MTR execution failed.';
            errBox.style.display = 'block';
        } finally {
            runBtn.disabled = false;
            baseBtn.disabled = false;
            runBtn.innerHTML = '<i class="fa fa-play"></i> Run MTR';
        }
    }

    document.getElementById('mtr-run-btn').addEventListener('click', () => executeRun(false));
    document.getElementById('mtr-baseline-btn').addEventListener('click', () => executeRun(true));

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
        out.innerHTML = '<div style="margin-bottom:6px;"><strong>Diff #' + esc(d.base_id) + ' vs #' + esc(d.compare_id) + '</strong> · ' +
            (d.path_changed ? '<span class="label label-warning">Path Changed</span>' : '<span class="label label-success">Same Path</span>') +
            ' · RTT Delta: <strong class="mtr-mono">' + (d.end_to_end_rtt_delta_ms >= 0 ? '+' : '') + esc(d.end_to_end_rtt_delta_ms) + ' ms</strong>' +
            ' · Loss Delta: <strong class="mtr-mono">' + (d.end_to_end_loss_delta_pct >= 0 ? '+' : '') + esc(d.end_to_end_loss_delta_pct) + '%</strong></div>' +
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

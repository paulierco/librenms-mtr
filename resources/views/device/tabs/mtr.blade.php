@extends('layouts.librenmsv1')

@section('content')
<x-device.page :device="$device">
<style>
.mtr-wrap { margin-top: 10px; }
.mtr-toolbar { display: flex; flex-wrap: wrap; gap: 8px; align-items: flex-end; padding: 12px; border: 1px solid rgba(128,128,128,0.25); border-radius: 4px; margin-bottom: 12px; background: rgba(128,128,128,0.04); }
.mtr-field { display: flex; flex-direction: column; gap: 3px; font-size: 12px; }
.mtr-field label { margin: 0; font-weight: 600; opacity: 0.85; font-size: 11px; }
.mtr-pills { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 10px; align-items: center; }
.mtr-pill { cursor: pointer; font-size: 11px; padding: 3px 9px; border-radius: 12px; border: 1px solid rgba(128,128,128,0.35); background: transparent; color: inherit; }
.mtr-pill:hover, .mtr-pill.active { background: #337ab7; color: #fff; border-color: #337ab7; }
.mtr-kpis { display: grid; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); gap: 10px; margin-bottom: 12px; }
.mtr-kpi { padding: 10px 12px; border: 1px solid rgba(128,128,128,0.25); border-radius: 4px; background: rgba(128,128,128,0.03); }
.mtr-kpi-label { font-size: 11px; opacity: 0.75; }
.mtr-kpi-val { font-size: 17px; font-weight: 700; font-family: monospace; margin-top: 4px; }
.mtr-path-strip { display: flex; gap: 6px; overflow-x: auto; padding: 8px 2px 10px 2px; margin-bottom: 12px; }
.mtr-node { min-width: 115px; flex: 1; padding: 8px; border: 1px solid rgba(128,128,128,0.28); border-radius: 4px; font-size: 11px; background: rgba(128,128,128,0.03); }
.mtr-node-internal { border-top: 3px solid #337ab7; }
.mtr-node-private { border-top: 3px solid #5bc0de; }
.mtr-node-isp { border-top: 3px solid #f0ad4e; }
.mtr-node-loss { border-top: 3px solid #d9534f; background: rgba(217,83,79,0.08); }
.mtr-node-timeout { border-top: 3px solid #777; opacity: 0.7; }
.mtr-badge { display: inline-block; padding: 1px 6px; border-radius: 3px; font-size: 11px; font-weight: 600; }
.mtr-badge-internal { background: rgba(51,122,183,0.16); color: #337ab7; border: 1px solid rgba(51,122,183,0.35); }
.mtr-badge-private { background: rgba(91,192,222,0.16); color: #31b0d5; border: 1px solid rgba(91,192,222,0.35); }
.mtr-badge-isp { background: rgba(240,173,78,0.16); color: #d58512; border: 1px solid rgba(240,173,78,0.35); }
.mtr-badge-loss { background: #d9534f; color: #fff; }
.mtr-badge-rl { background: rgba(128,128,128,0.2); color: inherit; }
.mtr-bar-track { width: 100%; height: 8px; border-radius: 4px; background: rgba(128,128,128,0.18); overflow: hidden; }
.mtr-bar-fill { height: 100%; border-radius: 4px; }
.mtr-mono { font-family: monospace; font-size: 12px; }
.mtr-snap-list { max-height: 280px; overflow-y: auto; }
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
            Verify the binary path under <a href="{{ route('mtr_plugin.settings') }}" class="alert-link">Plugins → MTR → Settings</a>.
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
            <label for="mtr-vantage">Source Vantage</label>
            <select id="mtr-vantage" class="form-control input-sm">
                @foreach ($vantages as $v)
                    <option value="{{ $v['id'] }}">{{ $v['name'] }}</option>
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

        <div class="mtr-field" style="flex-direction: row; align-items: center; gap: 6px; padding-bottom: 4px;">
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
    <div id="mtr-diagnosis-box" class="alert alert-info" style="display: none;"></div>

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

    {{-- Visual Hop Path Strip --}}
    <div class="mtr-path-strip" id="mtr-path-strip"></div>

    {{-- Detailed MTR Table --}}
    <div class="panel panel-default" id="mtr-result-panel" style="display: none;">
        <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
            <span><strong><i class="fa fa-random"></i> Hop-by-Hop Report</strong> <small id="mtr-meta-label" style="opacity: 0.75; margin-left: 6px;"></small></span>
            <div id="mtr-export-links" style="display: none;">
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
                        <th style="width: 110px;">Latency</th>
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
            <div style="display: flex; gap: 6px; align-items: center;">
                <select id="mtr-diff-base" class="form-control input-sm" style="width: 170px; display: inline-block;">
                    <option value="">Base snapshot...</option>
                </select>
                <select id="mtr-diff-compare" class="form-control input-sm" style="width: 170px; display: inline-block;">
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
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody id="mtr-snapshots-body">
                    @forelse ($snapshots as $s)
                        <tr>
                            <td class="mtr-mono">#{{ $s['id'] }}</td>
                            <td class="mtr-mono">{{ substr((string) $s['created_at'], 0, 19) }}</td>
                            <td>
                                @if (! empty($s['is_baseline']))
                                    <span class="label label-primary">Baseline</span>
                                @elseif (($s['trigger_type'] ?? '') === 'alert')
                                    <span class="label label-danger">Alert</span>
                                @else
                                    <span class="label label-default">Manual</span>
                                @endif
                            </td>
                            <td class="mtr-mono">{{ $s['target'] }} <small style="opacity:0.7;">({{ $s['vantage_id'] }})</small></td>
                            <td>{{ strtoupper((string) $s['status']) }}</td>
                            <td class="text-right mtr-mono">{{ number_format((float) $s['end_to_end_loss'], 1) }}%</td>
                            <td class="text-right mtr-mono">{{ number_format((float) $s['avg_rtt'], 1) }} ms</td>
                            <td>
                                <button type="button" class="btn btn-xs btn-default mtr-load-snap" data-id="{{ $s['id'] }}">View</button>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="text-center" style="opacity: 0.7; padding: 16px;">No MTR snapshots yet. Click <strong>Run MTR</strong> above to capture the first trace.</td></tr>
                    @endforelse
                </tbody>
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
    const deviceId = app.dataset.deviceId;
    const initialSnap = @json($latestSnapshot);
    const initialList = @json($snapshots);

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

    function renderTrace(trace, snapshotId) {
        if (!trace || !Array.isArray(trace.hops)) return;
        const sum = trace.summary || {};
        document.getElementById('mtr-error-box').style.display = 'none';
        document.getElementById('mtr-kpis').style.display = 'grid';
        document.getElementById('mtr-result-panel').style.display = 'block';

        const diag = document.getElementById('mtr-diagnosis-box');
        diag.style.display = 'block';
        diag.className = 'alert ' + (sum.status === 'healthy' ? 'alert-success' : (sum.status === 'warning' ? 'alert-warning' : 'alert-danger'));
        diag.innerHTML = '<strong>' + esc((sum.status || 'info').toUpperCase()) + ':</strong> ' + esc(sum.anomaly_reason || '');

        document.getElementById('kpi-loss').textContent = Number(sum.end_to_end_loss || 0).toFixed(1) + '%';
        document.getElementById('kpi-avg').textContent = Number(sum.avg_rtt || 0).toFixed(1) + ' ms';
        document.getElementById('kpi-jitter').textContent = Number(sum.jitter || 0).toFixed(1) + ' ms';
        document.getElementById('kpi-hops').textContent = (sum.hop_count || trace.hops.length) + ' (' + (trace.internal_count || 0) + ' / ' + (trace.isp_count || 0) + ')';
        document.getElementById('mtr-meta-label').textContent = (trace.vantage_name || 'local') + ' -> ' + (trace.target || '') + ' · ' + String(trace.protocol || 'icmp').toUpperCase() + ' · ' + (trace.captured_at || '');

        const expWrap = document.getElementById('mtr-export-links');
        if (snapshotId) {
            expWrap.style.display = 'inline-block';
            document.getElementById('mtr-export-csv').href = snapshotsUrl + '/' + snapshotId + '/export?format=csv';
            document.getElementById('mtr-export-json').href = snapshotsUrl + '/' + snapshotId + '/export?format=json';
        } else {
            expWrap.style.display = 'none';
        }

        // Path strip
        const strip = document.getElementById('mtr-path-strip');
        strip.innerHTML = trace.hops.map(h => {
            const isLoss = h.loss_classification === 'loss_origin' || h.loss_classification === 'loss_propagated' || h.loss_classification === 'target_unreachable';
            const cls = isLoss ? 'mtr-node-loss' : (h.is_timeout ? 'mtr-node-timeout' : ('mtr-node-' + (h.kind || 'isp')));
            return '<div class="mtr-node ' + cls + '">' +
                '<div style="display:flex;justify-content:space-between;"><strong>#' + esc(h.hop) + '</strong><span>+' + Number(h.delta_ms || 0).toFixed(1) + 'ms</span></div>' +
                '<div class="mtr-mono" style="overflow:hidden;text-overflow:ellipsis;white-space:nowrap;" title="' + esc(h.host) + '">' + esc(h.host) + '</div>' +
                '<div style="opacity:0.8;margin-top:2px;">' + (Number(h.loss || 0) > 0 ? ('<strong>' + Number(h.loss).toFixed(1) + '% loss</strong>') : (Number(h.avg || 0).toFixed(1) + ' ms')) + '</div>' +
                '</div>';
        }).join('');

        // Table
        const maxAvg = Math.max(...trace.hops.map(h => Number(h.avg || 0)), 10);
        document.getElementById('mtr-table-body').innerHTML = trace.hops.map(h => {
            const pct = Math.min(100, (Number(h.avg || 0) / maxAvg) * 100);
            const isRealLoss = h.loss_classification === 'loss_origin' || h.loss_classification === 'loss_propagated';
            const barCol = isRealLoss ? '#d9534f' : (h.kind === 'internal' ? '#337ab7' : (h.kind === 'private' ? '#5bc0de' : '#f0ad4e'));
            let ownerHtml = '<span class="mtr-badge mtr-badge-' + esc(h.kind || 'isp') + '">' + esc(h.owner_label || '') + '</span>';
            if (h.device_id) {
                ownerHtml = '<a href="/device/' + esc(h.device_id) + '">' + ownerHtml + '</a>';
            }
            if (h.loss_classification === 'rate_limited') {
                ownerHtml += ' <span class="mtr-badge mtr-badge-rl" title="ICMP TTL-exceeded rate-limited on intermediate router; downstream hops unaffected">ICMP Rate-Limited</span>';
            } else if (h.loss_classification === 'loss_origin') {
                ownerHtml += ' <span class="mtr-badge mtr-badge-loss">Loss Origin</span>';
            }
            return '<tr>' +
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
    }

    function populateDiffSelects(list) {
        const bSel = document.getElementById('mtr-diff-base');
        const cSel = document.getElementById('mtr-diff-compare');
        const opts = list.map(s => '<option value="' + esc(s.id) + '">#' + esc(s.id) + ' · ' + esc(String(s.created_at || '').slice(0, 16)) + ' (' + esc(s.trigger_type) + ')</option>').join('');
        bSel.innerHTML = '<option value="">Base snapshot...</option>' + opts;
        cSel.innerHTML = '<option value="">Compare snapshot...</option>' + opts;
    }

    async function refreshSnapshots() {
        const res = await fetch(snapshotsUrl, { headers: { 'Accept': 'application/json' } });
        const data = await res.json();
        if (!data.ok) return;
        const list = data.snapshots || [];
        populateDiffSelects(list);
        document.getElementById('mtr-snapshots-body').innerHTML = list.map(s => {
            const badge = Number(s.is_baseline) ? '<span class="label label-primary">Baseline</span>'
                : (s.trigger_type === 'alert' ? '<span class="label label-danger">Alert</span>' : '<span class="label label-default">Manual</span>');
            return '<tr>' +
                '<td class="mtr-mono">#' + esc(s.id) + '</td>' +
                '<td class="mtr-mono">' + esc(String(s.created_at || '').slice(0, 19)) + '</td>' +
                '<td>' + badge + '</td>' +
                '<td class="mtr-mono">' + esc(s.target) + ' <small style="opacity:0.7;">(' + esc(s.vantage_id) + ')</small></td>' +
                '<td>' + esc(String(s.status || '').toUpperCase()) + '</td>' +
                '<td class="text-right mtr-mono">' + Number(s.end_to_end_loss || 0).toFixed(1) + '%</td>' +
                '<td class="text-right mtr-mono">' + Number(s.avg_rtt || 0).toFixed(1) + ' ms</td>' +
                '<td><button type="button" class="btn btn-xs btn-default mtr-load-snap" data-id="' + esc(s.id) + '">View</button></td>' +
                '</tr>';
        }).join('') || '<tr><td colspan="8" class="text-center">No snapshots yet.</td></tr>';
        bindSnapshotButtons();
    }

    function bindSnapshotButtons() {
        document.querySelectorAll('.mtr-load-snap').forEach(btn => {
            btn.addEventListener('click', async () => {
                const id = btn.dataset.id;
                const res = await fetch(snapshotsUrl + '/' + id, { headers: { 'Accept': 'application/json' } });
                const data = await res.json();
                if (data.ok && data.snapshot) {
                    renderTrace(data.snapshot.payload, data.snapshot.id);
                }
            });
        });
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
            if (!res.ok || !data.ok) {
                throw new Error(data.error || ('HTTP ' + res.status));
            }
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

    populateDiffSelects(initialList);
    bindSnapshotButtons();
    if (initialSnap && initialSnap.payload) {
        renderTrace(initialSnap.payload, initialSnap.id);
    }
})();
</script>
</x-device.page>
@endsection

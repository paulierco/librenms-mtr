@extends('layouts.librenmsv1')

@section('title', 'MTR Path Diagnostics — Fleet Overview')

@section('content')
<style>
.mtr-mcell { display: inline-flex; flex-direction: column; padding: 4px 8px; border-radius: 5px; border: 1px solid rgba(128,128,128,0.28); font-family: monospace; font-size: 11px; min-width: 112px; text-decoration: none; color: inherit; transition: border-color 0.15s; }
.mtr-mcell:hover { text-decoration: none; border-color: #337ab7; color: inherit; }
.mtr-mcell-ok { border-left: 3px solid #5cb85c; background: rgba(92,184,92,0.06); }
.mtr-mcell-warn { border-left: 3px solid #f0ad4e; background: rgba(240,173,78,0.10); }
.mtr-mcell-bad { border-left: 3px solid #d9534f; background: rgba(217,83,79,0.10); }
</style>

<div class="container-fluid" style="margin-top: 10px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
        <div>
            <h3 style="margin: 0;"><i class="fa fa-random"></i> MTR — Fleet Path Overview</h3>
            <small style="opacity: 0.75;">Compare and rank monitored paths from worst to best or best to worst across all remote pollers.</small>
        </div>
        <div style="display: flex; gap: 6px; flex-wrap: wrap;">
            <a href="{{ route('mtr_plugin.incidents') }}" class="btn {{ ($rcaSummary['active_incidents'] ?? 0) > 0 ? 'btn-danger' : 'btn-default' }} btn-sm">
                <i class="fa fa-sitemap"></i> Incidents / RCA
                @if (($rcaSummary['active_incidents'] ?? 0) > 0)
                    <span class="badge" style="margin-left: 3px; background: #fff; color: #c9302c;">{{ (int) $rcaSummary['active_incidents'] }}</span>
                @endif
            </a>
            <a href="{{ route('mtr_plugin.sites') }}" class="btn btn-primary btn-sm"><i class="fa fa-building"></i> Site Workspace</a>
            <a href="{{ route('mtr_plugin.synthetic') }}" class="btn btn-default btn-sm"><i class="fa fa-heartbeat"></i> Network Experience</a>
            <a href="{{ route('mtr_plugin.map') }}" class="btn btn-default btn-sm"><i class="fa fa-map"></i> Health Map</a>
            <a href="{{ route('mtr_plugin.hops') }}" class="btn btn-default btn-sm"><i class="fa fa-share-alt"></i> Hop Explorer</a>
            <a href="{{ route('mtr_plugin.mesh') }}" class="btn btn-default btn-sm"><i class="fa fa-th-large"></i> Poller Mesh</a>
            <a href="{{ route('mtr_plugin.sla') }}" class="btn btn-default btn-sm"><i class="fa fa-bar-chart"></i> SLA Report</a>
            <a href="{{ route('mtr_plugin.jobs') }}" class="btn btn-default btn-sm"><i class="fa fa-tasks"></i> Job Queue</a>
            @if ($isAdmin)
                <a href="{{ route('mtr_plugin.settings') }}" class="btn btn-default btn-sm"><i class="fa fa-cog"></i> Settings</a>
            @endif
        </div>
    </div>

    @if (! ($binaryCheck['ok'] ?? false))
        <div class="alert alert-warning">
            <strong>Local MTR binary unavailable:</strong> {{ $binaryCheck['error'] ?? 'Check settings' }}
        </div>
    @endif

    @if (! empty($topIncident))
        <div class="alert alert-danger" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 12px; border-left: 4px solid #d9534f;">
            <div>
                <span class="label label-danger" style="margin-right: 6px;">ACTIVE CORRELATED INCIDENT</span>
                <strong>{{ $topIncident['title'] }}</strong>
                <div style="font-size: 12px; margin-top: 3px; opacity: 0.9;">
                    {{ (int) $topIncident['affected_sites_count'] }} site(s) · {{ (int) $topIncident['affected_devices_count'] }} device(s) · {{ number_format((float) $topIncident['avg_loss_pct'], 1) }}% avg loss · {{ (int) $topIncident['confidence_score'] }}% confidence
                    @if (($rcaSummary['active_incidents'] ?? 0) > 1)
                        · <em>+{{ (int) $rcaSummary['active_incidents'] - 1 }} more correlated incident(s)</em>
                    @endif
                </div>
            </div>
            <a href="{{ route('mtr_plugin.incidents') }}" class="btn btn-danger btn-sm"><i class="fa fa-sitemap"></i> Open Root Cause Analysis &amp; ServiceNow Report →</a>
        </div>
    @endif

    <div class="row" style="margin-bottom: 12px;">
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Total Captures</small><h3 style="margin: 4px 0 0 0;">{{ $stats['total'] }}</h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Alert-Triggered</small><h3 style="margin: 4px 0 0 0; color: #d9534f;">{{ $stats['alert_captures'] }}</h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Degraded / Unreachable</small><h3 style="margin: 4px 0 0 0; color: #f0ad4e;">{{ $stats['degraded'] }}</h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Pinned Baselines</small><h3 style="margin: 4px 0 0 0; color: #337ab7;">{{ $stats['baselines'] }}</h3></div></div></div>
    </div>

    {{-- Ad-hoc Fleet MTR Runner --}}
    <div class="panel panel-default">
        <div class="panel-heading"><strong><i class="fa fa-play"></i> Ad-Hoc Path Trace</strong></div>
        <div class="panel-body">
            <div class="form-inline" style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                <select id="fleet-vantage" class="form-control input-sm">
                    @foreach ($vantages as $v)
                        <option value="{{ $v['id'] }}">{{ $v['name'] }}</option>
                    @endforeach
                </select>
                <input id="fleet-target" type="text" class="form-control input-sm" placeholder="Target IP or hostname (e.g. 1.1.1.1)" style="min-width: 240px;">
                <select id="fleet-protocol" class="form-control input-sm">
                    <option value="icmp" {{ $defaultProtocol === 'icmp' ? 'selected' : '' }}>ICMP</option>
                    <option value="tcp" {{ $defaultProtocol === 'tcp' ? 'selected' : '' }}>TCP</option>
                    <option value="udp" {{ $defaultProtocol === 'udp' ? 'selected' : '' }}>UDP</option>
                </select>
                <select id="fleet-count" class="form-control input-sm">
                    @foreach ([5, 10, 20] as $c)
                        <option value="{{ $c }}" {{ (int) $defaultCount === $c ? 'selected' : '' }}>{{ $c }} pkts</option>
                    @endforeach
                </select>
                <button type="button" id="fleet-run-btn" class="btn btn-primary btn-sm"><i class="fa fa-play"></i> Run Trace</button>
                <button type="button" id="fleet-live-btn" class="btn btn-success btn-sm" title="Continuous CLI-style live MTR stream for any IP/hostname (nothing saved to disk)"><i class="fa fa-bolt"></i> Live Stream</button>
            </div>
            <div id="fleet-result" style="margin-top: 12px; display: none;"></div>
        </div>
    </div>

    @php
        $rowCount = $viewMode === 'matrix' ? count($matrixRows) : count($snapshots);
    @endphp

    {{-- Fleet Path Health Matrix / Ranking --}}
    <div class="panel panel-default">
        <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
            <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                <strong><i class="fa fa-signal"></i> Path Health Ranking ({{ $rowCount }})</strong>
                <div class="btn-group btn-group-xs">
                    <a href="{{ route('mtr_plugin.overview', ['view' => 'matrix', 'sort' => $sort, 'status' => $statusFilter, 'vantage' => $vantageFilter, 'q' => $search]) }}" class="btn btn-default {{ $viewMode === 'matrix' ? 'active' : '' }}">Device Matrix</a>
                    <a href="{{ route('mtr_plugin.overview', ['view' => 'devices', 'sort' => $sort, 'status' => $statusFilter, 'vantage' => $vantageFilter, 'q' => $search]) }}" class="btn btn-default {{ $viewMode === 'devices' ? 'active' : '' }}">Per Location</a>
                    <a href="{{ route('mtr_plugin.overview', ['view' => 'history', 'sort' => $sort, 'status' => $statusFilter, 'vantage' => $vantageFilter, 'trigger' => $triggerFilter, 'q' => $search]) }}" class="btn btn-default {{ $viewMode === 'history' ? 'active' : '' }}">All Captures</a>
                </div>
                @if ($rowCount > 0)
                    <button type="button" id="fleet-run-all-btn" class="btn btn-xs btn-primary" title="Re-run MTR for every row currently listed"><i class="fa fa-refresh"></i> Run All Listed</button>
                @endif
            </div>

            <form method="GET" action="{{ route('mtr_plugin.overview') }}" class="form-inline" style="display: flex; flex-wrap: wrap; gap: 6px; align-items: center; margin: 0;">
                <input type="hidden" name="view" value="{{ $viewMode }}">
                @if ($triggerFilter)
                    <input type="hidden" name="trigger" value="{{ $triggerFilter }}">
                @endif
                <input type="text" name="q" class="form-control input-sm" placeholder="Filter device / IP..." value="{{ $search }}" style="width: 160px;">
                <select name="vantage" class="form-control input-sm" onchange="this.form.submit()">
                    <option value="">All Locations</option>
                    @foreach ($vantages as $v)
                        <option value="{{ $v['id'] }}" {{ ($vantageFilter ?? '') === $v['id'] ? 'selected' : '' }}>{{ $v['name'] }}</option>
                    @endforeach
                </select>
                <select name="status" class="form-control input-sm" onchange="this.form.submit()">
                    <option value="">All Statuses</option>
                    <option value="unreachable" {{ $statusFilter === 'unreachable' ? 'selected' : '' }}>Unreachable</option>
                    <option value="degraded" {{ $statusFilter === 'degraded' ? 'selected' : '' }}>Degraded</option>
                    <option value="warning" {{ $statusFilter === 'warning' ? 'selected' : '' }}>Warning</option>
                    <option value="healthy" {{ $statusFilter === 'healthy' ? 'selected' : '' }}>Healthy</option>
                </select>
                <select name="sort" class="form-control input-sm" onchange="this.form.submit()" title="Sort order">
                    <option value="worst_first" {{ $sort === 'worst_first' ? 'selected' : '' }}>Sort: Worst → Best</option>
                    <option value="best_first" {{ $sort === 'best_first' ? 'selected' : '' }}>Sort: Best → Worst</option>
                    <option value="loss_desc" {{ $sort === 'loss_desc' ? 'selected' : '' }}>Highest Loss %</option>
                    <option value="loss_asc" {{ $sort === 'loss_asc' ? 'selected' : '' }}>Lowest Loss %</option>
                    <option value="rtt_desc" {{ $sort === 'rtt_desc' ? 'selected' : '' }}>Highest Avg RTT</option>
                    <option value="rtt_asc" {{ $sort === 'rtt_asc' ? 'selected' : '' }}>Lowest Avg RTT</option>
                    <option value="jitter_desc" {{ $sort === 'jitter_desc' ? 'selected' : '' }}>Highest Jitter</option>
                    <option value="newest" {{ $sort === 'newest' ? 'selected' : '' }}>Newest First</option>
                </select>
                <button type="submit" class="btn btn-default btn-sm"><i class="fa fa-search"></i></button>
            </form>
        </div>

        <div class="table-responsive">
            @if ($viewMode === 'matrix')
                <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Device / Target</th>
                            @foreach ($matrixColumns as $col)
                                <th><i class="fa fa-map-marker" style="opacity: 0.7;"></i> {{ $col['name'] }}</th>
                            @endforeach
                            <th>Last Run (UTC)</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($matrixRows as $m)
                            @php
                                $st = strtolower((string) ($m['status'] ?? 'healthy'));
                                $stClass = $st === 'healthy' ? 'label-success' : ($st === 'warning' ? 'label-warning' : 'label-danger');
                                $rowRunUrl = ! empty($m['device_id'])
                                    ? route('mtr_plugin.device.run', ['device' => $m['device_id']])
                                    : route('mtr_plugin.run');
                                $devHref = ! empty($m['device_id'])
                                    ? route('device.mtr', ['device' => $m['device_id']])
                                    : route('mtr_plugin.target.show', ['target' => $m['target'], 'label' => $m['device_hostname']]);
                            @endphp
                            <tr>
                                <td style="vertical-align: middle;"><span class="label {{ $stClass }}">{{ strtoupper($st) }}</span></td>
                                <td style="vertical-align: middle;">
                                    @if (! empty($m['device_id']))
                                        <a href="{{ $devHref }}"><strong>{{ $m['device_hostname'] }}</strong></a>
                                    @else
                                        <a href="{{ $devHref }}"><strong>{{ $m['device_hostname'] }}</strong></a> <span class="label label-info" style="font-size: 9px;">External</span>
                                    @endif
                                    <div style="font-family: monospace; font-size: 11px; opacity: 0.7;">{{ $m['target'] }}</div>
                                </td>
                                @foreach ($matrixColumns as $col)
                                    @php
                                        $cell = $m['cells'][$col['id']] ?? null;
                                    @endphp
                                    <td style="vertical-align: middle;">
                                        @if ($cell !== null)
                                            @php
                                                $cst = strtolower((string) ($cell['status'] ?? 'healthy'));
                                                $cCls = $cst === 'healthy' ? 'mtr-mcell-ok' : ($cst === 'warning' ? 'mtr-mcell-warn' : 'mtr-mcell-bad');
                                                $cLoss = (float) ($cell['end_to_end_loss'] ?? 0.0);
                                            @endphp
                                            <a href="{{ $devHref }}" class="mtr-mcell {{ $cCls }}" title="{{ $cell['anomaly_reason'] ?? '' }} · Jitter {{ number_format((float) ($cell['jitter'] ?? 0), 1) }}ms · {{ $cell['hop_count'] ?? 0 }} hops · {{ substr((string) ($cell['created_at'] ?? ''), 0, 19) }}">
                                                <div style="display: flex; justify-content: space-between; gap: 8px;">
                                                    <strong>{{ number_format((float) ($cell['avg_rtt'] ?? 0), 1) }} ms</strong>
                                                    <span style="{{ $cLoss > 0 ? 'color:#d9534f;font-weight:700;' : 'color:#5cb85c;' }}">{{ number_format($cLoss, 1) }}%</span>
                                                </div>
                                                <span style="font-size: 10px; opacity: 0.7;">±{{ number_format((float) ($cell['jitter'] ?? 0), 1) }}ms · {{ (int) ($cell['hop_count'] ?? 0) }}h</span>
                                            </a>
                                        @else
                                            <button type="button"
                                                    class="btn btn-xs btn-default fleet-row-run"
                                                    style="opacity: 0.65;"
                                                    data-url="{{ $rowRunUrl }}"
                                                    data-target="{{ $m['target'] }}"
                                                    data-label="{{ $m['device_hostname'] }}"
                                                    data-vantage="{{ $col['id'] }}"
                                                    data-protocol="{{ $m['protocol'] ?? $defaultProtocol }}"
                                                    title="No trace yet from {{ $col['name'] }} — click to run">
                                                <i class="fa fa-play"></i> —
                                            </button>
                                        @endif
                                    </td>
                                @endforeach
                                <td style="vertical-align: middle; font-family: monospace; font-size: 11px;">{{ substr((string) $m['created_at'], 0, 19) }}</td>
                                <td class="text-right" style="vertical-align: middle; white-space: nowrap;">
                                    <button type="button"
                                            class="btn btn-xs btn-default fleet-row-run fleet-matrix-run"
                                            data-url="{{ $rowRunUrl }}"
                                            data-target="{{ $m['target'] }}"
                                            data-label="{{ $m['device_hostname'] }}"
                                            data-vantage="{{ count($vantages) > 1 ? '__all__' : 'local' }}"
                                            data-protocol="{{ $m['protocol'] ?? $defaultProtocol }}"
                                            title="Run MTR from {{ count($vantages) > 1 ? 'all enabled locations in parallel' : 'local poller' }}">
                                        <i class="fa fa-{{ count($vantages) > 1 ? 'globe' : 'play' }}"></i> {{ count($vantages) > 1 ? 'Run All' : 'Run' }}
                                    </button>
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="{{ count($matrixColumns) + 4 }}" class="text-center" style="padding: 18px; opacity: 0.7;">No MTR snapshots match the current filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @else
                <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                    <thead>
                        <tr>
                            <th>Status</th>
                            <th>Device</th>
                            <th>Target / Vantage</th>
                            <th class="text-right">
                                <a href="{{ route('mtr_plugin.overview', ['view' => $viewMode, 'sort' => $sort === 'loss_desc' ? 'loss_asc' : 'loss_desc', 'status' => $statusFilter, 'vantage' => $vantageFilter, 'q' => $search]) }}">Loss %</a>
                            </th>
                            <th class="text-right">
                                <a href="{{ route('mtr_plugin.overview', ['view' => $viewMode, 'sort' => $sort === 'rtt_desc' ? 'rtt_asc' : 'rtt_desc', 'status' => $statusFilter, 'vantage' => $vantageFilter, 'q' => $search]) }}">Avg RTT</a>
                            </th>
                            <th class="text-right" title="Standard deviation of RTT measurements (latency variability)">
                                <a href="{{ route('mtr_plugin.overview', ['view' => $viewMode, 'sort' => 'jitter_desc', 'status' => $statusFilter, 'vantage' => $vantageFilter, 'q' => $search]) }}">RTT StDev</a>
                            </th>
                            <th class="text-right">Hops</th>
                            <th>Trigger</th>
                            <th>Captured (UTC)</th>
                            <th>Diagnosis</th>
                            <th class="text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($snapshots as $s)
                            @php
                                $st = strtolower((string) ($s['status'] ?? 'healthy'));
                                $stClass = $st === 'healthy' ? 'label-success' : ($st === 'warning' ? 'label-warning' : 'label-danger');
                                $lossVal = (float) ($s['end_to_end_loss'] ?? 0.0);
                                $rowRunUrl = ! empty($s['device_id'])
                                    ? route('mtr_plugin.device.run', ['device' => $s['device_id']])
                                    : route('mtr_plugin.run');
                            @endphp
                            <tr>
                                <td><span class="label {{ $stClass }}">{{ strtoupper($st) }}</span></td>
                                <td>
                                    @if (! empty($s['device_id']))
                                        <a href="{{ route('device.mtr', ['device' => $s['device_id']]) }}"><strong>{{ $s['device_hostname'] }}</strong></a>
                                    @else
                                        <a href="{{ route('mtr_plugin.target.show', ['target' => $s['target'], 'label' => $s['device_hostname']]) }}"><strong>{{ $s['device_hostname'] }}</strong></a> <span class="label label-info" style="font-size: 9px;">External</span>
                                    @endif
                                </td>
                                <td style="font-family: monospace;">{{ $s['target'] }} <small style="opacity:0.7;">({{ $s['vantage_id'] }})</small></td>
                                <td class="text-right" style="font-family: monospace; {{ $lossVal > 0 ? 'color:#d9534f;font-weight:700;' : 'color:#5cb85c;' }}">{{ number_format($lossVal, 1) }}%</td>
                                <td class="text-right" style="font-family: monospace;"><strong>{{ number_format((float) $s['avg_rtt'], 1) }}</strong> ms</td>
                                <td class="text-right" style="font-family: monospace;">{{ number_format((float) ($s['jitter'] ?? 0), 1) }} ms</td>
                                <td class="text-right" style="font-family: monospace;">{{ (int) ($s['hop_count'] ?? 0) }}</td>
                                <td>
                                    @if (($s['trigger_type'] ?? '') === 'alert')
                                        <span class="label label-danger">Alert</span>
                                    @elseif (! empty($s['is_baseline']))
                                        <span class="label label-primary">Baseline</span>
                                    @else
                                        <span class="label label-default">Manual</span>
                                    @endif
                                </td>
                                <td style="font-family: monospace;">{{ substr((string) $s['created_at'], 0, 19) }}</td>
                                <td>{{ $s['anomaly_reason'] }}</td>
                                <td class="text-right" style="white-space: nowrap;">
                                    <button type="button"
                                            class="btn btn-xs btn-default fleet-row-run"
                                            data-url="{{ $rowRunUrl }}"
                                            data-target="{{ $s['target'] }}"
                                            data-vantage="{{ $s['vantage_id'] }}"
                                            data-protocol="{{ $s['protocol'] ?? $defaultProtocol }}"
                                            title="Re-run MTR from {{ $s['vantage_id'] }}">
                                        <i class="fa fa-play"></i> Run
                                    </button>
                                    @if (! empty($s['device_id']) && count($vantages) > 1)
                                        <button type="button"
                                                class="btn btn-xs btn-default fleet-row-run"
                                                data-url="{{ $rowRunUrl }}"
                                                data-target="{{ $s['target'] }}"
                                                data-vantage="__all__"
                                                data-protocol="{{ $s['protocol'] ?? $defaultProtocol }}"
                                                title="Re-run MTR from all enabled locations in parallel">
                                            <i class="fa fa-globe"></i> All
                                        </button>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="11" class="text-center" style="padding: 18px; opacity: 0.7;">No MTR snapshots match the current filter.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            @endif
        </div>
    </div>
</div>

<script>
(function () {
    const btn = document.getElementById('fleet-run-btn');
    const out = document.getElementById('fleet-result');
    if (!btn) return;

    function esc(s) { return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }

    btn.addEventListener('click', async () => {
        const target = document.getElementById('fleet-target').value.trim();
        if (!target) return;
        btn.disabled = true;
        btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Running...';
        out.style.display = 'none';

        try {
            const res = await fetch('{{ route('mtr_plugin.run') }}', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                body: JSON.stringify({
                    vantage: document.getElementById('fleet-vantage').value,
                    target: target,
                    protocol: document.getElementById('fleet-protocol').value,
                    count: Number(document.getElementById('fleet-count').value || 10)
                })
            });
            const data = await res.json();
            if (!res.ok || !data.ok) throw new Error(data.error || 'Trace failed');

            const sum = data.summary || {};
            const targetHref = '{{ route('mtr_plugin.target.show') }}?target=' + encodeURIComponent(target);
            out.style.display = 'block';
            out.innerHTML = '<div class="alert alert-info" style="margin-bottom:8px;display:flex;justify-content:space-between;align-items:center;gap:8px;flex-wrap:wrap;"><span><strong>' + esc(String(sum.status || '').toUpperCase()) + ':</strong> ' + esc(sum.anomaly_reason) + '</span><a href="' + targetHref + '" class="btn btn-xs btn-primary"><i class="fa fa-external-link"></i> Open Full Workspace</a></div>' +
                '<table class="table table-condensed" style="font-family:monospace;font-size:12px;"><thead><tr><th>#</th><th>Host / IP</th><th>Owner</th><th>Loss%</th><th>Avg</th><th>Wrst</th></tr></thead><tbody>' +
                (data.hops || []).map(h => '<tr><td>' + esc(h.hop) + '</td><td>' + esc(h.host) + '</td><td>' + esc(h.owner_label) + '</td><td>' + Number(h.loss || 0).toFixed(1) + '%</td><td>' + Number(h.avg || 0).toFixed(1) + '</td><td>' + Number(h.wrst || 0).toFixed(1) + '</td></tr>').join('') +
                '</tbody></table>';
        } catch (e) {
            out.style.display = 'block';
            out.innerHTML = '<div class="alert alert-danger">' + esc(e.message) + '</div>';
        } finally {
            btn.disabled = false;
            btn.innerHTML = '<i class="fa fa-play"></i> Run Trace';
        }
    });

    // Ad-Hoc CLI-Style Continuous Live MTR Stream (any IP/hostname, zero storage)
    const fleetLiveBtn = document.getElementById('fleet-live-btn');
    let fleetLiveActive = false;
    let fleetLiveAbort = null;
    let fleetLiveTicks = 0;
    let fleetLiveHops = {};

    function stopFleetLive() {
        fleetLiveActive = false;
        if (fleetLiveAbort) { try { fleetLiveAbort.abort(); } catch (e) {} fleetLiveAbort = null; }
        if (fleetLiveBtn) {
            fleetLiveBtn.className = 'btn btn-success btn-sm';
            fleetLiveBtn.innerHTML = '<i class="fa fa-bolt"></i> Live Stream';
        }
        btn.disabled = false;
    }

    if (fleetLiveBtn) {
        fleetLiveBtn.addEventListener('click', async () => {
            if (fleetLiveActive) {
                stopFleetLive();
                return;
            }
            const target = document.getElementById('fleet-target').value.trim();
            if (!target) return;
            fleetLiveActive = true;
            fleetLiveTicks = 0;
            fleetLiveHops = {};
            btn.disabled = true;
            fleetLiveBtn.className = 'btn btn-danger btn-sm';
            fleetLiveBtn.innerHTML = '<i class="fa fa-stop"></i> Stop Live';
            out.style.display = 'block';
            out.innerHTML = '<div class="alert alert-success" style="margin:0;"><i class="fa fa-spinner fa-spin"></i> Starting live MTR stream to <code>' + esc(target) + '</code> (ephemeral — not saved)...</div>';

            const targetHref = '{{ route('mtr_plugin.target.show') }}?target=' + encodeURIComponent(target);
            while (fleetLiveActive) {
                fleetLiveAbort = new AbortController();
                try {
                    const res = await fetch('{{ route('mtr_plugin.run') }}', {
                        method: 'POST',
                        signal: fleetLiveAbort.signal,
                        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                        body: JSON.stringify({
                            vantage: document.getElementById('fleet-vantage').value,
                            target: target,
                            protocol: document.getElementById('fleet-protocol').value,
                            count: 1,
                            resolve_dns: fleetLiveTicks === 0,
                            live: true,
                            save: false
                        })
                    });
                    const data = await res.json();
                    if (!fleetLiveActive) break;
                    if (!res.ok || !data.ok) throw new Error(data.error || 'Live tick failed');
                    fleetLiveTicks++;
                    let maxHn = Math.max(0, ...Object.keys(fleetLiveHops).map(Number));
                    (data.hops || []).forEach(h => {
                        const hn = Number(h.hop || 0);
                        if (hn <= 0) return;
                        maxHn = Math.max(maxHn, hn);
                        if (!fleetLiveHops[hn]) {
                            fleetLiveHops[hn] = { hop: hn, host: h.host || '???', ip: h.ip || '', owner: h.owner_label || '', snt: 0, recv: 0, lost: 0, last: 0, mean: 0, m2: 0, best: null, wrst: null };
                        }
                        const st = fleetLiveHops[hn];
                        if (h.ip && !st.ip) { st.host = h.host || st.host; st.ip = h.ip; st.owner = h.owner_label || st.owner; }
                        const rtt = Number(h.last || h.avg || 0);
                        const ok = !h.is_timeout && Number(h.loss || 0) < 100 && rtt > 0;
                        st.snt += 1;
                        if (ok) {
                            st.recv += 1;
                            st.last = rtt;
                            const d = rtt - st.mean;
                            st.mean += d / st.recv;
                            st.m2 += d * (rtt - st.mean);
                            st.best = st.best === null ? rtt : Math.min(st.best, rtt);
                            st.wrst = st.wrst === null ? rtt : Math.max(st.wrst, rtt);
                        } else {
                            st.lost += 1;
                        }
                    });

                    let rowsHtml = '';
                    for (let hn = 1; hn <= maxHn; hn++) {
                        const st = fleetLiveHops[hn];
                        if (!st) continue;
                        const loss = st.snt > 0 ? (st.lost / st.snt) * 100 : 0;
                        const stdev = st.recv > 1 ? Math.sqrt(st.m2 / st.recv) : 0;
                        rowsHtml += '<tr>' +
                            '<td>' + st.hop + '.</td>' +
                            '<td>' + esc(st.recv === 0 ? '(waiting for reply)' : st.host) + (st.ip && st.ip !== st.host ? ' <span style="opacity:0.65;">(' + esc(st.ip) + ')</span>' : '') + '</td>' +
                            '<td style="opacity:0.8;">' + esc(st.owner) + '</td>' +
                            '<td class="text-right" style="' + (loss > 0 ? 'color:#f87171;font-weight:700;' : '') + '">' + loss.toFixed(1) + '%</td>' +
                            '<td class="text-right">' + st.snt + '</td>' +
                            '<td class="text-right">' + (st.recv ? st.last.toFixed(1) : '—') + '</td>' +
                            '<td class="text-right"><strong>' + (st.recv ? st.mean.toFixed(1) : '—') + '</strong></td>' +
                            '<td class="text-right">' + (st.best !== null ? st.best.toFixed(1) : '—') + '</td>' +
                            '<td class="text-right">' + (st.wrst !== null ? st.wrst.toFixed(1) : '—') + '</td>' +
                            '<td class="text-right">' + (st.recv > 1 ? stdev.toFixed(1) : '0.0') + '</td>' +
                            '</tr>';
                    }

                    out.innerHTML = '<div style="background:#0f172a;color:#e2e8f0;border-radius:6px;padding:12px 14px;font-family:monospace;font-size:12px;">' +
                        '<div style="display:flex;justify-content:space-between;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:8px;border-bottom:1px solid #334155;padding-bottom:6px;">' +
                        '<span><span style="color:#4ade80;">● LIVE</span> ' + esc(data.vantage_name || 'local') + ' → <strong>' + esc(data.target || target) + '</strong> (' + esc(String(data.protocol || 'icmp').toUpperCase()) + ') · Snt: ' + fleetLiveTicks + ' <span style="opacity:0.65;">(not saved)</span></span>' +
                        '<span style="display:flex;gap:6px;">' +
                        '<button type="button" id="fleet-live-reset" class="btn btn-xs btn-default"><i class="fa fa-undo"></i> Reset Stats</button>' +
                        '<a href="' + targetHref + '" class="btn btn-xs btn-primary"><i class="fa fa-external-link"></i> Open Workspace</a>' +
                        '</span></div>' +
                        '<table class="table table-condensed" style="margin:0;color:#e2e8f0;background:transparent;">' +
                        '<thead><tr style="color:#94a3b8;border-bottom:1px solid #334155;"><th>#</th><th>Host</th><th>Owner</th><th class="text-right">Loss%</th><th class="text-right">Snt</th><th class="text-right">Last</th><th class="text-right">Avg</th><th class="text-right">Best</th><th class="text-right">Wrst</th><th class="text-right">StDev</th></tr></thead>' +
                        '<tbody>' + rowsHtml + '</tbody></table></div>';
                    document.getElementById('fleet-live-reset')?.addEventListener('click', () => { fleetLiveTicks = 0; fleetLiveHops = {}; });
                } catch (err) {
                    if (!fleetLiveActive || err.name === 'AbortError') break;
                    out.innerHTML = '<div class="alert alert-danger">Live stream error: ' + esc(err.message) + '</div>';
                    stopFleetLive();
                    break;
                }
                if (fleetLiveActive) {
                    await new Promise(r => setTimeout(r, 350));
                }
            }
        });
        window.addEventListener('beforeunload', stopFleetLive);
    }

    const allVantageIds = @json(array_map(static fn (array $v): string => (string) $v['id'], $vantages));
    const defaultCount = {{ (int) $defaultCount }};

    async function triggerRowRun(btnEl, reloadAfter, onProgress) {
        const orig = btnEl.innerHTML;
        btnEl.disabled = true;

        const isAll = btnEl.dataset.vantage === '__all__' && allVantageIds.length > 1;
        const vantagesToRun = isAll ? allVantageIds : [btnEl.dataset.vantage || 'local'];
        const total = vantagesToRun.length;
        let completed = 0;
        const estMs = Math.max(2500, defaultCount * 1050);
        const startTs = Date.now();

        const updatePct = () => {
            const timePct = Math.min(92, Math.floor(((Date.now() - startTs) / estMs) * 92));
            const donePct = Math.floor((completed / total) * 100);
            const pct = completed >= total ? 100 : Math.max(donePct, Math.min(95, Math.round(donePct + (timePct / total))));
            btnEl.innerHTML = '<i class="fa fa-spinner fa-spin"></i> ' + pct + '%';
            if (typeof onProgress === 'function') onProgress(pct);
        };

        updatePct();
        const timer = setInterval(updatePct, 250);

        try {
            let anyOk = false;
            await Promise.all(vantagesToRun.map(async (vid) => {
                const res = await fetch(btnEl.dataset.url, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify({
                        target: btnEl.dataset.target,
                        label: btnEl.dataset.label || '',
                        vantage: vid,
                        protocol: btnEl.dataset.protocol || '{{ $defaultProtocol }}',
                        count: defaultCount,
                        save: true
                    })
                });
                if (res.ok) anyOk = true;
                completed++;
                updatePct();
            }));

            clearInterval(timer);
            if (!anyOk) throw new Error('All pollers failed');
            btnEl.innerHTML = '<i class="fa fa-check text-success"></i> 100%';
            if (typeof onProgress === 'function') onProgress(100);
            if (reloadAfter) {
                setTimeout(() => window.location.reload(), 250);
                return;
            }
        } catch (e) {
            clearInterval(timer);
            btnEl.innerHTML = '<i class="fa fa-times text-danger"></i>';
            setTimeout(() => { btnEl.innerHTML = orig; btnEl.disabled = false; }, 2000);
        }
    }

    document.querySelectorAll('.fleet-row-run').forEach(b => {
        b.addEventListener('click', () => triggerRowRun(b, true, null));
    });

    const runAllBtn = document.getElementById('fleet-run-all-btn');
    if (runAllBtn) {
        runAllBtn.addEventListener('click', async () => {
            const matrixBtns = Array.from(document.querySelectorAll('.fleet-matrix-run'));
            const targets = matrixBtns.length
                ? matrixBtns
                : Array.from(document.querySelectorAll('.fleet-row-run')).filter(b => b.dataset.vantage !== '__all__');
            if (!targets.length) return;
            runAllBtn.disabled = true;
            for (let i = 0; i < targets.length; i++) {
                await triggerRowRun(targets[i], false, (rowPct) => {
                    const overall = Math.min(99, Math.round(((i * 100 + rowPct) / (targets.length * 100)) * 100));
                    runAllBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> ' + overall + '% (' + (i + 1) + '/' + targets.length + ')';
                });
            }
            runAllBtn.innerHTML = '<i class="fa fa-check"></i> 100%';
            setTimeout(() => window.location.reload(), 250);
        });
    }
})();
</script>
@endsection

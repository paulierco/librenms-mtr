@extends('layouts.librenmsv1')

@section('title', 'MTR — Global Network Health Map')

@section('content')
@php
    $summary = $mapData['summary'] ?? [];
    $nodes = $mapData['nodes'] ?? [];
    $links = $mapData['links'] ?? [];
    $availableIsps = $mapData['available_isps'] ?? [];
    $winOpts = [60 => '1h', 180 => '3h', 1440 => '24h', 0 => 'All'];
@endphp

<style>
.mtr-map-canvas { background: #0f131a; border-radius: 10px; padding: 14px 16px; border: 1px solid rgba(255,255,255,0.08); color: #e5e7eb; margin-bottom: 14px; }
.mtr-map-node { cursor: pointer; transition: transform 0.15s; }
.mtr-map-node:hover { opacity: 0.92; }
.mtr-map-pill { display: inline-block; padding: 3px 10px; border-radius: 12px; font-size: 11px; font-weight: 600; }
.mtr-pill-ok { background: rgba(34,197,94,0.2); color: #86efac; }
.mtr-pill-deg { background: rgba(245,158,11,0.22); color: #fcd34d; }
.mtr-pill-crit { background: rgba(239,68,68,0.22); color: #fca5a5; }
.mtr-pill-probe { background: rgba(59,130,246,0.22); color: #93c5fd; }
</style>

<div class="container-fluid" id="mtr-map-root"
     data-run-url="{{ route('mtr_plugin.run') }}"
     data-csrf="{{ csrf_token() }}"
     style="margin-top: 10px;">

    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
        <div>
            <h3 style="margin: 0;"><i class="fa fa-map"></i> Global Network Health Map</h3>
            <small style="opacity: 0.78;">LibreNMS location coordinates integrated with live MTR inter-region WAN latency, regional incidents, ISP filtering, and source-to-destination testing.</small>
        </div>
        <div style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
            <form method="GET" action="{{ route('mtr_plugin.map') }}" class="form-inline" style="display: flex; gap: 6px; margin: 0;">
                <input type="hidden" name="window" value="{{ (int) $window }}">
                <select name="isp" class="form-control input-sm" onchange="this.form.submit()" title="Filter map & WAN circuits by transit ISP / ASN">
                    <option value="">All ISPs / Carriers</option>
                    @foreach ($availableIsps as $asnKey => $asnLabel)
                        <option value="{{ $asnKey }}" {{ $ispFilter === $asnKey ? 'selected' : '' }}>{{ $asnLabel }}</option>
                    @endforeach
                </select>
            </form>
            <div class="btn-group btn-group-sm">
                @foreach ($winOpts as $wVal => $wLabel)
                    <a href="{{ route('mtr_plugin.map', ['window' => $wVal, 'isp' => $ispFilter]) }}" class="btn btn-default {{ (int) $window === (int) $wVal ? 'active' : '' }}">{{ $wLabel }}</a>
                @endforeach
            </div>
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left"></i> Fleet</a>
            <a href="{{ route('mtr_plugin.incidents') }}" class="btn btn-default btn-sm"><i class="fa fa-sitemap"></i> Incidents</a>
            <a href="{{ route('mtr_plugin.hops') }}" class="btn btn-default btn-sm"><i class="fa fa-share-alt"></i> Hops</a>
        </div>
    </div>

    <div class="row" style="margin-bottom: 12px;">
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Sites (Mapped with Coordinates)</small><h3 style="margin: 4px 0 0 0;">{{ (int) ($summary['total_sites'] ?? 0) }} <small style="font-size: 12px; opacity: 0.7;">({{ (int) ($summary['mapped_sites'] ?? 0) }} mapped)</small></h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Affected Sites</small><h3 style="margin: 4px 0 0 0; color: {{ ($summary['degraded_sites'] ?? 0) > 0 ? '#d9534f' : '#5cb85c' }};">{{ (int) ($summary['degraded_sites'] ?? 0) }}</h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Affected WAN Circuits</small><h3 style="margin: 4px 0 0 0; color: {{ ($summary['affected_circuits'] ?? 0) > 0 ? '#f0ad4e' : '#5cb85c' }};">{{ (int) ($summary['affected_circuits'] ?? 0) }} <small style="font-size: 12px; opacity: 0.7;">/ {{ (int) ($summary['total_circuits'] ?? 0) }}</small></h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Regional Incidents</small><h3 style="margin: 4px 0 0 0; color: {{ ($summary['active_incidents'] ?? 0) > 0 ? '#d9534f' : '#5cb85c' }};">{{ (int) ($summary['active_incidents'] ?? 0) }}</h3></div></div></div>
    </div>

    {{-- Interactive World Health Map + Location Inspector --}}
    <div class="row">
        <div class="col-md-8">
            <div class="mtr-map-canvas">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px; flex-wrap: wrap; gap: 6px;">
                    <strong style="font-size: 13px;"><i class="fa fa-globe"></i> Inter-Region WAN Health &amp; Probe Topology</strong>
                    <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                        <span class="mtr-map-pill mtr-pill-ok">Healthy</span>
                        <span class="mtr-map-pill mtr-pill-deg">Degraded</span>
                        <span class="mtr-map-pill mtr-pill-crit">Critical</span>
                        <span class="mtr-map-pill mtr-pill-probe">Probe</span>
                    </div>
                </div>

                <svg viewBox="0 0 1000 480" style="width: 100%; height: auto; display: block; border-radius: 6px; background: #0b0f16;">
                    {{-- Subtle lat/lng grid lines --}}
                    <line x1="0" y1="240" x2="1000" y2="240" stroke="rgba(255,255,255,0.05)" stroke-dasharray="3,4" />
                    <line x1="500" y1="0" x2="500" y2="480" stroke="rgba(255,255,255,0.05)" stroke-dasharray="3,4" />

                    {{-- Stylized air-gapped continent silhouettes --}}
                    <g fill="#1c2331" stroke="#334155" stroke-width="1.2">
                        {{-- North America --}}
                        <polygon points="85,85 165,65 255,80 295,125 265,175 215,205 190,235 155,215 110,165" />
                        {{-- South America --}}
                        <polygon points="225,245 280,255 320,305 295,385 260,435 235,395 215,315" />
                        {{-- Europe --}}
                        <polygon points="445,75 515,65 565,85 555,145 505,160 455,150 435,115" />
                        {{-- Africa --}}
                        <polygon points="455,175 545,170 590,225 570,320 520,385 480,340 445,245" />
                        {{-- Asia --}}
                        <polygon points="565,70 725,65 845,105 870,165 815,220 745,255 670,245 610,205 560,150" />
                        {{-- Australia --}}
                        <polygon points="770,315 865,305 895,365 855,405 780,385" />
                    </g>

                    {{-- WAN Circuit Arcs (Probe -> Branch) --}}
                    @foreach ($links as $lnk)
                        @if (! empty($lnk['drawable']))
                            @php
                                $x1 = (float) $lnk['x1'];
                                $y1 = (float) $lnk['y1'];
                                $x2 = (float) $lnk['x2'];
                                $y2 = (float) $lnk['y2'];
                                $cx = ($x1 + $x2) / 2.0;
                                $cy = min($y1, $y2) - max(25.0, abs($x2 - $x1) * 0.16);
                                $lCol = $lnk['status'] === 'critical' ? '#ef4444' : ($lnk['status'] === 'degraded' ? '#f59e0b' : '#22c55e');
                            @endphp
                            <path d="M {{ $x1 }} {{ $y1 }} Q {{ round($cx, 1) }} {{ round($cy, 1) }} {{ $x2 }} {{ $y2 }}"
                                  fill="none" stroke="{{ $lCol }}" stroke-width="{{ $lnk['status'] !== 'healthy' ? '2.6' : '1.8' }}" stroke-opacity="0.82">
                                <title>{{ $lnk['source_name'] }} → {{ $lnk['target_name'] }}: {{ number_format((float) $lnk['avg_rtt_ms'], 1) }} ms avg, {{ number_format((float) $lnk['avg_loss_pct'], 1) }}% loss ({{ (int) $lnk['paths_count'] }} path(s))</title>
                            </path>
                        @endif
                    @endforeach

                    {{-- Site & Probe Markers --}}
                    @foreach ($nodes as $n)
                        @if (! empty($n['has_coords']))
                            @php
                                $nx = (float) $n['x'];
                                $ny = (float) $n['y'];
                                $isProbe = ($n['kind'] === 'probe');
                                $nCol = $isProbe
                                    ? '#3b82f6'
                                    : ($n['status'] === 'critical' ? '#ef4444' : ($n['status'] === 'degraded' ? '#f59e0b' : '#22c55e'));
                                $hasInc = ! empty($n['active_incidents']);
                            @endphp
                            <g class="mtr-map-node" data-node-id="{{ $n['id'] }}">
                                @if ($hasInc)
                                    <circle cx="{{ $nx }}" cy="{{ $ny }}" r="15" fill="none" stroke="#ef4444" stroke-width="2" stroke-opacity="0.55" />
                                @endif
                                <circle cx="{{ $nx }}" cy="{{ $ny }}" r="{{ $isProbe ? '8' : '7' }}" fill="{{ $nCol }}" stroke="#ffffff" stroke-width="2" />
                                <text x="{{ $nx }}" y="{{ $ny - 12 }}" text-anchor="middle" fill="#e5e7eb" font-size="11" font-weight="600">{{ mb_strimwidth((string) $n['name'], 0, 18, '…') }}</text>
                                <title>{{ $n['name'] }} ({{ ucfirst($n['kind']) }}) — {{ strtoupper($n['status']) }} · {{ number_format((float) $n['availability_pct'], 1) }}% avail · {{ number_format((float) $n['avg_rtt_ms'], 1) }} ms avg</title>
                            </g>
                        @endif
                    @endforeach
                </svg>

                @if (($summary['mapped_sites'] ?? 0) === 0)
                    <div style="margin-top: 8px; font-size: 11.5px; color: #9ca3af;">
                        <i class="fa fa-info-circle"></i> Tip: Set latitude/longitude on your LibreNMS <strong>Locations</strong> (<em>Devices → Geo Locations</em>) to plot sites on the world map. All sites remain inspectable in the table below.
                    </div>
                @endif
            </div>

            {{-- Source-to-Destination Quick Test Bar --}}
            <div class="panel panel-default">
                <div class="panel-heading"><strong><i class="fa fa-play"></i> Source-to-Destination Quick MTR Test</strong></div>
                <div class="panel-body">
                    <div class="form-inline" style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                        <select id="map-src-vantage" class="form-control input-sm">
                            @foreach ($vantages as $v)
                                <option value="{{ $v['id'] }}">{{ $v['name'] }}</option>
                            @endforeach
                        </select>
                        <span style="opacity: 0.65;">→</span>
                        <input type="text" id="map-dst-target" class="form-control input-sm" placeholder="Select a site or enter IP/hostname" style="min-width: 220px;">
                        <button type="button" id="map-run-btn" class="btn btn-primary btn-sm"><i class="fa fa-play"></i> Run MTR</button>
                    </div>
                    <div id="map-run-result" style="margin-top: 8px; font-size: 12px; display: none;"></div>
                </div>
            </div>
        </div>

        {{-- Clicked Location Inspector Panel --}}
        <div class="col-md-4">
            <div class="panel panel-default" id="mtr-site-inspector">
                <div class="panel-heading"><strong><i class="fa fa-map-marker"></i> Location Inspector</strong></div>
                <div class="panel-body" id="mtr-site-inspector-body" style="font-size: 12.5px;">
                    <p class="text-muted" style="margin: 0;">Click any probe or branch marker on the map (or any row in the Sites table below) to inspect its WAN performance, availability, monitoring history, and active incidents.</p>
                </div>
            </div>
        </div>
    </div>

    {{-- All Monitored Sites & Availability Table --}}
    <div class="panel panel-default">
        <div class="panel-heading"><strong>Monitored Sites &amp; Probe Locations ({{ count($nodes) }})</strong></div>
        <div class="table-responsive">
            <table class="table table-condensed table-hover table-striped" style="margin-bottom: 0; font-size: 12px;">
                <thead>
                    <tr>
                        <th>Location / Site</th>
                        <th>Type</th>
                        <th>Status</th>
                        <th class="text-right">Availability</th>
                        <th class="text-right">Avg RTT</th>
                        <th class="text-right">Avg Loss</th>
                        <th class="text-right">Devices</th>
                        <th>Active Incidents</th>
                        <th>Coordinates</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($nodes as $n)
                        @php
                            $st = (string) ($n['status'] ?? 'healthy');
                            $stCls = $st === 'critical' ? 'label-danger' : ($st === 'degraded' ? 'label-warning' : 'label-success');
                        @endphp
                        <tr class="mtr-map-node" data-node-id="{{ $n['id'] }}" style="cursor: pointer;">
                            <td><strong>{{ $n['name'] }}</strong></td>
                            <td><span class="label {{ $n['kind'] === 'probe' ? 'label-primary' : 'label-default' }}">{{ ucfirst($n['kind']) }}</span></td>
                            <td><span class="label {{ $stCls }}">{{ ucfirst($st) }}</span></td>
                            <td class="text-right" style="font-family: monospace;">{{ number_format((float) $n['availability_pct'], 1) }}%</td>
                            <td class="text-right" style="font-family: monospace;">{{ number_format((float) $n['avg_rtt_ms'], 1) }} ms</td>
                            <td class="text-right" style="font-family: monospace;">{{ number_format((float) $n['avg_loss_pct'], 1) }}%</td>
                            <td class="text-right">{{ (int) $n['devices_count'] }}</td>
                            <td>
                                @if (! empty($n['active_incidents']))
                                    <span class="label label-danger">{{ count($n['active_incidents']) }} active</span>
                                @else
                                    <span class="text-muted">None</span>
                                @endif
                            </td>
                            <td style="font-family: monospace; font-size: 11px;">
                                @if (! empty($n['has_coords']))
                                    {{ number_format((float) $n['lat'], 2) }}, {{ number_format((float) $n['lng'], 2) }}
                                @else
                                    <span class="text-muted">Not set</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-center text-muted" style="padding: 24px;">No monitored sites found in the selected window.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

<script>
(function () {
    const root = document.getElementById('mtr-map-root');
    const nodesData = @json($nodes);
    const byId = {};
    nodesData.forEach(n => { byId[n.id] = n; });

    function esc(s) {
        return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
    }

    function showSite(id) {
        const n = byId[id];
        const body = document.getElementById('mtr-site-inspector-body');
        if (!n || !body) return;

        if (n.sample_target) {
            const dstInput = document.getElementById('map-dst-target');
            if (dstInput) dstInput.value = n.sample_target;
        }

        let html = '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">' +
            '<div><strong style="font-size:15px;">' + esc(n.name) + '</strong><div style="font-size:11px;opacity:0.7;">' + esc(n.kind.toUpperCase()) +
            (n.has_coords ? (' · ' + Number(n.lat).toFixed(2) + ', ' + Number(n.lng).toFixed(2)) : '') + '</div></div>' +
            '<span class="label ' + (n.status === 'critical' ? 'label-danger' : (n.status === 'degraded' ? 'label-warning' : 'label-success')) + '">' + esc(n.status.toUpperCase()) + '</span></div>';

        html += '<div class="row" style="margin-bottom:10px;text-align:center;">' +
            '<div class="col-xs-4"><small class="text-muted">Availability</small><div style="font-weight:700;font-size:15px;">' + Number(n.availability_pct || 0).toFixed(1) + '%</div></div>' +
            '<div class="col-xs-4"><small class="text-muted">Avg RTT</small><div style="font-weight:700;font-size:15px;">' + Number(n.avg_rtt_ms || 0).toFixed(1) + ' ms</div></div>' +
            '<div class="col-xs-4"><small class="text-muted">Avg Loss</small><div style="font-weight:700;font-size:15px;color:' + (Number(n.avg_loss_pct || 0) > 0 ? '#d9534f' : '#5cb85c') + ';">' + Number(n.avg_loss_pct || 0).toFixed(1) + '%</div></div></div>';

        if (Array.isArray(n.active_incidents) && n.active_incidents.length > 0) {
            html += '<div class="alert alert-danger" style="padding:7px 9px;margin-bottom:10px;font-size:11.5px;"><strong>Active Regional Incidents:</strong><ul style="margin:4px 0 0 0;padding-left:16px;">' +
                n.active_incidents.map(inc => '<li>' + esc(inc.title) + ' (' + Number(inc.avg_loss_pct || 0).toFixed(1) + '% loss)</li>').join('') +
                '</ul></div>';
        }

        if (Array.isArray(n.recent_paths) && n.recent_paths.length > 0) {
            html += '<div style="font-weight:600;margin-bottom:4px;">WAN Performance &amp; History (' + n.recent_paths.length + ')</div>' +
                '<div style="max-height:240px;overflow-y:auto;"><table class="table table-condensed" style="font-size:11.5px;margin-bottom:0;"><thead><tr><th>Device</th><th>Probe</th><th>RTT</th><th>Loss</th></tr></thead><tbody>' +
                n.recent_paths.map(p => {
                    const href = p.device_id ? ('/device/' + p.device_id + '/mtr') : ('/plugin/mtr/target?target=' + encodeURIComponent(p.target));
                    return '<tr><td><a href="' + href + '">' + esc(p.hostname) + '</a></td><td>' + esc(p.probe) + '</td><td style="font-family:monospace;">' + Number(p.avg_rtt).toFixed(1) + 'ms</td><td style="font-family:monospace;color:' + (p.loss > 0 ? '#d9534f' : '#5cb85c') + ';">' + Number(p.loss).toFixed(1) + '%</td></tr>';
                }).join('') +
                '</tbody></table></div>';
        } else {
            html += '<div class="text-muted" style="font-size:11.5px;">No recent MTR paths recorded for this location.</div>';
        }

        body.innerHTML = html;
    }

    document.querySelectorAll('.mtr-map-node[data-node-id]').forEach(el => {
        el.addEventListener('click', () => showSite(el.dataset.nodeId));
    });

    const runBtn = document.getElementById('map-run-btn');
    const resBox = document.getElementById('map-run-result');
    if (runBtn && resBox && root) {
        runBtn.addEventListener('click', async () => {
            const target = (document.getElementById('map-dst-target')?.value || '').trim();
            const vantage = document.getElementById('map-src-vantage')?.value || 'local';
            if (!target) {
                resBox.style.display = 'block';
                resBox.innerHTML = '<span class="text-warning">Select a site or enter a target IP/hostname first.</span>';
                return;
            }
            runBtn.disabled = true;
            resBox.style.display = 'block';
            resBox.innerHTML = '<i class="fa fa-spinner fa-spin"></i> Running MTR from ' + esc(vantage) + ' → ' + esc(target) + '...';
            try {
                const res = await fetch(root.dataset.runUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf },
                    body: JSON.stringify({ target: target, vantage: vantage, protocol: @json($defaultProtocol), count: @json($defaultCount) })
                });
                const data = await res.json();
                if (res.ok && data.ok) {
                    const s = data.summary || {};
                    resBox.innerHTML = '<span class="text-success"><strong>' + esc(String(s.status || 'healthy').toUpperCase()) + '</strong> — ' +
                        Number(s.avg_rtt || 0).toFixed(1) + ' ms avg · ' + Number(s.end_to_end_loss || 0).toFixed(1) + '% loss · ' + (s.hop_count || 0) + ' hops · ' +
                        '<a href="/plugin/mtr/target?target=' + encodeURIComponent(target) + '">Open Full Trace →</a></span>';
                } else {
                    resBox.innerHTML = '<span class="text-danger">' + esc(data.error || 'Trace failed') + '</span>';
                }
            } catch (e) {
                resBox.innerHTML = '<span class="text-danger">Request failed.</span>';
            } finally {
                runBtn.disabled = false;
            }
        });
    }
})();
</script>
@endsection

@extends('layouts.librenmsv1')

@section('title', 'MTR — Automatic Root Cause Analysis & Correlated Incidents')

@section('content')
@php
    $summary = $rca['summary'] ?? [];
    $incidents = $rca['incidents'] ?? [];
    $winOpts = [
        30 => 'Last 30 min',
        60 => 'Last 1 hour',
        180 => 'Last 3 hours',
        1440 => 'Last 24 hours',
        0 => 'All Latest',
    ];
@endphp

<style>
.mtr-rca-card { border-radius: 8px; border: 1px solid rgba(217,83,79,0.45); background: rgba(15,23,42,0.03); margin-bottom: 18px; overflow: hidden; }
.mtr-rca-head { padding: 12px 16px; border-bottom: 1px solid rgba(128,128,128,0.2); display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; }
.mtr-rca-body { padding: 16px; }
.mtr-rca-diagram-wrap { background: #14181f; border-radius: 8px; padding: 14px 16px; color: #e5e7eb; margin-bottom: 14px; border: 1px solid rgba(255,255,255,0.08); }
.mtr-rca-kpis { display: flex; flex-wrap: wrap; gap: 28px; padding-top: 12px; margin-top: 10px; border-top: 1px solid rgba(255,255,255,0.1); }
.mtr-rca-kpi-lbl { font-size: 11px; color: #9ca3af; text-transform: uppercase; letter-spacing: 0.4px; }
.mtr-rca-kpi-val { font-size: 20px; font-weight: 700; margin-top: 2px; color: #f9fafb; }
.mtr-rca-callout { margin-top: 12px; padding-top: 10px; border-top: 1px solid rgba(255,255,255,0.1); font-size: 12.5px; color: #d1d5db; line-height: 1.5; }
</style>

<div class="container-fluid" style="margin-top: 10px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
        <div>
            <h3 style="margin: 0;"><i class="fa fa-sitemap"></i> Automatic Root Cause Analysis — Correlated Fleet Incidents</h3>
            <small style="opacity: 0.78;">Correlates degraded MTR paths across all monitored devices and pollers to pinpoint shared hops, transit ASNs, isolated probes, and consolidated ServiceNow incident reports.</small>
        </div>
        <div style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
            <div class="btn-group btn-group-sm">
                @foreach ($winOpts as $wVal => $wLabel)
                    <a href="{{ route('mtr_plugin.incidents', ['window' => $wVal]) }}" class="btn btn-default {{ (int) $window === (int) $wVal ? 'active' : '' }}">{{ $wLabel }}</a>
                @endforeach
            </div>
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left"></i> Fleet Overview</a>
            <a href="{{ route('mtr_plugin.sla') }}" class="btn btn-default btn-sm"><i class="fa fa-bar-chart"></i> SLA</a>
            <a href="{{ route('mtr_plugin.jobs') }}" class="btn btn-default btn-sm"><i class="fa fa-tasks"></i> Jobs</a>
        </div>
    </div>

    <div class="row" style="margin-bottom: 14px;">
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Active Incidents</small><h3 style="margin: 4px 0 0 0; color: {{ ($summary['active_incidents'] ?? 0) > 0 ? '#d9534f' : '#5cb85c' }};">{{ (int) ($summary['active_incidents'] ?? 0) }}</h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Affected Sites</small><h3 style="margin: 4px 0 0 0; color: {{ ($summary['affected_sites'] ?? 0) > 0 ? '#f0ad4e' : '#5cb85c' }};">{{ (int) ($summary['affected_sites'] ?? 0) }}</h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Impacted Devices / Targets</small><h3 style="margin: 4px 0 0 0; color: {{ ($summary['affected_devices'] ?? 0) > 0 ? '#d9534f' : '#5cb85c' }};">{{ (int) ($summary['affected_devices'] ?? 0) }}</h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Healthy Paths Analyzed</small><h3 style="margin: 4px 0 0 0; color: #5cb85c;">{{ (int) ($summary['healthy_paths'] ?? 0) }} <small style="font-size: 12px; opacity: 0.7;">/ {{ (int) ($summary['total_snapshots'] ?? 0) }}</small></h3></div></div></div>
    </div>

    @if (count($incidents) === 0)
        <div class="panel panel-success">
            <div class="panel-body text-center" style="padding: 36px 20px;">
                <i class="fa fa-check-circle text-success" style="font-size: 38px;"></i>
                <h4 style="margin-top: 10px;">No Active Correlated Incidents</h4>
                <p class="text-muted" style="max-width: 560px; margin: 0 auto;">
                    All {{ (int) ($summary['total_snapshots'] ?? 0) }} latest path snapshot(s) in the selected window are healthy.
                    Try expanding the time window above (e.g. <strong>Last 24 hours</strong> or <strong>All Latest</strong>) or run scheduled fleet captures.
                </p>
            </div>
        </div>
    @else
        @foreach ($incidents as $idx => $inc)
            @php
                $sev = (string) ($inc['severity'] ?? 'medium');
                $sevClass = $sev === 'critical' ? 'label-danger' : ($sev === 'high' ? 'label-warning' : 'label-info');
                $sites = array_slice((array) ($inc['affected_sites'] ?? []), 0, 5);
                $extraSites = max(0, count((array) ($inc['affected_sites'] ?? [])) - count($sites));
                $susHop = is_array($inc['suspected_hop'] ?? null) ? $inc['suspected_hop'] : null;
                $dests = (array) ($inc['destinations'] ?? []);
                $destLabel = count($dests) === 1 ? (string) $dests[0] : (count($dests).' Target(s)');
                $svgRows = max(1, count($sites) + ($extraSites > 0 ? 1 : 0));
                $svgH = max(160, ($svgRows * 52) + 24);
                $centerY = (int) round($svgH / 2);
                $strokeColor = $sev === 'critical' ? '#ef4444' : ($sev === 'high' ? '#f59e0b' : '#38bdf8');
                $centerTitle = ! empty($inc['isolated_to_single_probe'])
                    ? 'Isolated Probe'
                    : ($susHop !== null && (($susHop['kind'] ?? '') === 'isp' || ! empty($susHop['asn']))
                        ? 'Shared ISP Hop'
                        : 'Shared Network Hop');
                $centerSub = $susHop !== null
                    ? ((string) ($susHop['ip'] ?: $susHop['host']))
                    : (string) (($inc['affected_probes'][0] ?? 'Segment'));
                $centerMetric = number_format((float) ($inc['avg_loss_pct'] ?? 0.0), 1).'% loss · '.number_format((float) ($inc['avg_rtt_ms'] ?? 0.0), 0).' ms';
            @endphp

            <div class="mtr-rca-card">
                <div class="mtr-rca-head">
                    <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
                        <span class="label {{ $sevClass }}" style="text-transform: uppercase;">{{ $sev }}</span>
                        <span style="font-family: monospace; font-size: 12px; opacity: 0.78;">{{ $inc['incident_id'] }}</span>
                        <strong style="font-size: 15px;">{{ $inc['title'] }}</strong>
                        <span class="label label-default" title="Calibrated correlation confidence">{{ (int) $inc['confidence_score'] }}% {{ $inc['confidence_level'] }} confidence</span>
                        @if (! empty($inc['isolated_to_single_probe']))
                            <span class="label label-warning"><i class="fa fa-exclamation-circle"></i> Isolated to 1 Probe</span>
                        @else
                            <span class="label label-info"><i class="fa fa-globe"></i> Multi-Path Correlated</span>
                        @endif
                    </div>
                    <div style="display: flex; gap: 6px; flex-wrap: wrap;">
                        <button type="button" class="btn btn-primary btn-xs mtr-copy-snow" data-target="snow-{{ $idx }}">
                            <i class="fa fa-clipboard"></i> Copy ServiceNow Report
                        </button>
                        <button type="button" class="btn btn-default btn-xs mtr-dl-snow" data-target="snow-{{ $idx }}" data-id="{{ $inc['incident_id'] }}">
                            <i class="fa fa-download"></i> Download .txt
                        </button>
                    </div>
                </div>

                <div class="mtr-rca-body">
                    {{-- Visual Correlated Incident Diagram --}}
                    <div class="mtr-rca-diagram-wrap">
                        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                            <span style="display: inline-block; padding: 2px 9px; border-radius: 12px; font-size: 11px; font-weight: 600; background: rgba(239,68,68,0.2); color: #fca5a5;">Active incident</span>
                            <span style="font-size: 11px; color: #9ca3af;">Detected {{ $inc['detected_at'] }}</span>
                        </div>

                        <div style="overflow-x: auto;">
                            <svg viewBox="0 0 820 {{ $svgH }}" style="width: 100%; max-width: 820px; height: auto; display: block;">
                                {{-- Left Site Nodes + Curved Links to Center Shared Hop --}}
                                @foreach ($sites as $sIdx => $siteName)
                                    @php
                                        $nodeY = 20 + ($sIdx * 52);
                                        $midY = $nodeY + 20;
                                    @endphp
                                    <path d="M 200 {{ $midY }} C 265 {{ $midY }}, 265 {{ $centerY }}, 320 {{ $centerY }}" fill="none" stroke="{{ $strokeColor }}" stroke-width="2.5" stroke-opacity="0.88" />
                                    <rect x="16" y="{{ $nodeY }}" width="184" height="40" rx="8" fill="#1f2937" stroke="#4b5563" stroke-width="1.4" />
                                    <text x="108" y="{{ $nodeY + 25 }}" text-anchor="middle" fill="#f3f4f6" font-size="13" font-weight="600">{{ mb_strimwidth((string) $siteName, 0, 22, '…') }}</text>
                                @endforeach

                                @if ($extraSites > 0)
                                    @php
                                        $nodeY = 20 + (count($sites) * 52);
                                        $midY = $nodeY + 20;
                                    @endphp
                                    <path d="M 200 {{ $midY }} C 265 {{ $midY }}, 265 {{ $centerY }}, 320 {{ $centerY }}" fill="none" stroke="{{ $strokeColor }}" stroke-width="2" stroke-dasharray="5,4" />
                                    <rect x="16" y="{{ $nodeY }}" width="184" height="40" rx="8" fill="#1f2937" stroke="#4b5563" stroke-width="1.2" stroke-dasharray="4,3" />
                                    <text x="108" y="{{ $nodeY + 25 }}" text-anchor="middle" fill="#9ca3af" font-size="12">+{{ $extraSites }} more site(s)</text>
                                @endif

                                {{-- Center -> Right Destination Link --}}
                                <line x1="556" y1="{{ $centerY }}" x2="616" y2="{{ $centerY }}" stroke="{{ $strokeColor }}" stroke-width="2.5" />

                                {{-- Center Highlighted Shared Degraded Hop --}}
                                <rect x="320" y="{{ $centerY - 40 }}" width="236" height="80" rx="10" fill="rgba(185,28,28,0.28)" stroke="{{ $strokeColor }}" stroke-width="2" />
                                <text x="438" y="{{ $centerY - 14 }}" text-anchor="middle" fill="#fca5a5" font-size="14" font-weight="700">{{ $centerTitle }}</text>
                                <text x="438" y="{{ $centerY + 6 }}" text-anchor="middle" fill="#f3f4f6" font-size="12" font-family="monospace">{{ mb_strimwidth($centerSub, 0, 28, '…') }}</text>
                                <text x="438" y="{{ $centerY + 26 }}" text-anchor="middle" fill="#f87171" font-size="12" font-weight="600">{{ $centerMetric }}</text>

                                {{-- Right Destination / Datacenter Box --}}
                                <rect x="616" y="{{ $centerY - 30 }}" width="188" height="60" rx="8" fill="#1f2937" stroke="#4b5563" stroke-width="1.4" />
                                <text x="710" y="{{ $centerY - 4 }}" text-anchor="middle" fill="#f3f4f6" font-size="13" font-weight="600">{{ mb_strimwidth($destLabel, 0, 22, '…') }}</text>
                                <text x="710" y="{{ $centerY + 16 }}" text-anchor="middle" fill="#9ca3af" font-size="11">{{ (int) $inc['affected_devices_count'] }} impacted device(s)</text>
                            </svg>
                        </div>

                        <div class="mtr-rca-kpis">
                            <div>
                                <div class="mtr-rca-kpi-lbl">Affected sites</div>
                                <div class="mtr-rca-kpi-val">{{ (int) $inc['affected_sites_count'] }}</div>
                            </div>
                            <div>
                                <div class="mtr-rca-kpi-lbl">Devices</div>
                                <div class="mtr-rca-kpi-val">{{ (int) $inc['affected_devices_count'] }}</div>
                            </div>
                            <div>
                                <div class="mtr-rca-kpi-lbl">Packet loss</div>
                                <div class="mtr-rca-kpi-val" style="color: #f87171;">{{ number_format((float) $inc['avg_loss_pct'], 1) }}%</div>
                            </div>
                            <div>
                                <div class="mtr-rca-kpi-lbl">Avg RTT</div>
                                <div class="mtr-rca-kpi-val">{{ number_format((float) $inc['avg_rtt_ms'], 1) }} ms</div>
                            </div>
                            @if (! empty($inc['common_asns']))
                                <div>
                                    <div class="mtr-rca-kpi-lbl">Common ASN / Provider</div>
                                    <div class="mtr-rca-kpi-val" style="font-size: 14px; margin-top: 6px;">{{ $inc['common_asns'][0]['provider'] ?? $inc['common_asns'][0]['asn'] }}</div>
                                </div>
                            @endif
                        </div>

                        <div class="mtr-rca-callout">
                            <strong>Suspected root cause:</strong> {{ $inc['root_cause_summary'] }}
                        </div>
                    </div>

                    {{-- Common Hops & Impacted Devices Tables --}}
                    <div class="row">
                        <div class="col-md-5">
                            <h5 style="margin-top: 0;"><strong>Common Hops &amp; ASNs</strong></h5>
                            <div class="table-responsive">
                                <table class="table table-condensed table-striped" style="font-size: 12px; margin-bottom: 10px;">
                                    <thead>
                                        <tr><th>Hop</th><th>Host / IP</th><th>Owner / ASN</th><th>Paths</th><th>Loss</th></tr>
                                    </thead>
                                    <tbody>
                                        @foreach ((array) ($inc['common_hops'] ?? []) as $ch)
                                            <tr>
                                                <td>#{{ (int) ($ch['hop_index'] ?? 0) }}</td>
                                                <td style="font-family: monospace;">
                                                    @if (! empty($ch['ip']) && filter_var($ch['ip'], FILTER_VALIDATE_IP) !== false)
                                                        <a href="{{ route('mtr_plugin.hops.show', ['ip' => $ch['ip']]) }}">{{ $ch['ip'] }}</a>
                                                    @else
                                                        {{ $ch['ip'] ?: $ch['host'] }}
                                                    @endif
                                                </td>
                                                <td>{{ $ch['owner_label'] !== '' ? $ch['owner_label'] : ($ch['asn'] ?: '—') }}</td>
                                                <td>{{ (int) ($ch['count'] ?? 0) }}</td>
                                                <td style="color: {{ (float) ($ch['avg_loss'] ?? 0) > 0 ? '#d9534f' : '#5cb85c' }};">{{ number_format((float) ($ch['avg_loss'] ?? 0), 1) }}%</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>

                        <div class="col-md-7">
                            <h5 style="margin-top: 0;"><strong>Impacted Devices &amp; Sites ({{ (int) $inc['affected_devices_count'] }})</strong></h5>
                            <div class="table-responsive" style="max-height: 240px; overflow-y: auto;">
                                <table class="table table-condensed table-striped" style="font-size: 12px; margin-bottom: 10px;">
                                    <thead>
                                        <tr><th>Device / Target</th><th>Site</th><th>Probe</th><th>Status</th><th>Loss</th><th>Avg RTT</th></tr>
                                    </thead>
                                    <tbody>
                                        @foreach ((array) ($inc['affected_devices'] ?? []) as $d)
                                            <tr>
                                                <td>
                                                    @if (! empty($d['device_id']))
                                                        <a href="{{ route('device.mtr', ['device' => $d['device_id']]) }}">{{ $d['hostname'] }}</a>
                                                    @else
                                                        <a href="{{ route('mtr_plugin.target.show', ['target' => $d['target'], 'label' => $d['hostname']]) }}">{{ $d['hostname'] }}</a>
                                                    @endif
                                                    <small style="opacity: 0.7; font-family: monospace;">({{ $d['target'] }})</small>
                                                </td>
                                                <td>{{ $d['site'] }}</td>
                                                <td>{{ $d['vantage_name'] }}</td>
                                                <td><span class="label {{ $d['status'] === 'unreachable' || $d['status'] === 'degraded' ? 'label-danger' : 'label-warning' }}">{{ strtoupper($d['status']) }}</span></td>
                                                <td>{{ number_format((float) $d['loss'], 1) }}%</td>
                                                <td>{{ number_format((float) $d['avg_rtt'], 1) }} ms</td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>

                    <details style="margin-top: 6px;">
                        <summary style="cursor: pointer; font-size: 12px; font-weight: 600;"><i class="fa fa-file-text-o"></i> Consolidated ServiceNow Incident Report Preview</summary>
                        <pre id="snow-{{ $idx }}" style="margin-top: 8px; font-size: 11px; max-height: 260px; overflow: auto;">{{ $inc['servicenow_report'] }}</pre>
                    </details>
                </div>
            </div>
        @endforeach
    @endif
</div>

<script>
(function () {
    document.querySelectorAll('.mtr-copy-snow').forEach(btn => {
        btn.addEventListener('click', async () => {
            const el = document.getElementById(btn.dataset.target);
            if (!el) return;
            try {
                if (navigator.clipboard && navigator.clipboard.writeText) {
                    await navigator.clipboard.writeText(el.textContent || '');
                }
                const orig = btn.innerHTML;
                btn.innerHTML = '<i class="fa fa-check"></i> Copied!';
                setTimeout(() => { btn.innerHTML = orig; }, 1600);
            } catch (e) {}
        });
    });

    document.querySelectorAll('.mtr-dl-snow').forEach(btn => {
        btn.addEventListener('click', () => {
            const el = document.getElementById(btn.dataset.target);
            if (!el) return;
            const blob = new Blob([el.textContent || ''], { type: 'text/plain;charset=utf-8' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = (btn.dataset.id || 'mtr-incident') + '-servicenow.txt';
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
        });
    });
})();
</script>
@endsection

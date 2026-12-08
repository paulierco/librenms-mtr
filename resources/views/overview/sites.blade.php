@extends('layouts.librenmsv1')

@section('title', 'MTR — Site Troubleshooting Workspace')

@section('content')
<div class="container-fluid" style="padding: 12px 18px 28px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 14px;">
        <div>
            <h3 style="margin: 0;"><i class="fa fa-building"></i> Site Troubleshooting Workspace</h3>
            <small class="text-muted">Per-location plant &amp; branch triage combining LibreNMS inventory, switch interfaces, alerts, config changes &amp; MTR diagnostics</small>
        </div>
        <div style="display: flex; gap: 6px; flex-wrap: wrap;">
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left"></i> Fleet Overview</a>
            <a href="{{ route('mtr_plugin.incidents') }}" class="btn btn-default btn-sm"><i class="fa fa-sitemap"></i> Incidents</a>
            <a href="{{ route('mtr_plugin.map') }}" class="btn btn-default btn-sm"><i class="fa fa-map"></i> Health Map</a>
            <a href="{{ route('mtr_plugin.hops') }}" class="btn btn-default btn-sm"><i class="fa fa-share-alt"></i> Hop Explorer</a>
        </div>
    </div>

    <div class="panel panel-default" style="margin-bottom: 14px;">
        <div class="panel-body" style="padding: 12px 14px;">
            <form method="GET" action="{{ route('mtr_plugin.sites') }}" class="form-inline" style="display: flex; flex-wrap: wrap; gap: 8px; align-items: center;">
                <label for="mtr-site-search" style="margin: 0;"><i class="fa fa-search"></i> Filter locations ({{ count($locations) }}):</label>
                <input type="text" id="mtr-site-search" class="form-control input-sm" placeholder="Type plant / city / country..." style="min-width: 220px;">
                <select name="location_id" id="mtr-site-select" class="form-control input-sm" style="min-width: 300px; max-width: 460px;">
                    @forelse ($locations as $loc)
                        <option value="{{ (int) $loc['id'] }}" @if ((int) $loc['id'] === (int) $selectedId) selected @endif>
                            {{ $loc['location'] }} ({{ (int) $loc['device_count'] }} devices{{ (int) $loc['down_count'] > 0 ? ' · '.(int) $loc['down_count'].' down' : '' }})
                        </option>
                    @empty
                        <option value="">No LibreNMS locations found</option>
                    @endforelse
                </select>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-folder-open-o"></i> Open Site</button>
            </form>
        </div>
    </div>

    @if ($workspace === null)
        <div class="alert alert-info">Select a LibreNMS location above to inspect its LAN/WAN topology, interfaces, alerts, configuration changes, and MTR diagnostics.</div>
    @else
        @php
            $sum = $workspace['summary'] ?? [];
            $siteStatus = (string) ($workspace['status'] ?? 'healthy');
            $pillBg = $siteStatus === 'critical' ? 'rgba(248,81,73,0.22)' : ($siteStatus === 'degraded' ? 'rgba(240,136,62,0.22)' : 'rgba(63,185,80,0.22)');
            $pillFg = $siteStatus === 'critical' ? '#ff7b72' : ($siteStatus === 'degraded' ? '#f0883e' : '#3fb950');
            $roles = $workspace['roles'] ?? [];
            $roleMeta = [
                'core' => ['label' => 'Core switches', 'icon' => 'fa-server'],
                'distribution' => ['label' => 'Distribution switches', 'icon' => 'fa-sitemap'],
                'access' => ['label' => 'Access switches', 'icon' => 'fa-th'],
                'firewall' => ['label' => 'Firewalls', 'icon' => 'fa-shield'],
                'wan' => ['label' => 'WAN handoff devices', 'icon' => 'fa-globe'],
            ];
        @endphp

        {{-- Dark Site KPI & Diagnostic Target Card --}}
        <div style="background: #14171c; color: #e6edf3; border: 1px solid #2b313a; border-radius: 12px; padding: 20px 22px; margin-bottom: 16px;">
            <div style="display: flex; justify-content: space-between; align-items: flex-start; gap: 12px; margin-bottom: 16px;">
                <div>
                    <div style="font-size: 20px; font-weight: 700;">{{ $workspace['location'] }}</div>
                    <div style="font-size: 12px; color: #8b949e;">Site troubleshooting workspace · {{ (int) ($sum['total_devices'] ?? 0) }} total managed devices</div>
                </div>
                <span style="font-size: 12px; font-weight: 600; padding: 4px 12px; border-radius: 14px; background: {{ $pillBg }}; color: {{ $pillFg }};">{{ ucfirst($siteStatus) }}</span>
            </div>

            <div class="row" style="margin-bottom: 14px;">
                <div class="col-xs-6 col-sm-3" style="margin-bottom: 10px;">
                    <div style="font-size: 12px; color: #8b949e;">LAN devices</div>
                    <div style="font-size: 26px; font-weight: 700; color: #e6edf3;">{{ (int) ($sum['lan_devices'] ?? 0) }}</div>
                </div>
                <div class="col-xs-6 col-sm-3" style="margin-bottom: 10px;">
                    <div style="font-size: 12px; color: #8b949e;">Unreachable</div>
                    <div style="font-size: 26px; font-weight: 700; color: {{ (int) ($sum['unreachable_count'] ?? 0) > 0 ? '#f85149' : '#3fb950' }};">{{ (int) ($sum['unreachable_count'] ?? 0) }}</div>
                </div>
                <div class="col-xs-6 col-sm-3" style="margin-bottom: 10px;">
                    <div style="font-size: 12px; color: #8b949e;">Interfaces with errors</div>
                    <div style="font-size: 26px; font-weight: 700; color: {{ (int) ($sum['interfaces_with_errors'] ?? 0) > 0 ? '#f85149' : '#3fb950' }};">{{ (int) ($sum['interfaces_with_errors'] ?? 0) }}</div>
                </div>
                <div class="col-xs-6 col-sm-3" style="margin-bottom: 10px;">
                    <div style="font-size: 12px; color: #8b949e;">Active alerts</div>
                    <div style="font-size: 26px; font-weight: 700; color: {{ (int) ($sum['active_alerts_count'] ?? 0) > 0 ? '#f0883e' : '#3fb950' }};">{{ (int) ($sum['active_alerts_count'] ?? 0) }}</div>
                </div>
            </div>

            @if (! empty($workspace['diagnostic_targets']))
                <div style="border-top: 1px solid #2b313a; padding-top: 12px;">
                    <div style="display: flex; justify-content: space-between; font-size: 12px; font-weight: 700; color: #8b949e; padding-bottom: 8px; border-bottom: 1px solid #2b313a;">
                        <span>Diagnostic target</span>
                        <span>Result</span>
                    </div>
                    @foreach ($workspace['diagnostic_targets'] as $dt)
                        @php
                            $dtSt = (string) ($dt['status'] ?? 'healthy');
                            $dtColor = $dtSt === 'degraded' || $dtSt === 'unreachable' ? '#f85149' : ($dtSt === 'warning' ? '#f0883e' : '#e6edf3');
                        @endphp
                        <div style="display: flex; justify-content: space-between; align-items: center; padding: 9px 0; border-bottom: 1px solid rgba(43,49,58,0.65); font-size: 13px;">
                            <span>
                                @if (! empty($dt['device_id']))
                                    <a href="{{ route('device.mtr', ['device' => (int) $dt['device_id']]) }}" style="color: #e6edf3; text-decoration: none;">{{ $dt['label'] }}</a>
                                    <small style="color: #8b949e; margin-left: 6px;">{{ $dt['hostname'] }}</small>
                                @else
                                    {{ $dt['label'] }}
                                @endif
                            </span>
                            <span style="font-weight: 600; color: {{ $dtColor }};">{{ $dt['result'] }}</span>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>

        {{-- Role-Grouped Site Architecture Inventory --}}
        <div class="row">
            @foreach ($roleMeta as $rKey => $meta)
                @php $list = (array) ($roles[$rKey] ?? []); @endphp
                <div class="col-md-4 col-sm-6">
                    <div class="panel panel-default">
                        <div class="panel-heading">
                            <strong><i class="fa {{ $meta['icon'] }}"></i> {{ $meta['label'] }}</strong>
                            <span class="badge pull-right">{{ count($list) }}</span>
                        </div>
                        <div class="panel-body" style="padding: 8px 12px; max-height: 220px; overflow-y: auto;">
                            @forelse ($list as $d)
                                <div style="display: flex; justify-content: space-between; align-items: center; padding: 4px 0; border-bottom: 1px solid rgba(128,128,128,0.12); font-size: 12px;">
                                    <span>
                                        <span class="label {{ (int) ($d['status'] ?? 1) === 0 ? 'label-danger' : 'label-success' }}" style="margin-right: 4px;">{{ (int) ($d['status'] ?? 1) === 0 ? 'DOWN' : 'UP' }}</span>
                                        <a href="{{ route('device.mtr', ['device' => (int) $d['device_id']]) }}">{{ $d['hostname'] }}</a>
                                    </span>
                                    <span class="text-muted">{{ $d['hardware'] ?: $d['os'] }}</span>
                                </div>
                            @empty
                                <div class="text-muted" style="font-size: 12px;">None classified in this role.</div>
                            @endforelse
                        </div>
                    </div>
                </div>
            @endforeach
        </div>

        {{-- Triage Details Row 1: Active Alerts & Unreachable Devices --}}
        <div class="row">
            <div class="col-md-6">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong><i class="fa fa-bell"></i> Active Alerts ({{ count($workspace['active_alerts'] ?? []) }})</strong></div>
                    <div class="table-responsive">
                        <table class="table table-condensed table-striped" style="margin: 0; font-size: 12px;">
                            <thead><tr><th>Device</th><th>Alert Rule</th><th>Severity</th><th>Time</th></tr></thead>
                            <tbody>
                                @forelse (($workspace['active_alerts'] ?? []) as $al)
                                    <tr>
                                        <td><a href="{{ route('device.mtr', ['device' => (int) $al['device_id']]) }}">{{ $al['hostname'] }}</a></td>
                                        <td>{{ $al['rule'] }}</td>
                                        <td><span class="label {{ strtolower((string) $al['severity']) === 'critical' ? 'label-danger' : 'label-warning' }}">{{ $al['severity'] }}</span></td>
                                        <td>{{ $al['timestamp'] }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="text-muted">No active alerts in this location.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong><i class="fa fa-exclamation-triangle"></i> Interfaces with Errors / Discards ({{ count($workspace['error_interfaces'] ?? []) }})</strong></div>
                    <div class="table-responsive">
                        <table class="table table-condensed table-striped" style="margin: 0; font-size: 12px;">
                            <thead><tr><th>Device</th><th>Interface</th><th>Errors</th><th>Discards</th><th>Util%</th></tr></thead>
                            <tbody>
                                @forelse (($workspace['error_interfaces'] ?? []) as $ep)
                                    <tr>
                                        <td><a href="{{ route('device.mtr', ['device' => (int) $ep['device_id']]) }}">{{ $ep['hostname'] }}</a></td>
                                        <td><strong>{{ $ep['ifName'] }}</strong> <small class="text-muted">{{ $ep['ifAlias'] }}</small></td>
                                        <td class="text-danger">+{{ (int) $ep['errors_delta'] }}</td>
                                        <td class="text-warning">+{{ (int) $ep['discards_delta'] }}</td>
                                        <td>{{ $ep['max_util_pct'] }}%</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-muted">No error or discard deltas detected in this location.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        {{-- Triage Details Row 2: High-Utilization Interfaces & Recent Config Changes --}}
        <div class="row">
            <div class="col-md-6">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong><i class="fa fa-tachometer"></i> High-Utilization Interfaces (&ge; 75%) ({{ count($workspace['high_util_interfaces'] ?? []) }})</strong></div>
                    <div class="table-responsive">
                        <table class="table table-condensed table-striped" style="margin: 0; font-size: 12px;">
                            <thead><tr><th>Device</th><th>Interface</th><th>In%</th><th>Out%</th><th>Max%</th></tr></thead>
                            <tbody>
                                @forelse (($workspace['high_util_interfaces'] ?? []) as $hp)
                                    <tr>
                                        <td><a href="{{ route('device.mtr', ['device' => (int) $hp['device_id']]) }}">{{ $hp['hostname'] }}</a></td>
                                        <td><strong>{{ $hp['ifName'] }}</strong> <small class="text-muted">{{ $hp['ifAlias'] }}</small></td>
                                        <td>{{ $hp['in_util_pct'] }}%</td>
                                        <td>{{ $hp['out_util_pct'] }}%</td>
                                        <td><span class="label {{ (float) $hp['max_util_pct'] >= 90 ? 'label-danger' : 'label-warning' }}">{{ $hp['max_util_pct'] }}%</span></td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-muted">No interfaces above 75% utilization.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="col-md-6">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong><i class="fa fa-history"></i> Recent Configuration &amp; System Changes (7d) ({{ count($workspace['config_changes'] ?? []) }})</strong></div>
                    <div class="table-responsive">
                        <table class="table table-condensed table-striped" style="margin: 0; font-size: 12px;">
                            <thead><tr><th>Time</th><th>Device</th><th>Type</th><th>Event</th></tr></thead>
                            <tbody>
                                @forelse (($workspace['config_changes'] ?? []) as $ev)
                                    <tr>
                                        <td style="white-space: nowrap;">{{ $ev['datetime'] }}</td>
                                        <td><a href="{{ route('device.mtr', ['device' => (int) $ev['device_id']]) }}">{{ $ev['hostname'] }}</a></td>
                                        <td><span class="label label-info">{{ $ev['type'] }}</span></td>
                                        <td>{{ $ev['message'] }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="4" class="text-muted">No recent configuration or reboot events logged.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        </div>

        {{-- Relevant MTR Results --}}
        <div class="panel panel-default">
            <div class="panel-heading"><strong><i class="fa fa-road"></i> Relevant MTR Results ({{ count($workspace['mtr_results'] ?? []) }})</strong></div>
            <div class="table-responsive">
                <table class="table table-condensed table-striped" style="margin: 0; font-size: 12px;">
                    <thead><tr><th>Device / Target</th><th>Probe</th><th>Status</th><th>Loss%</th><th>Avg RTT</th><th>Captured</th></tr></thead>
                    <tbody>
                        @forelse (($workspace['mtr_results'] ?? []) as $mr)
                            @php $ms = strtolower((string) ($mr['status'] ?? 'healthy')); @endphp
                            <tr>
                                <td>
                                    @if (! empty($mr['device_id']))
                                        <a href="{{ route('device.mtr', ['device' => (int) $mr['device_id']]) }}">{{ $mr['device_hostname'] ?: $mr['target'] }}</a>
                                    @else
                                        {{ $mr['target'] ?? 'target' }}
                                    @endif
                                </td>
                                <td>{{ $mr['vantage_label'] ?? ($mr['vantage_id'] ?? 'local') }}</td>
                                <td><span class="label {{ $ms === 'healthy' ? 'label-success' : ($ms === 'warning' ? 'label-warning' : 'label-danger') }}">{{ strtoupper($ms) }}</span></td>
                                <td>{{ round((float) ($mr['end_to_end_loss'] ?? 0), 1) }}%</td>
                                <td>{{ round((float) ($mr['avg_rtt'] ?? 0), 1) }} ms</td>
                                <td>{{ $mr['created_at'] ?? '' }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="6" class="text-muted">No MTR snapshots stored for devices in this location yet. Click any device above to run an MTR or L2/L3 Path trace.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>

<script>
(function () {
    const search = document.getElementById('mtr-site-search');
    const sel = document.getElementById('mtr-site-select');
    if (!search || !sel) return;
    const allOpts = Array.from(sel.options).map((o) => ({ value: o.value, text: o.text, selected: o.selected }));
    search.addEventListener('input', () => {
        const q = search.value.trim().toLowerCase();
        const cur = sel.value;
        sel.innerHTML = '';
        allOpts.forEach((o) => {
            if (q === '' || o.text.toLowerCase().includes(q)) {
                const opt = document.createElement('option');
                opt.value = o.value;
                opt.textContent = o.text;
                if (o.value === cur) opt.selected = true;
                sel.appendChild(opt);
            }
        });
    });
})();
</script>
@endsection

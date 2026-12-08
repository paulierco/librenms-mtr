@extends('layouts.librenmsv1')

@section('title', 'MTR — Global Hop Explorer')

@section('content')
@php
    $dayOpts = [1 => '24h', 7 => '7d', 30 => '30d', 0 => 'All'];
    $kindOpts = ['all' => 'All Hops', 'degraded' => 'Degraded / Warning', 'librenms' => 'LibreNMS Devices', 'internal' => 'Internal', 'isp' => 'ISP / Transit'];
    $sortOpts = [
        'paths_desc' => 'Most Paths Traversing',
        'degraded_desc' => 'Most Degraded Paths',
        'loss_desc' => 'Highest Avg Loss',
        'rtt_desc' => 'Highest Avg RTT',
        'route_changes_desc' => 'Most Route Changes',
        'last_seen_desc' => 'Most Recently Seen',
    ];
@endphp

<div class="container-fluid" style="margin-top: 10px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
        <div>
            <h3 style="margin: 0;"><i class="fa fa-share-alt"></i> Global Hop Explorer — Layer 3 Dependency Graph</h3>
            <small style="opacity: 0.78;">Search every IP address observed across MTR captures, inspect upstream/downstream L3 neighbors, historical RTT/loss, affected destinations, and route-change frequency.</small>
        </div>
        <div style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
            <div class="btn-group btn-group-sm">
                @foreach ($dayOpts as $dVal => $dLabel)
                    <a href="{{ route('mtr_plugin.hops', ['days' => $dVal, 'q' => $search, 'kind' => $kind, 'sort' => $sort]) }}" class="btn btn-default {{ (int) $days === (int) $dVal ? 'active' : '' }}">{{ $dLabel }}</a>
                @endforeach
            </div>
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left"></i> Fleet Overview</a>
            <a href="{{ route('mtr_plugin.incidents') }}" class="btn btn-default btn-sm"><i class="fa fa-sitemap"></i> Incidents / RCA</a>
        </div>
    </div>

    <div class="row" style="margin-bottom: 12px;">
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Unique Observed Hops</small><h3 style="margin: 4px 0 0 0;">{{ (int) ($summary['total_unique_hops'] ?? 0) }}</h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>Degraded / Warning Hops</small><h3 style="margin: 4px 0 0 0; color: {{ ($summary['degraded_hops'] ?? 0) > 0 ? '#d9534f' : '#5cb85c' }};">{{ (int) ($summary['degraded_hops'] ?? 0) }}</h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>LibreNMS Routers</small><h3 style="margin: 4px 0 0 0; color: #337ab7;">{{ (int) ($summary['librenms_hops'] ?? 0) }}</h3></div></div></div>
        <div class="col-sm-3"><div class="panel panel-default"><div class="panel-body"><small>ISP / Transit Hops</small><h3 style="margin: 4px 0 0 0; color: #f0ad4e;">{{ (int) ($summary['isp_hops'] ?? 0) }}</h3></div></div></div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
            <strong>Observed Layer 3 Hops ({{ count($hops) }})</strong>
            <form method="GET" action="{{ route('mtr_plugin.hops') }}" class="form-inline" style="display: flex; flex-wrap: wrap; gap: 6px; margin: 0;">
                <input type="hidden" name="days" value="{{ (int) $days }}">
                <input type="text" name="q" class="form-control input-sm" placeholder="Search IP, host, ASN, device..." value="{{ $search }}" style="width: 210px;">
                <select name="kind" class="form-control input-sm" onchange="this.form.submit()">
                    @foreach ($kindOpts as $kVal => $kLabel)
                        <option value="{{ $kVal }}" {{ $kind === $kVal ? 'selected' : '' }}>{{ $kLabel }}</option>
                    @endforeach
                </select>
                <select name="sort" class="form-control input-sm" onchange="this.form.submit()">
                    @foreach ($sortOpts as $sVal => $sLabel)
                        <option value="{{ $sVal }}" {{ $sort === $sVal ? 'selected' : '' }}>{{ $sLabel }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-primary btn-sm"><i class="fa fa-search"></i> Filter</button>
            </form>
        </div>
        <div class="table-responsive">
            <table class="table table-condensed table-hover table-striped" style="margin-bottom: 0; font-size: 12px;">
                <thead>
                    <tr>
                        <th>Hop IP</th>
                        <th>Hostname / LibreNMS Device</th>
                        <th>ASN / ISP / Owner</th>
                        <th>Status</th>
                        <th class="text-right">Paths</th>
                        <th class="text-right">Degraded</th>
                        <th class="text-right">Sites</th>
                        <th class="text-right">Avg RTT</th>
                        <th class="text-right">Avg Loss</th>
                        <th class="text-center">Neighbors (Up/Dn)</th>
                        <th class="text-right">Route Flips</th>
                        <th>First / Last Seen (UTC)</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($hops as $h)
                        @php
                            $st = (string) ($h['status'] ?? 'healthy');
                            $stCls = $st === 'degraded' ? 'label-danger' : ($st === 'warning' ? 'label-warning' : 'label-success');
                        @endphp
                        <tr>
                            <td style="font-family: monospace; font-weight: 600;">
                                <a href="{{ route('mtr_plugin.hops.show', ['ip' => $h['ip'], 'days' => $days]) }}">{{ $h['ip'] }}</a>
                            </td>
                            <td>
                                @if (! empty($h['librenms_device_id']))
                                    <a href="{{ route('device', ['device' => $h['librenms_device_id']]) }}" title="Open LibreNMS device">{{ $h['librenms_hostname'] ?: $h['host'] }}</a>
                                    @if (! empty($h['librenms_interface']))
                                        <small class="text-muted">· {{ $h['librenms_interface'] }}</small>
                                    @endif
                                @else
                                    {{ $h['host'] !== $h['ip'] ? $h['host'] : '—' }}
                                @endif
                            </td>
                            <td>
                                @if (! empty($h['owner_label']))
                                    <span>{{ $h['owner_label'] }}</span>
                                @elseif (! empty($h['asn']))
                                    <span class="label label-default">{{ $h['asn'] }}</span>
                                @else
                                    <span class="text-muted">{{ ucfirst((string) $h['kind']) }}</span>
                                @endif
                            </td>
                            <td><span class="label {{ $stCls }}">{{ ucfirst($st) }}</span></td>
                            <td class="text-right"><strong>{{ (int) $h['paths_count'] }}</strong></td>
                            <td class="text-right" style="color: {{ (int) $h['degraded_paths_count'] > 0 ? '#d9534f' : 'inherit' }}; font-weight: {{ (int) $h['degraded_paths_count'] > 0 ? '700' : '400' }};">{{ (int) $h['degraded_paths_count'] }}</td>
                            <td class="text-right">{{ (int) $h['affected_locations_count'] }}</td>
                            <td class="text-right" style="font-family: monospace;">{{ number_format((float) $h['avg_rtt'], 1) }} ms</td>
                            <td class="text-right" style="font-family: monospace; color: {{ (float) $h['avg_loss'] > 0 ? '#d9534f' : '#5cb85c' }};">{{ number_format((float) $h['avg_loss'], 1) }}%</td>
                            <td class="text-center" style="font-family: monospace;">{{ (int) $h['upstream_count'] }} / {{ (int) $h['downstream_count'] }}</td>
                            <td class="text-right">{{ (int) $h['route_changes_count'] }}</td>
                            <td style="font-family: monospace; font-size: 11px; white-space: nowrap;">
                                <div>{{ substr((string) $h['first_seen'], 0, 16) }}</div>
                                <div style="opacity: 0.72;">{{ substr((string) $h['last_seen'], 0, 16) }}</div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="12" class="text-center text-muted" style="padding: 28px;">
                                No hops observed in the selected time window. Run MTR captures or expand the lookback window above.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>
@endsection

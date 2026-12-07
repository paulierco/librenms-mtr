@extends('layouts.librenmsv1')

@section('title', 'MTR SLA & ISP Escalation Report')

@section('content')
<style>
@media print { .mtr-no-print { display: none !important; } }
</style>
<div class="container-fluid" style="margin-top: 10px;">
    @php
        $slaBaseParams = [
            'vantage' => $vantageFilter,
            'group' => $groupFilter ?? '',
            'q' => $search ?? '',
        ];
        $hasFilters = ! empty($vantageFilter) || ! empty($groupFilter) || ! empty($search);
    @endphp

    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
        <div>
            <h3 style="margin: 0;"><i class="fa fa-bar-chart"></i> MTR — SLA &amp; ISP Escalation Report ({{ $days }} Days)</h3>
            <small style="opacity: 0.75;">
                Aggregated availability, P95/P99 latency, packet loss, and BGP/ISP path-change counts per device and location.
                @if (! empty($groupFilter))
                    · <strong>Group:</strong> {{ $groupFilter === '__external__' ? 'External / SaaS Targets' : $groupFilter }}
                @endif
                @if (! empty($search))
                    · <strong>Filter:</strong> "{{ $search }}"
                @endif
            </small>
        </div>
        <div style="display: flex; gap: 6px; flex-wrap: wrap;" class="mtr-no-print">
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left"></i> Fleet Overview</a>
            <a href="{{ route('mtr_plugin.sla.export', array_merge(['days' => $days], $slaBaseParams)) }}" class="btn btn-default btn-sm"><i class="fa fa-download"></i> Export CSV</a>
            <button type="button" onclick="window.print()" class="btn btn-default btn-sm"><i class="fa fa-file-pdf-o"></i> Print / PDF</button>
        </div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading mtr-no-print" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
            <div class="btn-group btn-group-xs">
                @foreach ([1 => '24 Hours', 7 => '7 Days', 30 => '30 Days', 90 => '90 Days'] as $d => $label)
                    <a href="{{ route('mtr_plugin.sla', array_merge(['days' => $d], $slaBaseParams)) }}" class="btn btn-default {{ (int) $days === $d ? 'active' : '' }}">{{ $label }}</a>
                @endforeach
            </div>
            <form method="GET" action="{{ route('mtr_plugin.sla') }}" class="form-inline" style="margin: 0; display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
                <input type="hidden" name="days" value="{{ $days }}">
                <input type="text" name="q" value="{{ $search ?? '' }}" class="form-control input-sm" placeholder="Filter device / IP..." style="width: 170px;">
                <select name="group" class="form-control input-sm" onchange="this.form.submit()">
                    <option value="">All Device Groups</option>
                    <option value="__external__" {{ ($groupFilter ?? '') === '__external__' ? 'selected' : '' }}>★ External / SaaS Targets</option>
                    @foreach (($groups ?? []) as $g)
                        <option value="{{ $g['name'] }}" {{ ($groupFilter ?? '') === $g['name'] ? 'selected' : '' }}>{{ $g['name'] }}</option>
                    @endforeach
                </select>
                <select name="vantage" class="form-control input-sm" onchange="this.form.submit()">
                    <option value="">All Locations</option>
                    @foreach ($vantages as $v)
                        <option value="{{ $v['id'] }}" {{ ($vantageFilter ?? '') === $v['id'] ? 'selected' : '' }}>{{ $v['name'] }}</option>
                    @endforeach
                </select>
                <button type="submit" class="btn btn-default btn-sm" title="Apply filter"><i class="fa fa-search"></i></button>
                @if ($hasFilters)
                    <a href="{{ route('mtr_plugin.sla', ['days' => $days]) }}" class="btn btn-default btn-sm" title="Clear filters"><i class="fa fa-times"></i></a>
                @endif
            </form>
        </div>

        <div class="table-responsive">
            <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                <thead>
                    <tr>
                        <th>Device</th>
                        <th>Target</th>
                        <th>Location</th>
                        <th class="text-right">Samples</th>
                        <th class="text-right">Healthy %</th>
                        <th class="text-right">Avg RTT</th>
                        <th class="text-right">P95 RTT</th>
                        <th class="text-right">P99 RTT</th>
                        <th class="text-right">Avg Loss</th>
                        <th class="text-right">Max Loss</th>
                        <th class="text-right">Path Changes</th>
                        <th>Worst Status</th>
                        @if (! empty($isAdmin))
                            <th class="text-right mtr-no-print">Actions</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse ($rows as $r)
                        @php
                            $hp = (float) $r['healthy_pct'];
                            $hpCls = $hp >= 99.0 ? 'label-success' : ($hp >= 95.0 ? 'label-warning' : 'label-danger');
                            $ws = strtolower((string) $r['worst_status']);
                            $wsCls = $ws === 'healthy' ? 'label-success' : ($ws === 'warning' ? 'label-warning' : 'label-danger');
                        @endphp
                        <tr>
                            <td>
                                @if (! empty($r['device_id']))
                                    <a href="{{ route('device.mtr', ['device' => $r['device_id']]) }}"><strong>{{ $r['device_hostname'] }}</strong></a>
                                @else
                                    <a href="{{ route('mtr_plugin.target.show', ['target' => $r['target'], 'label' => $r['device_hostname']]) }}"><strong>{{ $r['device_hostname'] }}</strong></a> <span class="label label-info" style="font-size: 9px;">External</span>
                                @endif
                            </td>
                            <td style="font-family: monospace;">{{ $r['target'] }}</td>
                            <td>{{ $r['vantage_name'] }}</td>
                            <td class="text-right" style="font-family: monospace;">
                                {{ $r['samples'] }}
                                @if ((int) ($r['maintenance_skipped'] ?? 0) > 0)
                                    <span class="label label-default" style="font-size: 9px;" title="Excluded from SLA penalties (captured during LibreNMS Maintenance Window)">+{{ (int) $r['maintenance_skipped'] }} maint</span>
                                @endif
                            </td>
                            <td class="text-right"><span class="label {{ $hpCls }}">{{ number_format($hp, 1) }}%</span></td>
                            <td class="text-right" style="font-family: monospace;">{{ number_format((float) $r['avg_rtt'], 1) }} ms</td>
                            <td class="text-right" style="font-family: monospace;"><strong>{{ number_format((float) $r['p95_rtt'], 1) }} ms</strong></td>
                            <td class="text-right" style="font-family: monospace;">{{ number_format((float) $r['p99_rtt'], 1) }} ms</td>
                            <td class="text-right" style="font-family: monospace; {{ $r['avg_loss'] > 0 ? 'color:#d9534f;font-weight:700;' : '' }}">{{ number_format((float) $r['avg_loss'], 2) }}%</td>
                            <td class="text-right" style="font-family: monospace; {{ $r['max_loss'] > 0 ? 'color:#d9534f;font-weight:700;' : '' }}">{{ number_format((float) $r['max_loss'], 1) }}%</td>
                            <td class="text-right">
                                @if ((int) $r['path_changes'] > 0)
                                    <span class="label label-warning">{{ $r['path_changes'] }}</span>
                                @else
                                    <span style="opacity: 0.6;">0</span>
                                @endif
                            </td>
                            <td><span class="label {{ $wsCls }}">{{ strtoupper($ws) }}</span></td>
                            @if (! empty($isAdmin))
                                <td class="text-right mtr-no-print" style="white-space: nowrap;">
                                    @if ($ws !== 'healthy')
                                        <button type="button"
                                                class="btn btn-xs btn-warning sla-purge-btn"
                                                data-mode="unhealthy"
                                                data-device-id="{{ $r['device_id'] ?? '' }}"
                                                data-target="{{ $r['target'] }}"
                                                data-vantage="{{ $r['vantage_id'] }}"
                                                data-label="{{ $r['device_hostname'] }} ({{ $r['vantage_name'] }})"
                                                title="Remove only warning/degraded/unreachable samples">
                                            <i class="fa fa-eraser"></i> Prune Bad
                                        </button>
                                    @endif
                                    <button type="button"
                                            class="btn btn-xs btn-danger sla-purge-btn"
                                            data-mode="all"
                                            data-device-id="{{ $r['device_id'] ?? '' }}"
                                            data-target="{{ $r['target'] }}"
                                            data-vantage="{{ $r['vantage_id'] }}"
                                            data-label="{{ $r['device_hostname'] }} ({{ $r['vantage_name'] }})"
                                            title="Reset all MTR history for this device & location">
                                        <i class="fa fa-trash"></i> Reset
                                    </button>
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ ! empty($isAdmin) ? 13 : 12 }}" class="text-center" style="padding: 18px; opacity: 0.7;">No MTR snapshots recorded in the last {{ $days }} day(s).</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

@if (! empty($isAdmin))
<script>
(function () {
    document.querySelectorAll('.sla-purge-btn').forEach(btn => {
        btn.addEventListener('click', async () => {
            const mode = btn.dataset.mode;
            const label = btn.dataset.label || btn.dataset.target;
            const msg = mode === 'all'
                ? 'Reset ALL saved MTR snapshots for ' + label + '?'
                : 'Remove all non-healthy (warning/degraded/unreachable) samples for ' + label + '?';
            if (!window.confirm(msg)) return;
            btn.disabled = true;
            try {
                const res = await fetch('{{ route('mtr_plugin.sla.purge') }}', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}' },
                    body: JSON.stringify({
                        device_id: btn.dataset.deviceId || null,
                        target: btn.dataset.target,
                        vantage_id: btn.dataset.vantage,
                        mode: mode
                    })
                });
                if (res.ok) window.location.reload();
                else btn.disabled = false;
            } catch (e) {
                btn.disabled = false;
            }
        });
    });
})();
</script>
@endif
@endsection

<div style="font-size: 12px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px; margin-bottom: 8px;">
        <div style="display: flex; gap: 8px; flex-wrap: wrap; font-size: 11px;">
            <span>Total: <strong>{{ $stats['total'] ?? 0 }}</strong></span>
            <span style="color: #d9534f;">Degraded: <strong>{{ $stats['degraded'] ?? 0 }}</strong></span>
            <span style="color: #337ab7;">Baselines: <strong>{{ $stats['baselines'] ?? 0 }}</strong></span>
        </div>
        <div style="display: flex; gap: 4px;">
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-xs btn-default"><i class="fa fa-random"></i> Matrix</a>
            <a href="{{ route('mtr_plugin.sla') }}" class="btn btn-xs btn-default"><i class="fa fa-bar-chart"></i> SLA</a>
            <a href="{{ route('mtr_plugin.mesh') }}" class="btn btn-xs btn-default"><i class="fa fa-th-large"></i> Mesh</a>
        </div>
    </div>

    <div class="table-responsive">
        <table class="table table-condensed table-hover" style="margin-bottom: 0; font-size: 11.5px;">
            <thead>
                <tr>
                    <th>Status</th>
                    <th>Device / Target</th>
                    <th>Location</th>
                    <th class="text-right">Loss</th>
                    <th class="text-right">Avg RTT</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($rows as $r)
                    @php
                        $st = strtolower((string) ($r['status'] ?? 'healthy'));
                        $stCls = $st === 'healthy' ? 'label-success' : ($st === 'warning' ? 'label-warning' : 'label-danger');
                        $loss = (float) ($r['end_to_end_loss'] ?? 0.0);
                    @endphp
                    <tr>
                        <td><span class="label {{ $stCls }}" style="font-size: 10px;">{{ strtoupper($st) }}</span></td>
                        <td>
                            @if (! empty($r['device_id']))
                                <a href="{{ route('device.mtr', ['device' => $r['device_id']]) }}"><strong>{{ $r['device_hostname'] }}</strong></a>
                            @else
                                <a href="{{ route('mtr_plugin.target.show', ['target' => $r['target'], 'label' => $r['device_hostname']]) }}"><strong>{{ $r['device_hostname'] }}</strong></a> <span class="label label-info" style="font-size: 9px;">Ext</span>
                            @endif
                        </td>
                        <td style="font-family: monospace; opacity: 0.8;">{{ $r['vantage_id'] }}</td>
                        <td class="text-right" style="font-family: monospace; {{ $loss > 0 ? 'color:#d9534f;font-weight:700;' : 'color:#5cb85c;' }}">{{ number_format($loss, 1) }}%</td>
                        <td class="text-right" style="font-family: monospace;"><strong>{{ number_format((float) ($r['avg_rtt'] ?? 0), 1) }}</strong> ms</td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="text-center text-muted" style="padding: 12px;">No MTR captures yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</div>

@extends('layouts.librenmsv1')

@section('title', 'MTR Path Diagnostics')

@section('content')
<div class="container-fluid" style="margin-top: 10px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
        <h3 style="margin: 0;"><i class="fa fa-random"></i> MTR — Fleet Path Diagnostics</h3>
        <div>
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
            </div>
            <div id="fleet-result" style="margin-top: 12px; display: none;"></div>
        </div>
    </div>

    {{-- Recent Fleet Snapshots --}}
    <div class="panel panel-default">
        <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
            <strong><i class="fa fa-history"></i> Recent Fleet Snapshots</strong>
            <div class="btn-group btn-group-xs">
                <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default {{ $triggerFilter === null && $statusFilter === null ? 'active' : '' }}">All</a>
                <a href="{{ route('mtr_plugin.overview', ['trigger' => 'alert']) }}" class="btn btn-default {{ $triggerFilter === 'alert' ? 'active' : '' }}">Alert-Triggered</a>
                <a href="{{ route('mtr_plugin.overview', ['status' => 'degraded']) }}" class="btn btn-default {{ $statusFilter === 'degraded' ? 'active' : '' }}">Degraded</a>
                <a href="{{ route('mtr_plugin.overview', ['trigger' => 'baseline']) }}" class="btn btn-default {{ $triggerFilter === 'baseline' ? 'active' : '' }}">Baselines</a>
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-condensed table-hover" style="margin-bottom: 0;">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Captured (UTC)</th>
                        <th>Device</th>
                        <th>Target / Vantage</th>
                        <th>Trigger</th>
                        <th>Status</th>
                        <th class="text-right">Loss %</th>
                        <th class="text-right">Avg RTT</th>
                        <th>Diagnosis</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($snapshots as $s)
                        <tr>
                            <td style="font-family: monospace;">#{{ $s['id'] }}</td>
                            <td style="font-family: monospace;">{{ substr((string) $s['created_at'], 0, 19) }}</td>
                            <td>
                                @if (! empty($s['device_id']))
                                    <a href="{{ route('device.mtr', ['device' => $s['device_id']]) }}">{{ $s['device_hostname'] }}</a>
                                @else
                                    <span>{{ $s['device_hostname'] }}</span>
                                @endif
                            </td>
                            <td style="font-family: monospace;">{{ $s['target'] }} <small style="opacity:0.7;">({{ $s['vantage_id'] }})</small></td>
                            <td>
                                @if (($s['trigger_type'] ?? '') === 'alert')
                                    <span class="label label-danger">Alert</span>
                                @elseif (! empty($s['is_baseline']))
                                    <span class="label label-primary">Baseline</span>
                                @else
                                    <span class="label label-default">Manual</span>
                                @endif
                            </td>
                            <td>{{ strtoupper((string) $s['status']) }}</td>
                            <td class="text-right" style="font-family: monospace;">{{ number_format((float) $s['end_to_end_loss'], 1) }}%</td>
                            <td class="text-right" style="font-family: monospace;">{{ number_format((float) $s['avg_rtt'], 1) }} ms</td>
                            <td>{{ $s['anomaly_reason'] }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="text-center" style="padding: 18px; opacity: 0.7;">No MTR snapshots recorded yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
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
            out.style.display = 'block';
            out.innerHTML = '<div class="alert alert-info" style="margin-bottom:8px;"><strong>' + esc(String(sum.status || '').toUpperCase()) + ':</strong> ' + esc(sum.anomaly_reason) + '</div>' +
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
})();
</script>
@endsection

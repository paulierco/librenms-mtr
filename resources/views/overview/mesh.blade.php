@extends('layouts.librenmsv1')

@section('title', 'MTR Poller Mesh Matrix')

@section('content')
<style>
.mtr-mesh-cell { display: flex; flex-direction: column; padding: 6px 9px; border-radius: 5px; border: 1px solid rgba(128,128,128,0.28); font-family: monospace; font-size: 11px; min-width: 120px; }
.mtr-mesh-ok { border-left: 3px solid #5cb85c; background: rgba(92,184,92,0.07); }
.mtr-mesh-warn { border-left: 3px solid #f0ad4e; background: rgba(240,173,78,0.11); }
.mtr-mesh-bad { border-left: 3px solid #d9534f; background: rgba(217,83,79,0.11); }
</style>

<div class="container-fluid" style="margin-top: 10px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
        <div>
            <h3 style="margin: 0;"><i class="fa fa-th-large"></i> MTR — Poller ↔ Poller Backbone Mesh</h3>
            <small style="opacity: 0.75;">Probe between your colocations / remote pollers to spot asymmetric WAN routing, underlay loss, or regional degradation.</small>
        </div>
        <div style="display: flex; gap: 6px; flex-wrap: wrap;">
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left"></i> Fleet Overview</a>
            <a href="{{ route('mtr_plugin.sla') }}" class="btn btn-default btn-sm"><i class="fa fa-bar-chart"></i> SLA Report</a>
            @if (count($nodes) >= 2)
                <button type="button" id="mesh-run-all-btn" class="btn btn-primary btn-sm"><i class="fa fa-refresh"></i> Run Full Mesh</button>
            @endif
        </div>
    </div>

    @if (count($nodes) < 2)
        <div class="alert alert-info">
            <strong>Add at least one Remote Poller Vantage</strong> under
            <a href="{{ route('mtr_plugin.settings') }}" class="alert-link">Overview → Plugins → LibreNMS-MTR Settings</a>
            to enable the Poller ↔ Poller Backbone Mesh Matrix.
        </div>
    @else
        <div class="panel panel-default">
            <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
                <strong><i class="fa fa-exchange"></i> Source (Row) → Destination (Column)</strong>
                <small style="opacity: 0.75;">{{ count($nodes) }} pollers · {{ count($nodes) * (count($nodes) - 1) }} directional links</small>
            </div>
            <div class="table-responsive">
                <table class="table table-bordered table-condensed" style="margin-bottom: 0;">
                    <thead>
                        <tr>
                            <th style="min-width: 170px;">Source \ Destination</th>
                            @foreach ($nodes as $dst)
                                <th>
                                    <div>{{ $dst['name'] }}</div>
                                    <small style="font-family: monospace; font-weight: normal; opacity: 0.7;">{{ $dst['host'] }}</small>
                                </th>
                            @endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($nodes as $src)
                            <tr>
                                <td style="vertical-align: middle;">
                                    <strong>{{ $src['name'] }}</strong>
                                    <div style="font-family: monospace; font-size: 11px; opacity: 0.7;">{{ $src['host'] }}</div>
                                </td>
                                @foreach ($nodes as $dst)
                                    @if ($src['id'] === $dst['id'])
                                        <td class="text-center" style="vertical-align: middle; opacity: 0.4; background: rgba(128,128,128,0.05);">—</td>
                                    @else
                                        @php
                                            $cell = $matrix[$src['id']][$dst['id']] ?? null;
                                        @endphp
                                        <td style="vertical-align: middle;">
                                            @if ($cell !== null)
                                                @php
                                                    $st = strtolower((string) ($cell['status'] ?? 'healthy'));
                                                    $cls = $st === 'healthy' ? 'mtr-mesh-ok' : ($st === 'warning' ? 'mtr-mesh-warn' : 'mtr-mesh-bad');
                                                    $loss = (float) ($cell['end_to_end_loss'] ?? 0.0);
                                                @endphp
                                                <div class="mtr-mesh-cell {{ $cls }}" title="{{ $cell['anomaly_reason'] ?? '' }} · {{ substr((string) ($cell['created_at'] ?? ''), 0, 19) }} UTC">
                                                    <div style="display: flex; justify-content: space-between; align-items: center; gap: 6px;">
                                                        <strong>{{ number_format((float) ($cell['avg_rtt'] ?? 0), 1) }} ms</strong>
                                                        <span style="{{ $loss > 0 ? 'color:#d9534f;font-weight:700;' : 'color:#5cb85c;' }}">{{ number_format($loss, 1) }}%</span>
                                                    </div>
                                                    <div style="display: flex; justify-content: space-between; align-items: center; margin-top: 3px; font-size: 10px;">
                                                        <span style="opacity: 0.7;">±{{ number_format((float) ($cell['jitter'] ?? 0), 1) }}ms · {{ (int) ($cell['hop_count'] ?? 0) }}h</span>
                                                        <button type="button" class="btn btn-xs btn-default mesh-pair-run" style="padding: 0 5px; font-size: 10px;" data-src="{{ $src['id'] }}" data-dst="{{ $dst['id'] }}" title="Re-run {{ $src['name'] }} -> {{ $dst['name'] }}"><i class="fa fa-play"></i></button>
                                                    </div>
                                                </div>
                                            @else
                                                <button type="button" class="btn btn-xs btn-default mesh-pair-run" data-src="{{ $src['id'] }}" data-dst="{{ $dst['id'] }}" title="Run {{ $src['name'] }} -> {{ $dst['name'] }}">
                                                    <i class="fa fa-play"></i> Probe
                                                </button>
                                            @endif
                                        </td>
                                    @endif
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>

<script>
(function () {
    const runUrl = '{{ route('mtr_plugin.mesh.run') }}';
    const csrf = '{{ csrf_token() }}';

    async function runPair(btn, reloadAfter) {
        const orig = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<i class="fa fa-spinner fa-spin"></i>';
        try {
            const res = await fetch(runUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf },
                body: JSON.stringify({
                    src: btn.dataset.src,
                    dst: btn.dataset.dst,
                    protocol: '{{ $defaultProtocol }}',
                    count: {{ (int) $defaultCount }}
                })
            });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            btn.innerHTML = '<i class="fa fa-check text-success"></i>';
            if (reloadAfter) window.location.reload();
        } catch (e) {
            btn.innerHTML = '<i class="fa fa-times text-danger"></i>';
            setTimeout(() => { btn.innerHTML = orig; btn.disabled = false; }, 2000);
        }
    }

    document.querySelectorAll('.mesh-pair-run').forEach(b => {
        b.addEventListener('click', () => runPair(b, true));
    });

    const allBtn = document.getElementById('mesh-run-all-btn');
    if (allBtn) {
        allBtn.addEventListener('click', async () => {
            const pairs = Array.from(document.querySelectorAll('.mesh-pair-run'));
            if (!pairs.length) return;
            allBtn.disabled = true;
            let done = 0;
            allBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> 0%';
            await Promise.all(pairs.map(async (b) => {
                await runPair(b, false);
                done++;
                const pct = Math.round((done / pairs.length) * 100);
                allBtn.innerHTML = '<i class="fa fa-spinner fa-spin"></i> ' + pct + '% (' + done + '/' + pairs.length + ')';
            }));
            allBtn.innerHTML = '<i class="fa fa-check"></i> 100%';
            setTimeout(() => window.location.reload(), 300);
        });
    }
})();
</script>
@endsection

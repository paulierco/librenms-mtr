@extends('layouts.librenmsv1')

@section('title', 'MTR Job Queue & Concurrency Monitor')

@section('content')
<div class="container-fluid" style="margin-top: 10px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
        <div>
            <h3 style="margin: 0;"><i class="fa fa-tasks"></i> MTR — Async Job Queue &amp; Concurrency Monitor</h3>
            <small style="opacity: 0.75;">
                Mode: <strong>{{ strtoupper($queueMode) }}</strong> · Driver: <strong>{{ strtoupper($queueDriver) }}</strong> ·
                Max Concurrent / Probe: <strong>{{ $maxPerProbe }}</strong> · Queue Cap: <strong>{{ $maxQueueDepth }}</strong> ·
                Outage Storm Limit: <strong>{{ $stormLimit }}/location</strong>
            </small>
        </div>
        <div style="display: flex; gap: 6px; flex-wrap: wrap;">
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left"></i> Fleet Overview</a>
            <a href="{{ route('mtr_plugin.settings') }}" class="btn btn-default btn-sm"><i class="fa fa-cog"></i> Settings</a>
            @if (! empty($isAdmin))
                <button type="button" id="mtr-clear-jobs" class="btn btn-default btn-sm"><i class="fa fa-eraser"></i> Clear Finished</button>
            @endif
        </div>
    </div>

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 10px; margin-bottom: 12px;">
        <div class="panel panel-default" style="margin: 0;"><div class="panel-body" style="padding: 10px 14px;"><small style="opacity:0.7;">Queued</small><div style="font-size:20px;font-weight:700;color:#337ab7;">{{ $stats['queued'] ?? 0 }}</div></div></div>
        <div class="panel panel-default" style="margin: 0;"><div class="panel-body" style="padding: 10px 14px;"><small style="opacity:0.7;">Running</small><div style="font-size:20px;font-weight:700;color:#5bc0de;">{{ $stats['running'] ?? 0 }}</div></div></div>
        <div class="panel panel-default" style="margin: 0;"><div class="panel-body" style="padding: 10px 14px;"><small style="opacity:0.7;">Completed</small><div style="font-size:20px;font-weight:700;color:#5cb85c;">{{ $stats['completed'] ?? 0 }}</div></div></div>
        <div class="panel panel-default" style="margin: 0;"><div class="panel-body" style="padding: 10px 14px;"><small style="opacity:0.7;">Suppressed (Storm)</small><div style="font-size:20px;font-weight:700;color:#f0ad4e;">{{ $stats['suppressed'] ?? 0 }}</div></div></div>
        <div class="panel panel-default" style="margin: 0;"><div class="panel-body" style="padding: 10px 14px;"><small style="opacity:0.7;">Failed / Cancelled</small><div style="font-size:20px;font-weight:700;color:#d9534f;">{{ ($stats['failed'] ?? 0) + ($stats['cancelled'] ?? 0) }}</div></div></div>
    </div>

    <div class="panel panel-default">
        <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px;">
            <strong><i class="fa fa-server"></i> Per-Probe Active Concurrency</strong>
            <div class="btn-group btn-group-xs">
                @foreach (['' => 'All', 'queued' => 'Queued', 'running' => 'Running', 'completed' => 'Completed', 'suppressed' => 'Suppressed', 'failed' => 'Failed'] as $k => $lbl)
                    <a href="{{ route('mtr_plugin.jobs', $k !== '' ? ['status' => $k] : []) }}" class="btn btn-default {{ ($statusFilter ?? '') === $k ? 'active' : '' }}">{{ $lbl }}</a>
                @endforeach
            </div>
        </div>
        <div class="panel-body" style="padding: 10px 14px; display: flex; flex-wrap: wrap; gap: 12px; border-bottom: 1px solid rgba(128,128,128,0.18);">
            @foreach ($vantages as $v)
                @php
                    $used = (int) ($probeLoad[$v['id']] ?? 0);
                @endphp
                <div style="font-size: 12px; padding: 4px 10px; border-radius: 4px; border: 1px solid rgba(128,128,128,0.25);">
                    <strong>{{ $v['name'] }}</strong>:
                    <span style="font-family: monospace; {{ $used >= $maxPerProbe ? 'color:#d9534f;font-weight:700;' : '' }}">{{ $used }} / {{ $maxPerProbe }}</span> slots
                </div>
            @endforeach
        </div>

        <div class="table-responsive">
            <table class="table table-condensed table-hover" style="margin-bottom: 0; font-size: 12px;">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Priority</th>
                        <th>Status</th>
                        <th>Target / Device</th>
                        <th>Probe</th>
                        <th>Trigger</th>
                        <th>Progress</th>
                        <th>Attempts</th>
                        <th>Created (UTC)</th>
                        <th>Notes / Error</th>
                        @if (! empty($isAdmin))
                            <th class="text-right">Actions</th>
                        @endif
                    </tr>
                </thead>
                <tbody>
                    @forelse ($jobs as $j)
                        @php
                            $st = strtolower((string) ($j['status'] ?? 'queued'));
                            $stCls = match ($st) {
                                'completed' => 'label-success',
                                'running' => 'label-info',
                                'queued' => 'label-primary',
                                'suppressed' => 'label-warning',
                                default => 'label-danger',
                            };
                            $pName = strtolower((string) ($j['priority_name'] ?? 'normal'));
                            $pCls = $pName === 'critical' ? 'label-danger' : ($pName === 'high' ? 'label-warning' : 'label-default');
                        @endphp
                        <tr>
                            <td style="font-family: monospace;">#{{ $j['id'] }}</td>
                            <td><span class="label {{ $pCls }}">{{ strtoupper($pName) }}</span></td>
                            <td><span class="label {{ $stCls }}">{{ strtoupper($st) }}</span></td>
                            <td>
                                <strong>{{ $j['device_hostname'] ?: $j['target'] }}</strong>
                                <div style="font-family: monospace; font-size: 11px; opacity: 0.7;">{{ $j['target'] }}</div>
                            </td>
                            <td style="font-family: monospace;">{{ $j['vantage_id'] }}</td>
                            <td>{{ strtoupper((string) ($j['trigger_type'] ?? 'manual')) }}</td>
                            <td style="font-family: monospace;">{{ (int) ($j['progress_pct'] ?? 0) }}%</td>
                            <td style="font-family: monospace;">{{ (int) ($j['attempts'] ?? 0) }}/{{ ((int) ($j['max_retries'] ?? 2)) + 1 }}</td>
                            <td style="font-family: monospace; font-size: 11px;">{{ substr((string) ($j['created_at'] ?? ''), 0, 19) }}</td>
                            <td style="max-width: 240px; font-size: 11px; opacity: 0.85;">
                                @if (! empty($j['snapshot_id']))
                                    <span class="label label-default">Snapshot #{{ $j['snapshot_id'] }}</span>
                                @elseif (! empty($j['error_message']))
                                    {{ $j['error_message'] }}
                                @elseif (! empty($j['storm_group']))
                                    <span style="opacity:0.7;">Storm domain: {{ $j['storm_group'] }}</span>
                                @else
                                    —
                                @endif
                            </td>
                            @if (! empty($isAdmin))
                                <td class="text-right" style="white-space: nowrap;">
                                    @if (in_array($st, ['queued', 'running'], true))
                                        <button type="button" class="btn btn-xs btn-danger job-action" data-url="{{ route('mtr_plugin.jobs.cancel', ['jobId' => $j['id']]) }}">Cancel</button>
                                    @elseif (in_array($st, ['failed', 'cancelled', 'suppressed'], true))
                                        <button type="button" class="btn btn-xs btn-default job-action" data-url="{{ route('mtr_plugin.jobs.retry', ['jobId' => $j['id']]) }}">Retry</button>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @empty
                        <tr><td colspan="{{ ! empty($isAdmin) ? 11 : 10 }}" class="text-center" style="padding: 18px; opacity: 0.7;">No MTR jobs in queue. Enable <strong>Async Worker Pool</strong> in Settings and run <code>php artisan mtr:worker</code> to process background jobs.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</div>

@if (! empty($isAdmin))
<script>
(function () {
    const csrf = '{{ csrf_token() }}';
    document.querySelectorAll('.job-action').forEach(btn => {
        btn.addEventListener('click', async () => {
            btn.disabled = true;
            const res = await fetch(btn.dataset.url, { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf } });
            if (res.ok) window.location.reload();
            else btn.disabled = false;
        });
    });
    document.getElementById('mtr-clear-jobs')?.addEventListener('click', async () => {
        const res = await fetch('{{ route('mtr_plugin.jobs.clear') }}', { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': csrf } });
        if (res.ok) window.location.reload();
    });
})();
</script>
@endif
@endsection

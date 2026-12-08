@extends('layouts.librenmsv1')

@section('title', 'MTR — Network Experience & Synthetic Monitoring')

@section('content')
<style>
.mtr-syn-card { background: #14181f; color: #f3f4f6; border-radius: 10px; padding: 18px 20px; border: 1px solid rgba(255,255,255,0.1); margin-top: 14px; max-width: 780px; }
.mtr-syn-row { display: flex; justify-content: space-between; align-items: center; padding: 8px 0; border-bottom: 1px solid rgba(255,255,255,0.06); font-size: 13.5px; }
.mtr-syn-row:last-child { border-bottom: none; }
.mtr-syn-pill { display: inline-block; padding: 3px 10px; border-radius: 12px; font-size: 11.5px; font-weight: 600; }
.mtr-syn-ok { background: rgba(34,197,94,0.22); color: #86efac; }
.mtr-syn-deg { background: rgba(245,158,11,0.22); color: #fcd34d; }
.mtr-syn-crit { background: rgba(239,68,68,0.22); color: #fca5a5; }
</style>

<div class="container-fluid" id="mtr-syn-root"
     data-run-url="{{ route('mtr_plugin.synthetic.run') }}"
     data-csrf="{{ csrf_token() }}"
     style="margin-top: 10px;">

    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
        <div>
            <h3 style="margin: 0;"><i class="fa fa-heartbeat"></i> Network Experience — Application-Level Synthetic Monitoring</h3>
            <small style="opacity: 0.78;">Verify DNS, ICMP, TCP, TLS certificates, HTTP/HTTPS, NTP, UDP Echo/TWAMP, and controlled opt-in iPerf3 to distinguish network faults from application or server issues.</small>
        </div>
        <div style="display: flex; gap: 6px; flex-wrap: wrap;">
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left"></i> Fleet Overview</a>
            <a href="{{ route('mtr_plugin.map') }}" class="btn btn-default btn-sm"><i class="fa fa-map"></i> Health Map</a>
            <a href="{{ route('mtr_plugin.incidents') }}" class="btn btn-default btn-sm"><i class="fa fa-sitemap"></i> Incidents</a>
        </div>
    </div>

    @if (! empty($externalTargets))
        <div style="margin-bottom: 10px; display: flex; flex-wrap: wrap; gap: 6px; align-items: center;">
            <small style="opacity: 0.75;"><i class="fa fa-cloud"></i> Configured SaaS / External Targets:</small>
            @foreach ($externalTargets as $ext)
                <button type="button" class="btn btn-xs btn-default mtr-syn-quick" data-target="{{ $ext['target'] }}" data-label="{{ $ext['name'] }}" data-port="{{ (int) ($ext['port'] ?? 443) }}">
                    {{ $ext['name'] }} ({{ $ext['target'] }})
                </button>
            @endforeach
        </div>
    @endif

    <div class="panel panel-default">
        <div class="panel-heading"><strong><i class="fa fa-flask"></i> Run Synthetic Experience Check</strong></div>
        <div class="panel-body">
            <div class="row">
                <div class="col-sm-3 form-group">
                    <label>Synthetic Test</label>
                    <select id="syn-type" class="form-control input-sm">
                        <option value="full_experience" selected>Full Network Experience (DNS + ICMP + TCP + TLS + HTTP)</option>
                        <option value="icmp">ICMP Ping (Latency, Loss, Availability)</option>
                        <option value="dns">DNS Resolution (Time, Returned IPs)</option>
                        <option value="tcp">TCP Connect (Success, Handshake ms)</option>
                        <option value="tls">TLS Handshake &amp; Certificate Expiry</option>
                        <option value="http">HTTP / HTTPS (Status, TTFB, Total ms)</option>
                        <option value="ntp">NTP (Availability, Stratum, Offset ms)</option>
                        <option value="udp_echo">UDP Echo / TWAMP (Loss, Delay Variation)</option>
                        @if ($isAdmin)
                            <option value="iperf3">iPerf3 Controlled Throughput (Admin Opt-In)</option>
                        @endif
                    </select>
                </div>
                <div class="col-sm-4 form-group">
                    <label>Target Hostname, IP, or URL</label>
                    <input type="text" id="syn-target" class="form-control input-sm" style="font-family: monospace;" placeholder="e.g. outlook.office365.com or 1.1.1.1">
                </div>
                <div class="col-sm-1 form-group">
                    <label>Port</label>
                    <input type="number" id="syn-port" class="form-control input-sm" value="443" min="1" max="65535">
                </div>
                <div class="col-sm-2 form-group">
                    <label>HTTP Path</label>
                    <input type="text" id="syn-path" class="form-control input-sm" style="font-family: monospace;" value="/">
                </div>
                <div class="col-sm-2 form-group" style="padding-top: 22px;">
                    <button type="button" id="syn-run-btn" class="btn btn-primary btn-sm btn-block"><i class="fa fa-play"></i> Run Check</button>
                </div>
            </div>

            <div id="syn-iperf-optin" style="display: none; padding: 8px 10px; border-radius: 5px; background: rgba(240,173,78,0.12); border: 1px solid rgba(240,173,78,0.35); font-size: 12px;">
                <label class="checkbox-inline" style="margin: 0; font-weight: 600;">
                    <input type="checkbox" id="syn-optin-cb"> I confirm this controlled iPerf3 throughput test is authorized &amp; coordinated with maintenance policies (capped at 1–10s).
                </label>
                <span style="margin-left: 12px;">Duration: <input type="number" id="syn-duration" value="5" min="1" max="10" style="width: 52px;"> s</span>
            </div>

            <div id="syn-output" style="display: none;"></div>
        </div>
    </div>
</div>

<script>
(function () {
    const root = document.getElementById('mtr-syn-root');
    const typeEl = document.getElementById('syn-type');
    const targetEl = document.getElementById('syn-target');
    const portEl = document.getElementById('syn-port');
    const pathEl = document.getElementById('syn-path');
    const iperfBox = document.getElementById('syn-iperf-optin');
    const runBtn = document.getElementById('syn-run-btn');
    const outBox = document.getElementById('syn-output');

    function esc(s) {
        return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
    }

    if (typeEl) {
        typeEl.addEventListener('change', () => {
            const v = typeEl.value;
            if (iperfBox) iperfBox.style.display = v === 'iperf3' ? 'block' : 'none';
            if (v === 'ntp') portEl.value = 123;
            else if (v === 'udp_echo') portEl.value = 862;
            else if (v === 'iperf3') portEl.value = 5201;
            else portEl.value = 443;
        });
    }

    document.querySelectorAll('.mtr-syn-quick').forEach(btn => {
        btn.addEventListener('click', () => {
            targetEl.value = btn.dataset.target || '';
            if (btn.dataset.port) portEl.value = btn.dataset.port;
            runBtn.click();
        });
    });

    if (runBtn && root) {
        runBtn.addEventListener('click', async () => {
            const target = (targetEl.value || '').trim();
            if (!target) {
                outBox.style.display = 'block';
                outBox.innerHTML = '<div class="alert alert-warning" style="margin-top:10px;">Enter a target hostname, IP, or URL first.</div>';
                return;
            }
            const tType = typeEl.value;
            runBtn.disabled = true;
            outBox.style.display = 'block';
            outBox.innerHTML = '<div style="margin-top:12px;opacity:0.8;"><i class="fa fa-spinner fa-spin"></i> Running ' + esc(tType.replace('_', ' ')) + ' synthetic check against ' + esc(target) + '...</div>';

            try {
                const res = await fetch(root.dataset.runUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': root.dataset.csrf },
                    body: JSON.stringify({
                        test_type: tType,
                        target: target,
                        port: Number(portEl.value || 443),
                        scheme: Number(portEl.value) === 80 ? 'http' : 'https',
                        path: pathEl.value || '/',
                        duration: Number(document.getElementById('syn-duration')?.value || 5),
                        opt_in_confirmed: !!document.getElementById('syn-optin-cb')?.checked
                    })
                });
                const d = await res.json();
                if (!res.ok && !d.rows) {
                    outBox.innerHTML = '<div class="alert alert-danger" style="margin-top:12px;">' + esc(d.error || 'Synthetic check failed.') + '</div>';
                    return;
                }

                if (d.test_type === 'full_experience' && Array.isArray(d.rows)) {
                    const pillCls = d.status === 'healthy' ? 'mtr-syn-ok' : 'mtr-syn-deg';
                    const rowsHtml = d.rows.map(r => {
                        const icon = r.severity === 'ok'
                            ? '<i class="fa fa-check-circle" style="color:#4ade80;margin-right:8px;"></i>'
                            : (r.severity === 'critical'
                                ? '<i class="fa fa-times-circle" style="color:#f87171;margin-right:8px;"></i>'
                                : '<i class="fa fa-exclamation-triangle" style="color:#fbbf24;margin-right:8px;"></i>');
                        return '<div class="mtr-syn-row"><div>' + icon + esc(r.label) + '</div><div style="font-family:monospace;font-weight:600;">' + esc(r.value) + '</div></div>';
                    }).join('');
                    outBox.innerHTML =
                        '<div class="mtr-syn-card">' +
                        '<div style="display:flex;justify-content:space-between;align-items:flex-start;margin-bottom:12px;">' +
                        '<div><div style="font-size:17px;font-weight:700;"><i class="fa fa-cloud" style="opacity:0.7;margin-right:6px;"></i>' + esc(d.target) + '</div>' +
                        '<div style="font-size:11.5px;color:#9ca3af;">Port ' + esc(d.port) + ' (' + esc(String(d.scheme || 'https').toUpperCase()) + ') · ' + esc(d.captured_at || '') + '</div></div>' +
                        '<span class="mtr-syn-pill ' + pillCls + '">' + esc(d.status === 'healthy' ? 'Healthy' : 'Degraded') + '</span></div>' +
                        rowsHtml +
                        '<div style="margin-top:12px;padding-top:10px;border-top:1px solid rgba(255,255,255,0.12);font-size:12.5px;color:#d1d5db;">' +
                        esc(d.diagnosis || '') + '</div></div>';
                } else {
                    outBox.innerHTML =
                        '<div class="mtr-syn-card">' +
                        '<div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">' +
                        '<strong>' + esc(String(d.test_type || tType).toUpperCase()) + ' — ' + esc(d.target || target) + '</strong>' +
                        '<span class="mtr-syn-pill ' + (d.ok ? 'mtr-syn-ok' : 'mtr-syn-crit') + '">' + (d.ok ? 'OK' : 'Failed') + '</span></div>' +
                        '<pre style="margin:0;background:#0b0f16;color:#e5e7eb;border:none;font-size:12px;">' + esc(JSON.stringify(d, null, 2)) + '</pre></div>';
                }
            } catch (e) {
                outBox.innerHTML = '<div class="alert alert-danger" style="margin-top:12px;">Synthetic check request failed.</div>';
            } finally {
                runBtn.disabled = false;
            }
        });
    }
})();
</script>
@endsection

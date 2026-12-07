@extends('layouts.librenmsv1')

@section('title', 'MTR Plugin Settings')

@section('content')
<div class="container-fluid" style="margin-top: 10px; max-width: 980px;">
    <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 12px;">
        <h3 style="margin: 0;"><i class="fa fa-cog"></i> MTR Plugin — Settings</h3>
        <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left"></i> Back to Overview</a>
    </div>

    @if (session('mtr_status'))
        <div class="alert alert-success">{{ session('mtr_status') }}</div>
    @endif
    @if (session('mtr_error'))
        <div class="alert alert-danger">{{ session('mtr_error') }}</div>
    @endif

    <form method="POST" action="{{ route('mtr_plugin.settings.save') }}">
        @csrf

        <div class="panel panel-default">
            <div class="panel-heading"><strong>Local MTR Binary &amp; Defaults</strong></div>
            <div class="panel-body">
                <div class="row">
                    <div class="col-sm-6 form-group">
                        <label>MTR Binary Path</label>
                        <input type="text" name="mtr_binary" class="form-control input-sm" value="{{ $settings['mtr_binary'] }}">
                        <p class="help-block">
                            @if ($binaryCheck['ok'])
                                <span class="text-success"><i class="fa fa-check"></i> {{ $binaryCheck['version'] }}</span>
                            @else
                                <span class="text-danger"><i class="fa fa-times"></i> {{ $binaryCheck['error'] ?? 'Not executable' }}</span>
                            @endif
                        </p>
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Default Protocol</label>
                        <select name="default_protocol" class="form-control input-sm">
                            <option value="icmp" {{ $settings['default_protocol'] === 'icmp' ? 'selected' : '' }}>ICMP</option>
                            <option value="tcp" {{ $settings['default_protocol'] === 'tcp' ? 'selected' : '' }}>TCP</option>
                            <option value="udp" {{ $settings['default_protocol'] === 'udp' ? 'selected' : '' }}>UDP</option>
                        </select>
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Default TCP Port</label>
                        <input type="number" name="default_tcp_port" min="1" max="65535" class="form-control input-sm" value="{{ $settings['default_tcp_port'] }}">
                    </div>
                </div>

                <div class="row">
                    <div class="col-sm-3 form-group">
                        <label>Default Cycles (3–50)</label>
                        <input type="number" name="default_count" min="3" max="50" class="form-control input-sm" value="{{ $settings['default_count'] }}">
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Max Hops (5–64)</label>
                        <input type="number" name="max_hops" min="5" max="64" class="form-control input-sm" value="{{ $settings['max_hops'] }}">
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Timeout (seconds)</label>
                        <input type="number" name="timeout" min="5" max="120" class="form-control input-sm" value="{{ $settings['timeout'] }}">
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Rate Limit / User / Min</label>
                        <input type="number" name="rate_limit_per_minute" min="1" max="120" class="form-control input-sm" value="{{ $settings['rate_limit_per_minute'] }}">
                    </div>
                </div>

                <div class="row">
                    <div class="col-sm-3 form-group">
                        <label>Retention (Days)</label>
                        <input type="number" name="snapshot_retention_days" min="1" max="365" class="form-control input-sm" value="{{ $settings['snapshot_retention_days'] }}">
                    </div>
                    <div class="col-sm-3 form-group">
                        <label>Max Snapshots / Device</label>
                        <input type="number" name="snapshot_max_per_device" min="10" max="1000" class="form-control input-sm" value="{{ $settings['snapshot_max_per_device'] }}">
                    </div>
                    <div class="col-sm-6 form-group" style="padding-top: 22px;">
                        <label class="checkbox-inline"><input type="checkbox" name="allow_custom_targets" value="1" {{ $settings['allow_custom_targets'] ? 'checked' : '' }}> Allow custom targets</label>
                        <label class="checkbox-inline"><input type="checkbox" name="resolve_dns" value="1" {{ $settings['resolve_dns'] ? 'checked' : '' }}> Resolve DNS</label>
                        <label class="checkbox-inline"><input type="checkbox" name="enrich_librenms" value="1" {{ $settings['enrich_librenms'] ? 'checked' : '' }}> Enrich LibreNMS</label>
                        <label class="checkbox-inline"><input type="checkbox" name="enrich_asn" value="1" {{ $settings['enrich_asn'] ? 'checked' : '' }}> Enrich ASN</label>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading"><strong>Alert Transport / n8n Webhook (Auto-Capture on Alert)</strong></div>
            <div class="panel-body">
                <div class="form-group">
                    <label>Webhook Endpoint (POST)</label>
                    <input type="text" class="form-control input-sm" style="font-family: monospace;" value="{{ $webhookUrl }}" readonly>
                    <p class="help-block">Send <code>X-Mtr-Webhook-Secret: &lt;secret&gt;</code> (or Bearer token) with JSON <code>{"device_id": 104, "rule": "High Latency"}</code>.</p>
                </div>
                <div class="row">
                    <div class="col-sm-8 form-group">
                        <label>Webhook Secret @if ($settings['has_db_webhook_secret']) <span class="label label-success">Configured</span> @endif</label>
                        <input type="password" name="webhook_secret" class="form-control input-sm" placeholder="Leave blank to keep existing secret">
                    </div>
                    <div class="col-sm-4 form-group" style="padding-top: 24px;">
                        <label class="checkbox-inline"><input type="checkbox" name="clear_webhook_secret" value="1"> Clear stored secret</label>
                    </div>
                </div>
            </div>
        </div>

        <div class="panel panel-default">
            <div class="panel-heading"><strong>Remote Vantage Probes (<code>probe/mtr-probe.py</code>)</strong></div>
            <div class="panel-body">
                <p class="help-block" style="margin-top: 0;">Deploy <code>probe/mtr-probe.py</code> on distributed pollers or branch Linux hosts to run MTR from multiple locations.</p>
                @php
                    $vantagesList = $settings['vantages'] ?? [];
                    $vantagesList[] = ['id' => '', 'name' => '', 'url' => '', 'secret' => '', 'verify_ssl' => true, 'enabled' => true];
                @endphp
                @foreach ($vantagesList as $i => $v)
                    <div class="row" style="margin-bottom: 8px; padding-bottom: 8px; border-bottom: 1px solid rgba(128,128,128,0.15);">
                        <div class="col-sm-2"><input type="text" name="vantage_id[{{ $i }}]" class="form-control input-sm" placeholder="id (e.g. lon-01)" value="{{ $v['id'] ?? '' }}"></div>
                        <div class="col-sm-3"><input type="text" name="vantage_name[{{ $i }}]" class="form-control input-sm" placeholder="Display Name" value="{{ $v['name'] ?? '' }}"></div>
                        <div class="col-sm-3"><input type="text" name="vantage_url[{{ $i }}]" class="form-control input-sm" placeholder="http://10.42.0.5:8765" value="{{ $v['url'] ?? '' }}"></div>
                        <div class="col-sm-2"><input type="password" name="vantage_secret[{{ $i }}]" class="form-control input-sm" placeholder="Shared secret"></div>
                        <div class="col-sm-2" style="padding-top: 5px;">
                            <label class="checkbox-inline"><input type="checkbox" name="vantage_enabled[{{ $i }}]" value="1" {{ ! empty($v['enabled']) ? 'checked' : '' }}> On</label>
                            <label class="checkbox-inline"><input type="checkbox" name="vantage_verify_ssl[{{ $i }}]" value="1" {{ ! empty($v['verify_ssl']) ? 'checked' : '' }}> SSL</label>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>

        <button type="submit" class="btn btn-primary"><i class="fa fa-save"></i> Save Settings</button>
    </form>
</div>
@endsection

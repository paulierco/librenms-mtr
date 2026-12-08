@extends('layouts.librenmsv1')

@section('title', 'Hop Explorer — '.$ip)

@section('content')
@php
    $dayOpts = [1 => '24h', 7 => '7d', 30 => '30d', 0 => 'All'];
@endphp

<style>
.mtr-hop-hero { background: #14181f; color: #f3f4f6; border-radius: 10px; padding: 18px 20px; border: 1px solid rgba(255,255,255,0.1); margin-bottom: 16px; }
.mtr-hop-kpi-lbl { font-size: 11.5px; color: #9ca3af; }
.mtr-hop-kpi-val { font-size: 24px; font-weight: 700; margin-top: 2px; color: #f9fafb; }
.mtr-hop-pill { display: inline-block; padding: 3px 10px; border-radius: 12px; font-size: 11.5px; font-weight: 600; }
.mtr-hop-pill-deg { background: rgba(239,68,68,0.22); color: #fca5a5; }
.mtr-hop-pill-warn { background: rgba(245,158,11,0.22); color: #fcd34d; }
.mtr-hop-pill-ok { background: rgba(34,197,94,0.22); color: #86efac; }
</style>

<div class="container-fluid" style="margin-top: 10px;">
    <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
        <div>
            <h3 style="margin: 0;"><i class="fa fa-share-alt"></i> Hop Explorer: <code style="font-size: 18px;">{{ $ip }}</code></h3>
        </div>
        <div style="display: flex; gap: 6px; flex-wrap: wrap; align-items: center;">
            <div class="btn-group btn-group-sm">
                @foreach ($dayOpts as $dVal => $dLabel)
                    <a href="{{ route('mtr_plugin.hops.show', ['ip' => $ip, 'days' => $dVal]) }}" class="btn btn-default {{ (int) $days === (int) $dVal ? 'active' : '' }}">{{ $dLabel }}</a>
                @endforeach
            </div>
            <a href="{{ route('mtr_plugin.hops', ['days' => $days]) }}" class="btn btn-default btn-sm"><i class="fa fa-arrow-left"></i> All Hops</a>
            <a href="{{ route('mtr_plugin.incidents') }}" class="btn btn-default btn-sm"><i class="fa fa-sitemap"></i> Incidents / RCA</a>
            <a href="{{ route('mtr_plugin.overview') }}" class="btn btn-default btn-sm"><i class="fa fa-globe"></i> Fleet Overview</a>
        </div>
    </div>

    @if ($hop === null)
        <div class="alert alert-info">
            No MTR observations found for <code>{{ $ip }}</code> in the selected lookback window. Try expanding to <strong>All</strong> above.
        </div>
    @else
        @php
            $st = (string) ($hop['status'] ?? 'Healthy');
            $stPill = $st === 'Degraded' ? 'mtr-hop-pill-deg' : ($st === 'Warning' ? 'mtr-hop-pill-warn' : 'mtr-hop-pill-ok');
            $subtitleParts = [];
            if (! empty($hop['librenms_hostname'])) {
                $subtitleParts[] = $hop['librenms_hostname'].(! empty($hop['librenms_interface']) ? ' ('.$hop['librenms_interface'].')' : '');
            } elseif (! empty($hop['host']) && $hop['host'] !== $hop['ip']) {
                $subtitleParts[] = $hop['host'];
            }
            if (! empty($hop['owner_label'])) {
                $subtitleParts[] = $hop['owner_label'];
            } elseif (! empty($hop['asn'])) {
                $subtitleParts[] = $hop['asn'];
            }
            $subtitle = implode(' · ', $subtitleParts);
            $upHops = (array) ($hop['upstream_hops'] ?? []);
            $downHops = (array) ($hop['downstream_hops'] ?? []);
            $graphRows = max(1, count($upHops), count($downHops));
            $graphH = max(150, ($graphRows * 46) + 28);
            $midY = (int) round($graphH / 2);
            $hist = (array) ($hop['history'] ?? []);
        @endphp

        {{-- Hero Summary Card (matches mockup) --}}
        <div class="mtr-hop-hero">
            <div style="display: flex; justify-content: space-between; align-items: flex-start; flex-wrap: wrap; gap: 10px;">
                <div>
                    <div style="font-size: 20px; font-weight: 700; font-family: monospace;">
                        <i class="fa fa-sitemap" style="opacity: 0.7; margin-right: 6px;"></i>{{ $hop['ip'] }}
                    </div>
                    <div style="font-size: 13px; color: #9ca3af; margin-top: 2px;">
                        {{ $subtitle !== '' ? $subtitle : ucfirst((string) $hop['kind']) }}
                        @if (! empty($hop['librenms_device_id']))
                            · <a href="{{ route('device', ['device' => $hop['librenms_device_id']]) }}" style="color: #60a5fa;">Open in LibreNMS →</a>
                        @endif
                    </div>
                </div>
                <span class="mtr-hop-pill {{ $stPill }}">{{ $st }}</span>
            </div>

            <div class="row" style="margin-top: 16px;">
                <div class="col-xs-6 col-sm-3" style="margin-bottom: 10px;">
                    <div class="mtr-hop-kpi-lbl">Paths traversing hop</div>
                    <div class="mtr-hop-kpi-val">{{ (int) $hop['paths_count'] }}</div>
                </div>
                <div class="col-xs-6 col-sm-3" style="margin-bottom: 10px;">
                    <div class="mtr-hop-kpi-lbl">Affected locations</div>
                    <div class="mtr-hop-kpi-val">{{ (int) $hop['affected_locations_count'] }}</div>
                </div>
                <div class="col-xs-6 col-sm-3" style="margin-bottom: 10px;">
                    <div class="mtr-hop-kpi-lbl">Average RTT</div>
                    <div class="mtr-hop-kpi-val">{{ number_format((float) $hop['avg_rtt'], 1) }} ms</div>
                </div>
                <div class="col-xs-6 col-sm-3" style="margin-bottom: 10px;">
                    <div class="mtr-hop-kpi-lbl">Degraded paths</div>
                    <div class="mtr-hop-kpi-val" style="color: {{ (int) $hop['degraded_paths_count'] > 0 ? '#f87171' : '#86efac' }};">{{ (int) $hop['degraded_paths_count'] }}</div>
                </div>
            </div>

            <div style="display: flex; flex-wrap: wrap; gap: 18px; font-size: 11.5px; color: #9ca3af; padding-top: 10px; margin-top: 4px; border-top: 1px solid rgba(255,255,255,0.1);">
                <span><strong>First seen:</strong> {{ $hop['first_seen'] }}</span>
                <span><strong>Last seen:</strong> {{ $hop['last_seen'] }}</span>
                <span><strong>Min / Max RTT:</strong> {{ number_format((float) $hop['min_rtt'], 1) }} / {{ number_format((float) $hop['max_rtt'], 1) }} ms</span>
                <span><strong>Avg / Max Loss:</strong> {{ number_format((float) $hop['avg_loss'], 1) }}% / {{ number_format((float) $hop['max_loss'], 1) }}%</span>
                <span><strong>Route changes:</strong> {{ (int) $hop['route_changes_count'] }}</span>
                <span><strong>Observations:</strong> {{ (int) $hop['observations'] }}</span>
            </div>

            {{-- Recently affected / traversing paths table --}}
            <div style="margin-top: 14px; padding-top: 12px; border-top: 1px solid rgba(255,255,255,0.1);">
                <div style="font-size: 13.5px; font-weight: 600; margin-bottom: 8px;">Recently affected &amp; traversing paths</div>
                <div class="table-responsive" style="max-height: 260px; overflow-y: auto;">
                    <table class="table table-condensed" style="margin-bottom: 0; font-size: 12px; color: #e5e7eb;">
                        <thead>
                            <tr style="color: #9ca3af; border-bottom: 1px solid rgba(255,255,255,0.12);">
                                <th>Destination</th>
                                <th>Site</th>
                                <th>Probe</th>
                                <th class="text-right">Hop RTT</th>
                                <th class="text-right">Hop Loss</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ((array) ($hop['paths'] ?? []) as $p)
                                @php
                                    $b = (string) ($p['badge'] ?? 'Healthy');
                                    $bCls = $b === 'Loss' ? 'mtr-hop-pill-deg' : ($b === 'Latency' ? 'mtr-hop-pill-warn' : 'mtr-hop-pill-ok');
                                @endphp
                                <tr style="border-top: 1px solid rgba(255,255,255,0.06);">
                                    <td>
                                        @if (! empty($p['device_id']))
                                            <a href="{{ route('device.mtr', ['device' => $p['device_id']]) }}" style="color: #93c5fd; font-weight: 600;">{{ $p['destination'] }}</a>
                                        @else
                                            <a href="{{ route('mtr_plugin.target.show', ['target' => $p['target'], 'label' => $p['destination']]) }}" style="color: #93c5fd; font-weight: 600;">{{ $p['destination'] }}</a>
                                        @endif
                                    </td>
                                    <td>{{ $p['site'] }}</td>
                                    <td>{{ $p['probe'] }}</td>
                                    <td class="text-right" style="font-family: monospace;">{{ number_format((float) $p['hop_rtt'], 1) }} ms</td>
                                    <td class="text-right" style="font-family: monospace;">{{ number_format((float) $p['hop_loss'], 1) }}%</td>
                                    <td><span class="mtr-hop-pill {{ $bCls }}">{{ $b }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- Correlated LibreNMS Interface & Device Telemetry --}}
        @if (! empty($correlatedMetrics))
            @php
                $cm = $correlatedMetrics;
                $cmIf = is_array($cm['interface'] ?? null) ? $cm['interface'] : null;
                $cmOpt = is_array($cm['optical'] ?? null) ? $cm['optical'] : null;
                $cmBgp = is_array($cm['bgp'] ?? null) ? $cm['bgp'] : null;
                $cmDiag = is_array($cm['diagnosis'] ?? null) ? $cm['diagnosis'] : [];
                $cmMap = (string) ($cm['mapping_confidence'] ?? 'device_only');
                $cmMapBadge = $cmMap === 'confirmed' ? 'label-success' : ($cmMap === 'inferred' ? 'label-warning' : 'label-default');
                $cmMapLabel = $cmMap === 'confirmed' ? 'Confirmed IP → Interface Mapping' : ($cmMap === 'inferred' ? 'Inferred Interface Mapping' : 'Device-Level Metrics Only');
                $cmSev = (string) ($cmDiag['severity'] ?? 'info');
                $cmAlertCls = $cmSev === 'critical' ? 'alert-danger' : ($cmSev === 'warning' ? 'alert-warning' : 'alert-info');
            @endphp
            <div class="panel panel-default">
                <div class="panel-heading" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 6px;">
                    <strong><i class="fa fa-stethoscope"></i> Correlated Path Diagnostics — LibreNMS Interface &amp; Device Telemetry</strong>
                    <span class="label {{ $cmMapBadge }}">{{ $cmMapLabel }}</span>
                </div>
                <div class="panel-body">
                    <div class="alert {{ $cmAlertCls }}" style="margin-bottom: 12px; padding: 10px 12px;">
                        <strong>Suspected cause: {{ $cmDiag['suspected_cause'] ?? 'No anomaly' }}</strong>
                        <div style="margin-top: 3px; font-size: 12.5px;">{{ $cmDiag['narrative'] ?? '' }}</div>
                    </div>

                    <div class="row" style="font-size: 12px; margin-bottom: 10px;">
                        @if ($cmIf !== null)
                            <div class="col-sm-3" style="margin-bottom: 8px;">
                                <div class="text-muted">Interface / Speed</div>
                                <strong>{{ $cmIf['ifName'] }}</strong> <small>({{ $cmIf['speed_human'] ?: 'n/a' }})</small>
                                <div>Status: <code>{{ $cmIf['oper_status'] }}</code></div>
                            </div>
                            <div class="col-sm-3" style="margin-bottom: 8px;">
                                <div class="text-muted">Interface Utilization</div>
                                <strong style="color: {{ ($cmIf['max_util_pct'] ?? 0) >= 85 ? '#d9534f' : '#5cb85c' }};">{{ number_format((float) ($cmIf['max_util_pct'] ?? 0), 1) }}% peak</strong>
                                <div style="font-family: monospace;">In {{ number_format((float) ($cmIf['in_util_pct'] ?? 0), 1) }}% · Out {{ number_format((float) ($cmIf['out_util_pct'] ?? 0), 1) }}%</div>
                            </div>
                            <div class="col-sm-3" style="margin-bottom: 8px;">
                                <div class="text-muted">Errors / CRC / Discards</div>
                                <div style="font-family: monospace;">Err: {{ (int) $cmIf['in_errors_delta'] }} in / {{ (int) $cmIf['out_errors_delta'] }} out · CRC: {{ (int) $cmIf['crc_errors'] }}</div>
                                <div style="font-family: monospace;">Discards: {{ (int) $cmIf['in_discards_delta'] }} in / {{ (int) $cmIf['out_discards_delta'] }} out</div>
                            </div>
                        @endif
                        <div class="col-sm-3" style="margin-bottom: 8px;">
                            <div class="text-muted">Device Health &amp; Optical</div>
                            <div>CPU: <strong>{{ $cm['cpu_pct'] !== null ? number_format((float) $cm['cpu_pct'], 1).'%' : 'n/a' }}</strong> · Uptime: <strong>{{ $cm['uptime_human'] ?? 'n/a' }}</strong></div>
                            <div>
                                @if ($cmOpt !== null)
                                    Optical: RX {{ $cmOpt['rx_dbm'] ?? 'n/a' }} / TX {{ $cmOpt['tx_dbm'] ?? 'n/a' }} dBm
                                @else
                                    If Flaps (24h): {{ (int) ($cm['interface_status_changes_24h'] ?? 0) }}
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="row" style="font-size: 12px;">
                        <div class="col-sm-4">
                            <strong>BGP Neighbors:</strong>
                            @if ($cmBgp !== null)
                                {{ (int) $cmBgp['established'] }}/{{ (int) $cmBgp['total'] }} established
                                @if ((int) ($cmBgp['down_count'] ?? 0) > 0)
                                    <span class="label label-danger">{{ (int) $cmBgp['down_count'] }} down</span>
                                @endif
                            @else
                                <span class="text-muted">None</span>
                            @endif
                        </div>
                        <div class="col-sm-8">
                            <strong>Active Alerts ({{ count((array) ($cm['active_alerts'] ?? [])) }}):</strong>
                            @forelse ((array) ($cm['active_alerts'] ?? []) as $al)
                                <span class="label label-danger" style="margin-right: 4px;">{{ $al['rule'] }}</span>
                            @empty
                                <span class="text-success">None</span>
                            @endforelse
                        </div>
                    </div>

                    @if (! empty($cm['recent_events']))
                        <details style="margin-top: 8px; font-size: 11.5px;">
                            <summary style="cursor: pointer; font-weight: 600;">Recent LibreNMS Eventlog ({{ count($cm['recent_events']) }})</summary>
                            <ul style="margin: 6px 0 0 0; padding-left: 18px;">
                                @foreach ($cm['recent_events'] as $ev)
                                    <li><code>{{ $ev['datetime'] }}</code> [{{ $ev['type'] }}] {{ $ev['message'] }}</li>
                                @endforeach
                            </ul>
                        </details>
                    @endif
                </div>
            </div>
        @endif

        {{-- Layer 3 Neighbor Dependency Graph & Historical Performance --}}
        <div class="row">
            <div class="col-md-7">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong><i class="fa fa-sitemap"></i> Layer 3 Neighbor Dependency Graph (Upstream → Hop → Downstream)</strong></div>
                    <div class="panel-body" style="overflow-x: auto;">
                        <svg viewBox="0 0 740 {{ $graphH }}" style="width: 100%; max-width: 740px; height: auto; display: block;">
                            {{-- Upstream neighbors (N-1) --}}
                            @foreach ($upHops as $uIdx => $u)
                                @php
                                    $uy = 16 + ($uIdx * 46);
                                    $uMid = $uy + 18;
                                @endphp
                                <path d="M 210 {{ $uMid }} C 250 {{ $uMid }}, 250 {{ $midY }}, 275 {{ $midY }}" fill="none" stroke="#60a5fa" stroke-width="1.8" stroke-opacity="0.7" />
                                <a href="{{ route('mtr_plugin.hops.show', ['ip' => $u['ip'], 'days' => $days]) }}">
                                    <rect x="10" y="{{ $uy }}" width="200" height="36" rx="6" fill="rgba(59,130,246,0.1)" stroke="#3b82f6" stroke-width="1.2" />
                                    <text x="110" y="{{ $uy + 15 }}" text-anchor="middle" fill="currentColor" font-size="11" font-family="monospace" font-weight="600">{{ $u['ip'] }}</text>
                                    <text x="110" y="{{ $uy + 29 }}" text-anchor="middle" fill="currentColor" opacity="0.7" font-size="10">{{ mb_strimwidth((string) ($u['host'] !== $u['ip'] ? $u['host'] : 'Upstream'), 0, 22, '…') }} ({{ (int) $u['count'] }}×)</text>
                                </a>
                            @endforeach
                            @if (count($upHops) === 0)
                                <text x="110" y="{{ $midY }}" text-anchor="middle" fill="currentColor" opacity="0.5" font-size="11">First hop (no upstream)</text>
                            @endif

                            {{-- Downstream neighbors (N+1) --}}
                            @foreach ($downHops as $dIdx => $dn)
                                @php
                                    $dy = 16 + ($dIdx * 46);
                                    $dMid = $dy + 18;
                                @endphp
                                <path d="M 465 {{ $midY }} C 495 {{ $midY }}, 495 {{ $dMid }}, 530 {{ $dMid }}" fill="none" stroke="#34d399" stroke-width="1.8" stroke-opacity="0.7" />
                                <a href="{{ route('mtr_plugin.hops.show', ['ip' => $dn['ip'], 'days' => $days]) }}">
                                    <rect x="530" y="{{ $dy }}" width="200" height="36" rx="6" fill="rgba(16,185,129,0.1)" stroke="#10b981" stroke-width="1.2" />
                                    <text x="630" y="{{ $dy + 15 }}" text-anchor="middle" fill="currentColor" font-size="11" font-family="monospace" font-weight="600">{{ $dn['ip'] }}</text>
                                    <text x="630" y="{{ $dy + 29 }}" text-anchor="middle" fill="currentColor" opacity="0.7" font-size="10">{{ mb_strimwidth((string) ($dn['host'] !== $dn['ip'] ? $dn['host'] : 'Downstream'), 0, 22, '…') }} ({{ (int) $dn['count'] }}×)</text>
                                </a>
                            @endforeach
                            @if (count($downHops) === 0)
                                <text x="630" y="{{ $midY }}" text-anchor="middle" fill="currentColor" opacity="0.5" font-size="11">Destination hop (no downstream)</text>
                            @endif

                            {{-- Center Selected Hop --}}
                            <rect x="275" y="{{ $midY - 28 }}" width="190" height="56" rx="8" fill="rgba(239,68,68,0.14)" stroke="{{ $st === 'Degraded' ? '#ef4444' : ($st === 'Warning' ? '#f59e0b' : '#3b82f6') }}" stroke-width="2" />
                            <text x="370" y="{{ $midY - 4 }}" text-anchor="middle" fill="currentColor" font-size="12" font-family="monospace" font-weight="700">{{ $hop['ip'] }}</text>
                            <text x="370" y="{{ $midY + 14 }}" text-anchor="middle" fill="currentColor" opacity="0.8" font-size="10.5">{{ number_format((float) $hop['avg_rtt'], 1) }} ms · {{ number_format((float) $hop['avg_loss'], 1) }}% loss</text>
                        </svg>
                        <small class="text-muted">Click any upstream or downstream neighbor IP to pivot across the Layer 3 dependency graph.</small>
                    </div>
                </div>
            </div>

            <div class="col-md-5">
                <div class="panel panel-default">
                    <div class="panel-heading"><strong><i class="fa fa-line-chart"></i> Historical Hop Performance ({{ count($hist) }} samples)</strong></div>
                    <div class="panel-body">
                        @if (count($hist) >= 2)
                            @php
                                $maxH = 1.0;
                                foreach ($hist as $pt) {
                                    $maxH = max($maxH, (float) ($pt['avg_rtt'] ?? 0.0));
                                }
                                $pts = [];
                                $nPts = count($hist);
                                foreach ($hist as $hi => $pt) {
                                    $px = 36 + (($hi / max(1, $nPts - 1)) * 340);
                                    $py = 128 - (((float) ($pt['avg_rtt'] ?? 0.0) / $maxH) * 108);
                                    $pts[] = round($px, 1).','.round($py, 1);
                                }
                            @endphp
                            <svg viewBox="0 0 390 150" style="width: 100%; height: auto; display: block;">
                                <line x1="36" y1="20" x2="376" y2="20" stroke="currentColor" stroke-opacity="0.12" />
                                <line x1="36" y1="74" x2="376" y2="74" stroke="currentColor" stroke-opacity="0.12" />
                                <line x1="36" y1="128" x2="376" y2="128" stroke="currentColor" stroke-opacity="0.2" />
                                <text x="2" y="24" font-size="9" fill="currentColor" opacity="0.6">{{ number_format($maxH, 0) }}ms</text>
                                <text x="2" y="130" font-size="9" fill="currentColor" opacity="0.6">0ms</text>
                                <polyline fill="none" stroke="#3b82f6" stroke-width="2" points="{{ implode(' ', $pts) }}" />
                                @foreach ($hist as $hi => $pt)
                                    @if ((float) ($pt['loss'] ?? 0.0) > 0)
                                        @php
                                            $bx = 36 + (($hi / max(1, $nPts - 1)) * 340);
                                            $bh = min(108, ((float) $pt['loss'] / 100.0) * 108);
                                        @endphp
                                        <rect x="{{ round($bx - 2, 1) }}" y="{{ round(128 - $bh, 1) }}" width="4" height="{{ round($bh, 1) }}" fill="#ef4444" fill-opacity="0.65" />
                                    @endif
                                @endforeach
                            </svg>
                            <small class="text-muted">Blue line: Hop Avg RTT (ms) · Red bars: Hop Packet Loss (%)</small>
                        @else
                            <p class="text-muted" style="margin: 0;">At least 2 observations are needed to render the historical performance chart.</p>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        {{-- Route Change History --}}
        @if (! empty($hop['route_changes']))
            <div class="panel panel-default">
                <div class="panel-heading"><strong><i class="fa fa-exchange"></i> Route Change Frequency &amp; Events ({{ (int) $hop['route_changes_count'] }})</strong></div>
                <div class="table-responsive">
                    <table class="table table-condensed table-striped" style="margin-bottom: 0; font-size: 12px;">
                        <thead>
                            <tr><th>Timestamp (UTC)</th><th>Destination</th><th>Probe</th><th>Route Change</th></tr>
                        </thead>
                        <tbody>
                            @foreach ((array) $hop['route_changes'] as $rc)
                                <tr>
                                    <td style="font-family: monospace;">{{ $rc['timestamp'] }}</td>
                                    <td>{{ $rc['destination'] }} <small class="text-muted">({{ $rc['target'] }})</small></td>
                                    <td>{{ $rc['probe'] }}</td>
                                    <td>{{ $rc['change'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif
    @endif
</div>
@endsection

@if (! empty($vantageTraces))
@php
    $latestRunAt = '';
    $worstLoss = 0.0;
    foreach ($vantageTraces as $vt) {
        $ts = (string) ($vt['captured_at'] ?? '');
        if ($ts !== '' && ($latestRunAt === '' || $ts > $latestRunAt)) {
            $latestRunAt = $ts;
        }
        $vl = (float) ($vt['end_to_end_loss'] ?? 0.0);
        if ($vl > $worstLoss) {
            $worstLoss = $vl;
        }
    }
    $latestRunDisplay = $latestRunAt !== '' ? str_replace('T', ' ', substr($latestRunAt, 0, 19)) . ' UTC' : '';
@endphp
<div class="tw:mb-5 tw:rounded-lg tw:border tw:border-gray-300 tw:shadow-sm tw:dark:border-dark-gray-200">
    <div class="tw:px-4 tw:py-2.5 tw:bg-neutral-100 tw:border-b tw:border-gray-300 tw:text-neutral-700 tw:dark:bg-dark-gray-200 tw:dark:border-zinc-800 tw:dark:text-dark-white-200" style="display: flex; justify-content: space-between; align-items: center; gap: 8px; flex-wrap: wrap;">
        <strong><i class="fa fa-share-alt"></i> {{ count($vantageTraces) > 1 ? 'Combined Multi-Vantage Path Topology' : 'MTR Path Topology' }}</strong>
        <div style="display: flex; align-items: center; gap: 10px; flex-wrap: wrap;">
            <span class="label {{ $worstLoss > 0 ? 'label-danger' : 'label-success' }}" style="font-family: monospace; font-size: 11px;" title="End-to-end packet loss">{{ number_format($worstLoss, 1) }}% loss</span>
            @if ($latestRunDisplay !== '')
                <small style="font-family: monospace; font-size: 11px; opacity: 0.72;" title="Most recent MTR capture shown in this topology"><i class="fa fa-clock-o"></i> {{ $latestRunDisplay }}</small>
            @endif
            <a href="{{ $mtrUrl }}" style="font-size: 12px; font-weight: 600;">Open MTR Tab <i class="fa fa-arrow-right"></i></a>
        </div>
    </div>
    <div class="tw:flex tw:min-w-0 tw:flex-col tw:bg-white tw:dark:bg-dark-gray-400">
        <div class="tw:px-4 tw:py-3" style="overflow-x: auto;">
            <div id="mtr-overview-topo-{{ (int) $device->device_id }}"></div>
        </div>
    </div>
</div>
<script>
(function () {
    const wrap = document.getElementById('mtr-overview-topo-{{ (int) $device->device_id }}');
    if (!wrap) return;
    const vantageTraces = @json($vantageTraces);
    if (!Array.isArray(vantageTraces) || !vantageTraces.length) return;

    function esc(s) { return String(s ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m])); }
    function hopColor(h) {
        const isLoss = h.loss_classification === 'loss_origin' || h.loss_classification === 'loss_propagated' || h.loss_classification === 'target_unreachable';
        if (isLoss) return '#d9534f';
        if (h.is_timeout) return '#777';
        if (h.kind === 'internal') return '#337ab7';
        if (h.kind === 'private') return '#5bc0de';
        return '#f0ad4e';
    }

    const nodes = new Map();
    const edges = [];
    vantageTraces.forEach((vt, vIdx) => {
        const srcKey = 'src:' + vt.vantage_id;
        const cleanSrc = String(vt.vantage_name || vt.vantage_id).replace(/\s*\(.*$/, '').trim().slice(0, 15) || vt.vantage_id;
        const srcLoss = Number(vt.end_to_end_loss || 0);
        nodes.set(srcKey, {
            key: srcKey, col: 0, label: cleanSrc, sub: 'Poller',
            rttText: Number(vt.avg_rtt || 0).toFixed(1) + ' ms',
            lossText: srcLoss.toFixed(0) + '%',
            color: '#337ab7', kind: 'src', order: vIdx,
            avg: Number(vt.avg_rtt || 0), loss: srcLoss
        });
        let prevKey = srcKey;
        (vt.hops || []).forEach((h, hIdx) => {
            const ip = (h.ip || '').trim();
            const nodeKey = ip ? ('ip:' + ip) : ('to:' + vt.vantage_id + ':' + h.hop);
            const col = hIdx + 1;
            const lastMs = Number(h.last || h.avg || 0);
            const lossPct = Number(h.loss || 0);
            const rttStr = h.is_timeout ? 'timeout' : (lastMs.toFixed(1) + ' ms');
            const lossStr = h.is_timeout ? '' : (lossPct.toFixed(0) + '%');
            if (!nodes.has(nodeKey)) {
                nodes.set(nodeKey, {
                    key: nodeKey, col: col,
                    label: (h.device_hostname || h.host || '???').slice(0, 16),
                    sub: ip || 'timeout', rttText: rttStr, lossText: lossStr,
                    color: hopColor(h), loss: lossPct,
                    avg: Number(h.avg || 0), last: lastMs, order: vIdx
                });
            } else {
                const ex = nodes.get(nodeKey);
                ex.col = Math.max(ex.col, col);
                if (lossPct > (ex.loss || 0)) {
                    ex.loss = lossPct; ex.color = '#d9534f'; ex.rttText = rttStr; ex.lossText = lossStr;
                } else if (!h.is_timeout && lastMs > 0 && (!ex.last || lastMs > ex.last)) {
                    ex.last = lastMs; ex.rttText = rttStr; ex.lossText = lossStr;
                }
            }
            edges.push({ from: prevKey, to: nodeKey, loss: lossPct });
            prevKey = nodeKey;
        });
    });

    const cols = {};
    let maxCol = 0;
    nodes.forEach(n => {
        maxCol = Math.max(maxCol, n.col);
        if (!cols[n.col]) cols[n.col] = [];
        cols[n.col].push(n);
    });
    const maxRows = Math.max(...Object.values(cols).map(c => c.length), 1);
    const colW = 156, rowH = 64, padX = 14, padY = 14;
    const W = Math.max(460, (maxCol + 1) * colW + padX * 2);
    const H = Math.max(110, maxRows * rowH + padY * 2);

    Object.keys(cols).forEach(cIdx => {
        const list = cols[cIdx];
        const totalH = list.length * rowH;
        const startY = (H - totalH) / 2 + rowH / 2;
        list.forEach((n, rIdx) => {
            n.x = padX + Number(cIdx) * colW + 62;
            n.y = startY + rIdx * rowH;
        });
    });

    let svg = '<svg style="width:100%;min-width:' + W + 'px;height:auto;display:block;" viewBox="0 0 ' + W + ' ' + H + '">';
    edges.forEach(e => {
        const a = nodes.get(e.from), b = nodes.get(e.to);
        if (!a || !b) return;
        const mx = (a.x + b.x) / 2;
        const stroke = e.loss > 0 ? '#d9534f' : 'rgba(128,128,128,0.45)';
        svg += '<path d="M ' + (a.x + 58) + ' ' + a.y + ' C ' + mx + ' ' + a.y + ', ' + mx + ' ' + b.y + ', ' + (b.x - 58) + ' ' + b.y + '" fill="none" stroke="' + stroke + '" stroke-width="' + (e.loss > 0 ? '2' : '1.4') + '" />';
    });
    nodes.forEach(n => {
        const lCol = (n.loss || 0) > 0 ? '#d9534f' : '#2e9e4f';
        svg += '<g><title>' + esc(n.label) + ' (' + esc(n.sub) + ')' + (n.last ? (' — Last ' + n.last.toFixed(1) + 'ms, Avg ' + (n.avg || 0).toFixed(1) + 'ms, Loss ' + (n.loss || 0).toFixed(1) + '%') : '') + '</title>';
        svg += '<rect x="' + (n.x - 58) + '" y="' + (n.y - 24) + '" width="116" height="48" rx="5" fill="rgba(128,128,128,0.06)" stroke="' + n.color + '" stroke-width="1.6" />';
        svg += '<text x="' + n.x + '" y="' + (n.y - 8) + '" text-anchor="middle" font-size="10" font-weight="600" fill="currentColor" font-family="monospace">' + esc(n.label) + '</text>';
        svg += '<text x="' + n.x + '" y="' + (n.y + 5) + '" text-anchor="middle" font-size="9" fill="currentColor" opacity="0.68" font-family="monospace">' + esc(n.sub) + '</text>';
        svg += '<text x="' + n.x + '" y="' + (n.y + 18) + '" text-anchor="middle" font-size="9.5" font-weight="700" font-family="monospace"><tspan fill="#337ab7">' + esc(n.rttText || '') + '</tspan>' + (n.lossText ? (' <tspan fill="' + lCol + '">· ' + esc(n.lossText) + '</tspan>') : '') + '</text>';
        svg += '</g>';
    });
    svg += '</svg>';
    wrap.innerHTML = svg;
})();
</script>
@endif

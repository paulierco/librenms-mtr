<?php

declare(strict_types=1);

require_once __DIR__.'/../src/Contracts/ErrorCode.php';
require_once __DIR__.'/../src/Contracts/LossClassification.php';
require_once __DIR__.'/../src/Contracts/TelemetryStatus.php';
require_once __DIR__.'/../src/Contracts/MtrException.php';
require_once __DIR__.'/../src/DTO/HopMetric.php';
require_once __DIR__.'/../src/DTO/TraceResult.php';
require_once __DIR__.'/../src/Analysis/MtrOutputParser.php';
require_once __DIR__.'/../src/Analysis/LossAnalyzer.php';
require_once __DIR__.'/../src/Analysis/LatencyAnalyzer.php';
require_once __DIR__.'/../src/Execution/ProbeClient.php';
require_once __DIR__.'/../src/Services/SettingsStore.php';
require_once __DIR__.'/../src/Services/MtrRunner.php';
require_once __DIR__.'/../src/Services/PrefixClassifier.php';
require_once __DIR__.'/../src/Services/HopEnricher.php';
require_once __DIR__.'/../src/Services/SnapshotStore.php';
require_once __DIR__.'/../src/Services/MtrDataService.php';
require_once __DIR__.'/../src/Services/MtrJobQueue.php';
require_once __DIR__.'/../src/Services/ProbeSecurityPolicy.php';
require_once __DIR__.'/../src/Services/FleetIncidentCorrelator.php';
require_once __DIR__.'/../src/Services/HopExplorerService.php';
require_once __DIR__.'/../src/Services/LibreNmsMetricsCorrelator.php';
require_once __DIR__.'/../src/Services/AdaptiveBaselineEngine.php';
require_once __DIR__.'/../src/Services/AdaptiveProbingPolicy.php';
require_once __DIR__.'/../src/Services/GlobalHealthMapService.php';
require_once __DIR__.'/../src/Services/BidirectionalMtrService.php';
require_once __DIR__.'/../src/Services/RouteFingerprintAnalyzer.php';
require_once __DIR__.'/../src/Services/MtuDiscoveryService.php';
require_once __DIR__.'/../src/Services/SyntheticMonitorService.php';
require_once __DIR__.'/../src/Services/MtrApiEvidenceService.php';
require_once __DIR__.'/../src/Services/LanTopologyCorrelator.php';
require_once __DIR__.'/../src/Services/ResponsibilityDetector.php';
require_once __DIR__.'/../src/Services/SiteWorkspaceService.php';
require_once __DIR__.'/../src/Services/RemoteProbeInstaller.php';

use LibreNMS\Plugins\Mtr\Services\AdaptiveBaselineEngine;
use LibreNMS\Plugins\Mtr\Services\AdaptiveProbingPolicy;
use LibreNMS\Plugins\Mtr\Services\BidirectionalMtrService;
use LibreNMS\Plugins\Mtr\Services\FleetIncidentCorrelator;
use LibreNMS\Plugins\Mtr\Services\GlobalHealthMapService;
use LibreNMS\Plugins\Mtr\Services\HopEnricher;
use LibreNMS\Plugins\Mtr\Services\HopExplorerService;
use LibreNMS\Plugins\Mtr\Services\LanTopologyCorrelator;
use LibreNMS\Plugins\Mtr\Services\LibreNmsMetricsCorrelator;
use LibreNMS\Plugins\Mtr\Services\ResponsibilityDetector;
use LibreNMS\Plugins\Mtr\Services\SiteWorkspaceService;
use LibreNMS\Plugins\Mtr\Services\MtrApiEvidenceService;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\MtrJobQueue;
use LibreNMS\Plugins\Mtr\Services\MtrRunner;
use LibreNMS\Plugins\Mtr\Services\MtuDiscoveryService;
use LibreNMS\Plugins\Mtr\Services\PrefixClassifier;
use LibreNMS\Plugins\Mtr\Services\ProbeSecurityPolicy;
use LibreNMS\Plugins\Mtr\Services\RemoteProbeInstaller;
use LibreNMS\Plugins\Mtr\Services\RouteFingerprintAnalyzer;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use LibreNMS\Plugins\Mtr\Services\SnapshotStore;
use LibreNMS\Plugins\Mtr\Services\SyntheticMonitorService;

$passed = 0;

function ok(bool $cond, string $msg): void
{
    global $passed;
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$msg}\n";
}

// 1. Target validation & shell injection defense
ok(MtrRunner::validateTarget('10.10.0.1') === '10.10.0.1', 'accepts IPv4 target');
ok(MtrRunner::validateTarget('2001:db8::1') === '2001:db8::1', 'accepts IPv6 target');
ok(MtrRunner::validateTarget('core-rtr-01.corp.net') === 'core-rtr-01.corp.net', 'accepts hostname target');

foreach (['-n', '1.1.1.1; id', '1.1.1.1 && whoami', 'host$(id)', 'a b', ''] as $bad) {
    $threw = false;
    try {
        MtrRunner::validateTarget($bad);
    } catch (RuntimeException) {
        $threw = true;
    }
    ok($threw, "rejects unsafe target: {$bad}");
}

// 2. Argv construction
$argv = MtrRunner::buildArgv('/usr/bin/mtr', '10.0.0.1', 'tcp', 20, 30, 443, false);
ok($argv === ['/usr/bin/mtr', '--json', '-c', '20', '-m', '30', '-n', '-T', '-P', '443', '--', '10.0.0.1'], 'builds TCP argv cleanly');

// 3. Parse MTR JSON + distinguish benign ICMP rate-limiting from real propagating loss
$sampleJson = json_encode([
    'report' => [
        'mtr' => ['src' => 'poller-01', 'dst' => '10.42.100.1'],
        'hubs' => [
            ['count' => 1, 'host' => 'gw.corp.net (10.10.0.1)', 'Loss%' => 0.0, 'Snt' => 20, 'Last' => 0.5, 'Avg' => 0.5, 'Best' => 0.3, 'Wrst' => 0.9, 'StDev' => 0.1],
            ['count' => 2, 'host' => 'core.isp.net (4.69.10.1)', 'Loss%' => 40.0, 'Snt' => 20, 'Last' => 5.0, 'Avg' => 5.2, 'Best' => 4.8, 'Wrst' => 6.1, 'StDev' => 0.3],
            ['count' => 3, 'host' => 'branch.corp.net (10.42.100.1)', 'Loss%' => 0.0, 'Snt' => 20, 'Last' => 12.1, 'Avg' => 12.3, 'Best' => 11.8, 'Wrst' => 13.0, 'StDev' => 0.4],
        ],
    ],
]);
$parsed = MtrRunner::parseMtrJson((string) $sampleJson);
$analyzed = MtrRunner::analyzeHops($parsed['hops']);
ok($analyzed['summary']['status'] === 'healthy', 'ignores benign intermediate ICMP rate-limiting when target has 0% loss');
ok($analyzed['hops'][1]['loss_classification'] === 'rate_limited', 'classifies hop 2 as rate_limited');
ok($analyzed['hops'][0]['ip'] === '10.10.0.1' && $analyzed['hops'][0]['host'] === 'gw.corp.net', 'splits host and IP from mtr -b format');

// 4. Propagating loss detection
$lossJson = json_encode([
    'report' => [
        'mtr' => ['src' => 'poller-01', 'dst' => '10.42.100.1'],
        'hubs' => [
            ['count' => 1, 'host' => '10.10.0.1', 'Loss%' => 0.0, 'Snt' => 20, 'Last' => 0.5, 'Avg' => 0.5, 'Best' => 0.3, 'Wrst' => 0.8, 'StDev' => 0.1],
            ['count' => 2, 'host' => '4.69.166.14', 'Loss%' => 15.0, 'Snt' => 20, 'Last' => 45.0, 'Avg' => 44.0, 'Best' => 16.0, 'Wrst' => 60.0, 'StDev' => 12.0],
            ['count' => 3, 'host' => '10.42.100.1', 'Loss%' => 15.0, 'Snt' => 20, 'Last' => 46.5, 'Avg' => 45.5, 'Best' => 17.5, 'Wrst' => 62.0, 'StDev' => 12.2],
        ],
    ],
]);
$lossAnalyzed = MtrRunner::analyzeHops(MtrRunner::parseMtrJson((string) $lossJson)['hops']);
ok($lossAnalyzed['summary']['status'] === 'degraded', 'marks propagating loss as degraded');
ok($lossAnalyzed['summary']['anomaly_hop'] === 2, 'identifies hop 2 as loss origin');
ok($lossAnalyzed['hops'][1]['loss_classification'] === 'loss_origin', 'tags hop 2 as loss_origin');
ok($lossAnalyzed['hops'][2]['loss_classification'] === 'loss_propagated', 'tags hop 3 as loss_propagated');

// 5. HopEnricher private vs public classification
ok(HopEnricher::isPrivateIp('10.10.0.1') === true, '10.10.0.1 is private');
ok(HopEnricher::isPrivateIp('100.64.1.1') === true, '100.64.1.1 (CGNAT) is private');
ok(HopEnricher::isPrivateIp('4.69.166.14') === false, '4.69.166.14 is public ISP');

$enricher = new HopEnricher();
$enriched = $enricher->enrich($lossAnalyzed['hops'], false, false);
ok($enriched['internal_count'] === 2 && $enriched['isp_count'] === 1, 'counts internal/private vs ISP hops accurately');

// 6. SnapshotStore SQLite CRUD, baseline pinning, and hop-by-hop diff
$store = new SnapshotStore(':memory:');
$traceA = [
    'target' => '10.42.100.1',
    'vantage_id' => 'local',
    'vantage_name' => 'Local Poller',
    'protocol' => 'icmp',
    'count' => 20,
    'hops' => $analyzed['hops'],
    'summary' => $analyzed['summary'],
    'internal_count' => 2,
    'isp_count' => 1,
    'captured_at' => '2026-12-07T09:10:00+00:00',
];
$traceB = [
    'target' => '10.42.100.1',
    'vantage_id' => 'local',
    'vantage_name' => 'Local Poller',
    'protocol' => 'icmp',
    'count' => 20,
    'hops' => $enriched['hops'],
    'summary' => $lossAnalyzed['summary'],
    'internal_count' => 2,
    'isp_count' => 1,
    'captured_at' => '2026-12-07T14:22:00+00:00',
];

$idA = $store->save(104, 'branch-lon-01', $traceA, 'baseline', 'admin');
$idB = $store->save(104, 'branch-lon-01', $traceB, 'alert', 'webhook', 'High Latency');
ok($idA > 0 && $idB > $idA, 'saves snapshots to SQLite');

$list = $store->listForDevice(104);
ok(count($list) === 2 && (int) $list[0]['id'] === $idB, 'lists snapshots newest first');

$snapA = $store->find($idA);
$snapB = $store->find($idB);
ok($snapA !== null && $snapB !== null, 'hydrates full snapshot payloads');

$diff = SnapshotStore::diff($snapA, $snapB);
ok($diff['path_changed'] === true, 'detects path change between snapshots');
ok($diff['end_to_end_loss_delta_pct'] === 15.0, 'computes end-to-end loss delta');
ok($diff['end_to_end_rtt_delta_ms'] > 30.0, 'computes end-to-end RTT delta');

$stats = $store->stats();
ok($stats['total'] === 2 && $stats['alert_captures'] === 1 && $stats['baselines'] === 1, 'computes fleet stats');

// 6b. SnapshotStore JSON fallback driver (for LibreNMS servers without pdo_sqlite)
$tmpJson = sys_get_temp_dir().'/librenms-mtr-unit-'.uniqid('', true).'.json';
$jsonStore = new SnapshotStore($tmpJson, 'json');
$jIdA = $jsonStore->save(104, 'branch-lon-01', $traceA, 'baseline', 'admin');
$jIdB = $jsonStore->save(104, 'branch-lon-01', $traceB, 'alert', 'webhook', 'High Latency');
ok($jIdA === 1 && $jIdB === 2, 'JSON fallback saves snapshots with auto-increment IDs');
$jList = $jsonStore->listForDevice(104);
ok(count($jList) === 2 && (int) $jList[0]['id'] === $jIdB, 'JSON fallback lists snapshots newest first');
$jStats = $jsonStore->stats();
ok($jStats['total'] === 2 && $jStats['alert_captures'] === 1 && $jStats['baselines'] === 1 && $jStats['degraded'] === 1, 'JSON fallback computes fleet stats');
ok($jsonStore->delete($jIdB, 104) === true && count($jsonStore->listForDevice(104)) === 1, 'JSON fallback deletes snapshots');
@unlink($tmpJson);

// 7. Work-note formatting & HMAC signing
$note = MtrRunner::formatWorkNote($traceB, 'High Latency');
ok(str_contains($note, 'High Latency') && str_contains($note, '15.0%'), 'formats ServiceNow work note summary');

$sig = MtrRunner::signPayload('{"target":"1.1.1.1"}', '1700000000', 'secret');
ok(strlen($sig) === 64 && ctype_xdigit($sig), 'produces SHA-256 hex HMAC signature');

// 8. SettingsStore sanitization
ok(SettingsStore::sanitizeBinary('/usr/bin/mtr') === '/usr/bin/mtr', 'accepts valid binary path');
ok(SettingsStore::sanitizeBinary('../bad/mtr') === '/usr/bin/mtr', 'rejects path traversal in binary path');
ok(SettingsStore::sanitizeDbPath('/opt/librenms/storage/app/mtr.sqlite') === '/opt/librenms/storage/app/mtr.sqlite', 'accepts valid sqlite db path');
ok(SettingsStore::sanitizeDbPath('../etc/passwd') === '', 'rejects path traversal in sqlite db path');
ok(SettingsStore::normalizeProtocol('TCP') === 'tcp', 'normalizes protocol');
ok(SettingsStore::normalizeProtocol('bogus') === 'icmp', 'falls back invalid protocol to icmp');

// 9. Remote vantage poller_group sanitization & auto-matching
$vantages = SettingsStore::sanitizeVantages([
    ['id' => 'lon-01', 'name' => 'London Poller', 'url' => 'http://10.42.0.5:8765', 'poller_group' => '2', 'enabled' => true],
    ['id' => 'fra-01', 'name' => 'Frankfurt Poller', 'url' => 'http://10.10.0.5:8765', 'poller_group' => '', 'enabled' => true],
    ['id' => 'off-01', 'name' => 'Disabled Poller', 'url' => 'http://10.99.0.5:8765', 'poller_group' => 3, 'enabled' => false],
]);
ok(count($vantages) === 3 && $vantages[0]['poller_group'] === 2 && $vantages[1]['poller_group'] === null, 'sanitizes vantage poller_group values');
ok(MtrDataService::matchVantageForPollerGroup(2, $vantages) === 'lon-01', 'auto-selects enabled vantage matching poller_group');
ok(MtrDataService::matchVantageForPollerGroup(3, $vantages) === 'local', 'ignores disabled vantage for poller_group');
ok(MtrDataService::matchVantageForPollerGroup(99, $vantages) === 'local', 'falls back to local when no poller_group matches');

// 10. Schedule settings sanitization
ok(SettingsStore::normalizeFrequency('EVERY_SIX_HOURS') === 'every_six_hours', 'normalizes schedule frequency');
ok(SettingsStore::normalizeFrequency('invalid') === 'daily', 'falls back invalid frequency to daily');
ok(SettingsStore::sanitizeTime('06:30') === '06:30', 'accepts valid HH:MM schedule time');
ok(SettingsStore::sanitizeTime('99:99') === '06:00', 'rejects invalid schedule time');

// 11. Fleet Overview sorting (worst_first vs best_first) & latest-per-device deduplication
$unsorted = [
    ['id' => 1, 'device_id' => 10, 'status' => 'healthy', 'end_to_end_loss' => 0.0, 'avg_rtt' => 5.0, 'jitter' => 0.5],
    ['id' => 2, 'device_id' => 11, 'status' => 'unreachable', 'end_to_end_loss' => 100.0, 'avg_rtt' => 0.0, 'jitter' => 0.0],
    ['id' => 3, 'device_id' => 12, 'status' => 'degraded', 'end_to_end_loss' => 15.0, 'avg_rtt' => 45.0, 'jitter' => 10.0],
    ['id' => 4, 'device_id' => 13, 'status' => 'healthy', 'end_to_end_loss' => 0.0, 'avg_rtt' => 28.0, 'jitter' => 2.0],
];
$worst = SnapshotStore::sortRows($unsorted, 'worst_first');
ok([$worst[0]['id'], $worst[1]['id'], $worst[2]['id'], $worst[3]['id']] === [2, 3, 4, 1], 'sorts worst_first accurately');
$best = SnapshotStore::sortRows($unsorted, 'best_first');
ok([$best[0]['id'], $best[1]['id'], $best[2]['id'], $best[3]['id']] === [1, 4, 3, 2], 'sorts best_first accurately');

$latestOnly = $store->listLatestPerDevice();
ok(count($latestOnly) === 1 && (int) $latestOnly[0]['id'] === $idB, 'deduplicates to latest snapshot per device');

// 12. Self-contained offline probe install script
$script = SettingsStore::probeInstallScript();
ok(str_contains($script, 'MTR_PROBE_EOF') && str_contains($script, 'verify_signature') && str_contains($script, 'CAP_NET_RAW') && ! str_contains($script, 'raw.githubusercontent.com'), 'builds self-contained offline probe install script without GitHub curl');

// 13. Multi-vantage deduplication (device x vantage) & schedule vantage mode
$traceHkg = $traceB;
$traceHkg['vantage_id'] = 'hkg-01';
$traceHkg['vantage_name'] = 'Hong Kong';
$store->save(104, 'branch-lon-01', $traceHkg, 'manual', 'admin');
$perDevVantage = $store->listLatestPerDevice();
ok(count($perDevVantage) === 2, 'keeps distinct latest row per (device, vantage) pair');
$onlyHkg = $store->listLatestPerDevice(50, null, 'hkg-01');
ok(count($onlyHkg) === 1 && $onlyHkg[0]['vantage_id'] === 'hkg-01', 'filters fleet leaderboard by vantage');
$devStrip = $store->listLatestByVantageForDevice(104);
ok(count($devStrip) === 2, 'returns latest summary per vantage for device strip');
ok(SettingsStore::normalizeScheduleVantageMode('ALL') === 'all', 'normalizes schedule_vantage_mode');
ok(SettingsStore::normalizeScheduleVantageMode('bogus') === 'auto', 'falls back invalid schedule_vantage_mode to auto');

// 14. RemoteProbeInstaller validation & script builder
ok(RemoteProbeInstaller::validateUsername('librenms') === 'librenms', 'accepts valid SSH username');
$badUserThrew = false;
try {
    RemoteProbeInstaller::validateUsername('root; id');
} catch (RuntimeException) {
    $badUserThrew = true;
}
ok($badUserThrew, 'rejects unsafe SSH username');
$remScript = RemoteProbeInstaller::buildRemoteScript('#!/usr/bin/env python3', '[Unit]', 'testsecret123', 8765, true, 'pw');
ok(str_contains($remScript, 'MTR_PROBE_INSTALL_OK') && str_contains($remScript, 'sudo -S') && str_contains($remScript, 'testsecret123'), 'builds remote SSH install script with base64 payloads and sudo');

// 15. Device Matrix pivot (single line per device, one column per poller)
$matrix = SnapshotStore::buildDeviceMatrix($perDevVantage);
ok(count($matrix) === 1 && count($matrix[0]['cells']) === 2 && isset($matrix[0]['cells']['local'], $matrix[0]['cells']['hkg-01']), 'pivots multi-vantage rows into single-line device matrix');
ok($matrix[0]['status'] === 'degraded', 'matrix row inherits worst status across pollers');

// 16. Packet size (-s), IPv4/IPv6 (-4/-6), Path Hash, SLA Report & Device Analytics
$mtuArgv = MtrRunner::buildArgv('/usr/bin/mtr', '10.0.0.1', 'icmp', 10, 30, 443, false, 1472, '4');
ok(in_array('-4', $mtuArgv, true) && in_array('-s', $mtuArgv, true) && in_array('1472', $mtuArgv, true), 'builds argv with -4 and -s 1472 packet size');

$h1 = MtrRunner::computePathHash($analyzed['hops']);
$h2 = MtrRunner::computePathHash($enriched['hops']);
ok(strlen($h1) === 12 && $h1 !== $h2, 'computes distinct 12-char path hashes when hop IPs change');

$sla = $store->buildSlaReport(30);
ok(count($sla) === 2, 'builds SLA report rows per (device, vantage)');
$localSla = array_values(array_filter($sla, static fn (array $r): bool => $r['vantage_id'] === 'local'))[0];
ok($localSla['samples'] === 2 && $localSla['healthy_pct'] === 50.0 && $localSla['path_changes'] === 1 && $localSla['p95_rtt'] >= $localSla['avg_rtt'], 'computes SLA healthy%, P95/P99 RTT, and path change count');

$analytics = $store->deviceAnalytics(104, 'local', 20);
ok(count($analytics['vantage_traces']) === 2 && count($analytics['heatmap_runs']) === 2 && $analytics['path_changes'] === 1, 'builds device analytics for topology graph and hop heatmap');

// 17. Poller Mesh node extraction & N x N matrix mapping
$svc = new MtrDataService(new MtrRunner(), new HopEnricher(), $store);
$meshNodes = $svc->meshNodes(['vantages' => [
    ['id' => 'poller2', 'name' => 'Poller2', 'url' => 'http://192.168.195.183:8765', 'enabled' => true],
]]);
ok(count($meshNodes) === 2 && $meshNodes[1]['host'] === '192.168.195.183', 'extracts remote poller host for mesh matrix');
$store->save(null, 'Mesh: Local -> Poller2', $traceA, 'manual', 'admin', null, 'mesh:local->poller2');
$meshMat = $svc->buildMeshMatrix($meshNodes);
ok(isset($meshMat['local']['poller2']), 'maps mesh:<src>-><dst> snapshots into N x N poller mesh matrix');

// 18. External / SaaS Synthetic Targets sanitization
$exts = SettingsStore::sanitizeExternalTargets([
    ['name' => 'Microsoft 365', 'target' => 'outlook.office365.com', 'protocol' => 'tcp', 'port' => 443, 'enabled' => true],
    ['name' => 'Bad Injection', 'target' => '1.1.1.1; rm -rf /', 'protocol' => 'icmp'],
    ['name' => '', 'target' => '1.1.1.1', 'protocol' => 'icmp', 'enabled' => true],
]);
ok(count($exts) === 2 && $exts[0]['name'] === 'Microsoft 365' && $exts[0]['protocol'] === 'tcp' && $exts[1]['name'] === '1.1.1.1', 'sanitizes external targets and rejects unsafe targets');

// 19. SLA Purge (prune unhealthy only vs full reset)
$pruned = $store->purgeForScope(104, '10.42.100.1', 'local', true);
ok($pruned === 1 && count($store->listForDevice(104)) === 2, 'prunes only unhealthy samples for (device, vantage)');
$reset = $store->purgeForScope(104, '10.42.100.1', 'hkg-01', false);
ok($reset === 1 && count($store->listForDevice(104)) === 1, 'resets all samples for a specific (device, vantage)');

// 20. External Target Detail queries (listForTarget, listLatestByVantageForTarget, targetAnalytics)
$extTrace1 = $traceA;
$extTrace1['target'] = '1.1.1.1';
$extTrace1['vantage_id'] = 'local';
$extTrace1['vantage_name'] = 'Local Poller';
$extTrace2 = $traceB;
$extTrace2['target'] = '1.1.1.1';
$extTrace2['vantage_id'] = 'fra-01';
$extTrace2['vantage_name'] = 'Frankfurt';
$extTrace3 = $traceB;
$extTrace3['target'] = '1.1.1.1';
$extTrace3['vantage_id'] = 'local';
$extTrace3['vantage_name'] = 'Local Poller';
$store->save(null, 'Cloudflare DNS', $extTrace1, 'manual', 'admin');
$store->save(null, 'Cloudflare DNS', $extTrace2, 'manual', 'admin');
$store->save(null, 'Cloudflare DNS', $extTrace3, 'scheduled', 'scheduler');

$extList = $store->listForTarget('1.1.1.1', 20);
ok(count($extList) === 3, 'lists all snapshots for an external target');
$extVantages = $store->listLatestByVantageForTarget('1.1.1.1');
ok(count($extVantages) === 2, 'lists latest snapshot per vantage for an external target');
$extAnalytics = $store->targetAnalytics('1.1.1.1', 'local', 20);
ok(count($extAnalytics['vantage_traces']) === 2 && count($extAnalytics['heatmap_runs']) === 2 && $extAnalytics['path_changes'] === 1, 'builds external target analytics for topology graph and hop heatmap');

// 21. SLA Report filtering by Device Group (device IDs), Device/Target search, and External-only
$slaExtOnly = $store->buildSlaReport(30, null, null, null, true);
ok(count($slaExtOnly) >= 2 && empty($slaExtOnly[0]['device_id']), 'filters SLA report to external targets only');
$slaSearch = $store->buildSlaReport(30, null, null, 'cloudflare', false);
ok(count($slaSearch) === 2 && $slaSearch[0]['target'] === '1.1.1.1', 'filters SLA report by device/target search string');
$slaGroup = $store->buildSlaReport(30, null, [104], null, false);
ok(count($slaGroup) === 1 && (int) $slaGroup[0]['device_id'] === 104, 'filters SLA report by device group IDs');

// 22. Single-packet live stream tick argv support
$liveArgv = MtrRunner::buildArgv('/usr/bin/mtr', '8.8.8.8', 'icmp', 1, 30, 443, true);
ok(in_array('-c', $liveArgv, true) && in_array('1', $liveArgv, true), 'allows 1-packet cycle for CLI-style Live Stream ticks');

// 23. DSCP / QoS Class (-Q) argv & labels
$qosArgv = MtrRunner::buildArgv('/usr/bin/mtr', '10.0.0.1', 'icmp', 10, 30, 443, true, null, 'auto', 184);
ok(in_array('-Q', $qosArgv, true) && in_array('184', $qosArgv, true), 'builds argv with -Q 184 (DSCP EF Voice)');
ok(str_contains(MtrRunner::dscpLabel(184), 'EF') && str_contains(MtrRunner::dscpLabel(136), 'AF41'), 'formats human-readable DSCP QoS labels');

// 24. Path Change History (Route-Flip Timeline), Maintenance Window SLA Exclusion, and Storage Info
$extAnalytics2 = $store->targetAnalytics('1.1.1.1', 'local', 20);
ok(count($extAnalytics2['path_change_events']) === 1 && ! empty($extAnalytics2['path_change_events'][0]['changed_hops']), 'extracts detailed path_change_events with changed hops and RTT delta');

$maintTrace = $traceB; // degraded trace captured during maintenance
$store->save(104, 'edge-lon-01.corp.net', $maintTrace, 'maintenance', 'scheduler');
$slaAfterMaint = $store->buildSlaReport(30, 'local', [104], null, false);
ok(count($slaAfterMaint) === 1 && $slaAfterMaint[0]['healthy_pct'] === 100.0 && $slaAfterMaint[0]['maintenance_skipped'] === 1, 'excludes maintenance-window snapshots from SLA Healthy % penalties');

$sInfo = $store->storageInfo();
$tmpInfoPath = sys_get_temp_dir().'/librenms-mtr-sinfo-'.getmypid().'.json';
$infoStore = new SnapshotStore($tmpInfoPath, 'json');
$infoStore->save(104, 'edge-lon-01.corp.net', $traceA, 'manual', 'admin');
$jInfo = $infoStore->storageInfo();
@unlink($tmpInfoPath);
ok(in_array($sInfo['driver'], ['sqlite', 'json'], true) && $sInfo['count'] > 0 && $jInfo['driver'] === 'json' && $jInfo['size_bytes'] > 0 && $jInfo['count'] === 1, 'reports active storage driver, file size, and snapshot count');

// 25. Custom Alert Thresholds (per External Target & Device Group) + ECMP Multi-Path Detection
$gtSan = SettingsStore::sanitizeGroupThresholds([
    ['group' => 'LAN', 'warn_rtt_ms' => 15, 'degraded_loss_pct' => 1],
    ['group' => 'LAN', 'warn_rtt_ms' => 99, 'degraded_loss_pct' => 5], // duplicate ignored
    ['group' => 'Empty', 'warn_rtt_ms' => null, 'degraded_loss_pct' => null], // ignored
]);
ok(count($gtSan) === 1 && $gtSan[0]['group'] === 'LAN' && $gtSan[0]['warn_rtt_ms'] === 15.0, 'sanitizes and deduplicates per-group alert thresholds');

$resolvedExt = SettingsStore::resolveThresholds(null, '1.1.1.1', [
    'external_targets' => [['target' => '1.1.1.1', 'warn_rtt_ms' => 25.0, 'degraded_loss_pct' => 2.0]],
    'group_thresholds' => [],
]);
ok($resolvedExt['warn_rtt_ms'] === 25.0 && $resolvedExt['degraded_loss_pct'] === 2.0, 'resolves custom thresholds for matching external target');

$customRttCheck = MtrRunner::analyzeHops([
    ['hop' => 1, 'host' => 'gw', 'ip' => '10.0.0.1', 'loss' => 0.0, 'snt' => 10, 'last' => 10.0, 'avg' => 10.0, 'best' => 9.0, 'wrst' => 11.0, 'stdev' => 0.4, 'is_timeout' => false],
    ['hop' => 2, 'host' => 'dst', 'ip' => '10.0.0.2', 'loss' => 0.0, 'snt' => 10, 'last' => 22.0, 'avg' => 22.0, 'best' => 20.0, 'wrst' => 24.0, 'stdev' => 0.5, 'is_timeout' => false],
], 20.0, 5.0);
ok($customRttCheck['summary']['status'] === 'warning', 'flags warning when target RTT exceeds custom threshold');

ok(! empty($extAnalytics2['ecmp_hops']) && (int) $extAnalytics2['ecmp_hops'][0]['path_count'] >= 2, 'detects ECMP multi-path hops across consecutive traces');

// 26. Zero-loss WAN latency jump stays HEALTHY; >0% loss (<5%) is WARNING
$wanHealthy = MtrRunner::analyzeHops([
    ['hop' => 1, 'host' => 'core-zt', 'ip' => '192.168.195.197', 'loss' => 0.0, 'snt' => 10, 'last' => 33.7, 'avg' => 33.7, 'best' => 32.0, 'wrst' => 35.0, 'stdev' => 0.7, 'is_timeout' => false],
    ['hop' => 2, 'host' => 'sw', 'ip' => '192.168.4.12', 'loss' => 0.0, 'snt' => 10, 'last' => 34.1, 'avg' => 34.1, 'best' => 33.0, 'wrst' => 36.0, 'stdev' => 0.8, 'is_timeout' => false],
]);
ok($wanHealthy['summary']['status'] === 'healthy', 'keeps 0% loss path healthy even with +33ms Hop #1 WAN RTT');

$minorLoss = MtrRunner::analyzeHops([
    ['hop' => 1, 'host' => 'core-zt', 'ip' => '192.168.195.197', 'loss' => 0.0, 'snt' => 50, 'last' => 25.0, 'avg' => 25.0, 'best' => 24.0, 'wrst' => 26.0, 'stdev' => 0.5, 'is_timeout' => false],
    ['hop' => 2, 'host' => 'sw', 'ip' => '192.168.4.12', 'loss' => 2.0, 'snt' => 50, 'last' => 26.0, 'avg' => 26.0, 'best' => 25.0, 'wrst' => 27.0, 'stdev' => 0.5, 'is_timeout' => false],
]);
ok($minorLoss['summary']['status'] === 'warning', 'marks >0% and <5% end-to-end loss as warning');

// 27. Enterprise Storage: test_profile, Hourly/Daily Rollups, Obsolete Baseline Cleanup & Migration
ok(SnapshotStore::computeTestProfile(['protocol' => 'tcp', 'port' => 443, 'packet_size' => 1472, 'tos' => 184]) === 'tcp443:1472B:tos184', 'builds indexed test_profile string');
ok(SettingsStore::normalizeStorageDriver('mysql') === 'mysql' && SettingsStore::normalizeStorageDriver('invalid') === 'auto', 'normalizes storage_driver setting');

$hourlyRollups = $store->listRollups('hourly', 30, 104);
$dailyRollups = $store->listRollups('daily', 30, 104);
ok(count($hourlyRollups) >= 1 && count($dailyRollups) >= 1, 'records hourly and daily aggregated rollups on save');

// Rebuild rollups & export/import migration round-trip (SQLite -> SQLite / JSON)
$rebuilt = $store->rebuildRollups();
ok($rebuilt > 0, 'rebuilds hourly and daily rollups from raw snapshots');

$exported = $store->exportAllSnapshots();
$migDest = new SnapshotStore(':memory:', 'sqlite');
foreach ($exported as $row) {
    $migDest->importSnapshot($row);
}
ok(count($migDest->exportAllSnapshots()) === count($exported), 'migrates all snapshots cleanly via export/import');

// Obsolete baseline cleanup keeps newest baseline per (scope, vantage) and removes older expired baselines
$oldBase = $traceA;
$oldBase['captured_at'] = gmdate('c', time() - (120 * 86400));
$newBase = $traceA;
$newBase['captured_at'] = gmdate('c');
$migDest->save(999, 'base-test', $oldBase, 'baseline', 'admin');
$migDest->save(999, 'base-test', $newBase, 'baseline', 'admin');
$removedBases = $migDest->pruneObsoleteBaselines(null, 60);
ok($removedBases === 1 && count($migDest->listForDevice(999)) === 1, 'cleans up obsolete baselines while preserving newest baseline per scope+vantage');

// 28. Async Job Queue: Priority, Deduplication, Per-Probe Concurrency, Outage Storm Backpressure, Retries & Cancellation
$jq = new MtrJobQueue(':memory:', 'sqlite');
$jLow = $jq->enqueue(10, 'sw-low', '10.0.0.10', 'local', ['protocol' => 'icmp'], 'scheduled', 'scheduler', null, 'low');
$jCrit = $jq->enqueue(11, 'rtr-crit', '10.0.0.11', 'local', ['protocol' => 'icmp'], 'alert', 'webhook', 'WAN Down', 'critical', 'parent:1');
ok($jLow['ok'] && $jCrit['ok'], 'enqueues jobs with priority levels');

// Deduplication of identical queued job
$jDup = $jq->enqueue(11, 'rtr-crit', '10.0.0.11', 'local', ['protocol' => 'icmp'], 'alert', 'webhook', 'WAN Down', 'critical', 'parent:1');
ok($jDup['deduplicated'] === true && (int) $jDup['job']['id'] === (int) $jCrit['job']['id'], 'deduplicates identical queued MTR requests');

// Priority claiming: critical job must be claimed before low priority
$claimed1 = $jq->claimNext(1);
ok($claimed1 !== null && (int) $claimed1['id'] === (int) $jCrit['job']['id'] && $claimed1['status'] === 'running', 'claims highest-priority (critical) job first');

// Per-probe concurrency limit (limit=1): local is busy, so poller2 job is claimed instead of waiting local job
$jPoller2 = $jq->enqueue(12, 'sw-p2', '10.0.0.12', 'poller2', ['protocol' => 'icmp'], 'manual', 'admin', null, 'high');
$claimed2 = $jq->claimNext(1);
ok($claimed2 !== null && $claimed2['vantage_id'] === 'poller2', 'enforces max concurrent jobs per probe and schedules idle probe');

// Outage storm backpressure (default storm limit = 3): 4th alert in same storm_group is suppressed
$jq->enqueue(21, 'sw-21', '10.0.1.21', 'local', [], 'alert', 'webhook', 'Down', 'critical', 'loc:55');
$jq->enqueue(22, 'sw-22', '10.0.1.22', 'local', [], 'alert', 'webhook', 'Down', 'critical', 'loc:55');
$jq->enqueue(23, 'sw-23', '10.0.1.23', 'local', [], 'alert', 'webhook', 'Down', 'critical', 'loc:55');
$jStorm4 = $jq->enqueue(24, 'sw-24', '10.0.1.24', 'local', [], 'alert', 'webhook', 'Down', 'critical', 'loc:55');
ok($jStorm4['suppressed'] === true && $jStorm4['job']['status'] === 'suppressed', 'suppresses excess alert probes in shared location/upstream outage storm');

// Automatic retry on transient failure & job cancellation
$willRetry = $jq->failOrRetry((int) $claimed2['id'], 'transient timeout');
$afterRetry = $jq->find((int) $claimed2['id']);
ok($willRetry === true && $afterRetry['status'] === 'queued', 're-queues failed job with backoff up to max_retries');

$cancelled = $jq->cancel((int) $jLow['job']['id']);
ok($cancelled === true && $jq->find((int) $jLow['job']['id'])['status'] === 'cancelled', 'cancels queued/running jobs cleanly');

// 29. Packet-Loss Analysis Accuracy: Mixed Fwd+ICMP, Confidence Scores, Min Packets, Dest Filtering, Incomplete Path & Multi-Probe Correlation
$mixedScenario = MtrRunner::analyzeHops([
    ['hop' => 1, 'host' => 'lan-gw', 'ip' => '10.0.0.1', 'loss' => 0.0, 'snt' => 20, 'last' => 0.5, 'avg' => 0.5, 'best' => 0.4, 'wrst' => 0.8, 'stdev' => 0.1, 'is_timeout' => false],
    ['hop' => 2, 'host' => 'wan-fw', 'ip' => '10.0.0.2', 'loss' => 10.0, 'snt' => 20, 'last' => 2.0, 'avg' => 2.0, 'best' => 1.8, 'wrst' => 2.5, 'stdev' => 0.2, 'is_timeout' => false],
    ['hop' => 3, 'host' => 'isp-a', 'ip' => '4.69.1.1', 'loss' => 60.0, 'snt' => 20, 'last' => 12.0, 'avg' => 12.0, 'best' => 11.0, 'wrst' => 14.0, 'stdev' => 0.8, 'is_timeout' => false],
    ['hop' => 4, 'host' => 'isp-b', 'ip' => '4.69.1.2', 'loss' => 10.0, 'snt' => 20, 'last' => 18.0, 'avg' => 18.0, 'best' => 17.0, 'wrst' => 19.0, 'stdev' => 0.5, 'is_timeout' => false],
    ['hop' => 5, 'host' => 'dest', 'ip' => '8.8.8.8', 'loss' => 10.0, 'snt' => 20, 'last' => 20.0, 'avg' => 20.0, 'best' => 19.0, 'wrst' => 21.0, 'stdev' => 0.4, 'is_timeout' => false],
], null, null, '8.8.8.8', 30);
ok($mixedScenario['hops'][1]['loss_type'] === 'suspected_forwarding_loss_origin', 'identifies Hop 2 as suspected forwarding-loss origin');
ok($mixedScenario['hops'][2]['loss_type'] === 'mixed_forwarding_and_icmp_loss' && $mixedScenario['hops'][2]['forwarding_loss_pct'] === 10.0 && $mixedScenario['hops'][2]['icmp_excess_loss_pct'] === 50.0, 'separates 10% forwarding loss from 50% ICMP control-plane loss on Hop 3');
ok($mixedScenario['summary']['destination_reached'] === true && $mixedScenario['summary']['confidence_score'] >= 70 && str_contains(strtolower($mixedScenario['summary']['anomaly_reason']), 'suspected'), 'provides calibrated confidence score and suspected-origin wording');

// Low sample (<10 packets) caps confidence
$lowSample = MtrRunner::analyzeHops([
    ['hop' => 1, 'host' => 'gw', 'ip' => '10.0.0.1', 'loss' => 20.0, 'snt' => 5, 'last' => 5.0, 'avg' => 5.0, 'best' => 4.0, 'wrst' => 6.0, 'stdev' => 0.5, 'is_timeout' => false],
], null, null, '10.0.0.1', 30);
ok($lowSample['summary']['low_sample_warning'] === true && $lowSample['summary']['confidence_level'] === 'low', 'flags low sample warning and caps confidence when packets < 10');

// Destination filtering vs actual unreachability
$destFiltered = MtrRunner::analyzeHops([
    ['hop' => 1, 'host' => 'gw', 'ip' => '10.0.0.1', 'loss' => 0.0, 'snt' => 20, 'last' => 1.0, 'avg' => 1.0, 'best' => 0.9, 'wrst' => 1.2, 'stdev' => 0.1, 'is_timeout' => false],
    ['hop' => 2, 'host' => '???', 'ip' => '', 'loss' => 100.0, 'snt' => 20, 'last' => 0.0, 'avg' => 0.0, 'best' => 0.0, 'wrst' => 0.0, 'stdev' => 0.0, 'is_timeout' => true],
], null, null, '10.0.0.99', 30);
ok($destFiltered['summary']['path_completion'] === 'destination_filtered' && $destFiltered['summary']['status'] === 'warning', 'classifies single trailing timeout after healthy penultimate hop as destination_filtered');

// Incomplete path (max TTL reached without reaching target)
$maxTtlHops = [];
for ($i = 1; $i <= 5; $i++) {
    $maxTtlHops[] = ['hop' => $i, 'host' => "r{$i}", 'ip' => "10.0.0.{$i}", 'loss' => 0.0, 'snt' => 20, 'last' => (float) $i, 'avg' => (float) $i, 'best' => (float) $i, 'wrst' => (float) $i, 'stdev' => 0.1, 'is_timeout' => false];
}
$incomplete = MtrRunner::analyzeHops($maxTtlHops, null, null, '8.8.8.8', 5);
ok($incomplete['summary']['path_completion'] === 'incomplete_max_ttl' && $incomplete['summary']['destination_reached'] === false, 'detects incomplete path when max TTL is reached without reaching target');

// Multi-probe correlation
$corrShared = MtrRunner::correlateMultiVantage([
    ['vantage_id' => 'local', 'vantage_name' => 'Local', 'status' => 'degraded', 'end_to_end_loss' => 10.0, 'hops' => [['ip' => '4.69.1.1', 'loss_classification' => 'loss_origin']]],
    ['vantage_id' => 'poller2', 'vantage_name' => 'Poller2', 'status' => 'degraded', 'end_to_end_loss' => 12.0, 'hops' => [['ip' => '4.69.1.1', 'loss_classification' => 'loss_origin']]],
]);
ok($corrShared['classification'] === 'corroborated_shared_fault' && $corrShared['shared_fault_ip'] === '4.69.1.1', 'corroborates shared fault hop across multiple probes');

$corrLocal = MtrRunner::correlateMultiVantage([
    ['vantage_id' => 'local', 'vantage_name' => 'Local', 'status' => 'degraded', 'end_to_end_loss' => 10.0, 'hops' => []],
    ['vantage_id' => 'poller2', 'vantage_name' => 'Poller2', 'status' => 'healthy', 'end_to_end_loss' => 0.0, 'hops' => []],
]);
ok($corrLocal['classification'] === 'localized_probe_issue', 'identifies localized single-probe fault when other probes are healthy');

// 30. Dynamic Historical RTT Baseline Thresholds & RTT StDev Labeling
$dynStore = new SnapshotStore(':memory:', 'sqlite');
for ($i = 0; $i < 6; $i++) {
    $lanTrace = $traceA;
    $lanTrace['target'] = '10.0.0.1';
    $lanTrace['summary']['avg_rtt'] = 1.5 + ($i * 0.1);
    $lanTrace['summary']['end_to_end_loss'] = 0.0;
    $lanTrace['hops'] = [['hop' => 1, 'host' => 'fw', 'ip' => '10.0.0.1', 'loss' => 0.0, 'snt' => 20, 'last' => 1.5, 'avg' => 1.5, 'best' => 1.2, 'wrst' => 2.0, 'stdev' => 0.2, 'delta_ms' => 1.5, 'is_timeout' => false]];
    $dynStore->save(501, 'local-fw', $lanTrace, 'scheduled', 'scheduler');
}
$lanBase = $dynStore->historicalBaselineStats(501, '10.0.0.1', 'local');
ok($lanBase['samples'] === 6 && $lanBase['dynamic_warn_rtt_ms'] !== null && $lanBase['dynamic_warn_rtt_ms'] < 25.0, 'computes tight dynamic historical RTT threshold for low-latency local firewall');

// 50ms to local firewall (normally 1.5ms) -> WARNING; 170ms FRA->SIN (normally 168ms) -> HEALTHY
$lanSpike = MtrRunner::analyzeHops([
    ['hop' => 1, 'host' => 'fw', 'ip' => '10.0.0.1', 'loss' => 0.0, 'snt' => 20, 'last' => 50.0, 'avg' => 50.0, 'best' => 45.0, 'wrst' => 55.0, 'stdev' => 2.0, 'is_timeout' => false],
], null, null, '10.0.0.1', 30, $lanBase);
ok($lanSpike['summary']['status'] === 'warning' && $lanSpike['summary']['rtt_stdev'] === 2.0, 'flags abnormal 50ms local firewall RTT against 1.5ms historical baseline and exposes rtt_stdev');

$sinNormal = MtrRunner::analyzeHops([
    ['hop' => 1, 'host' => 'sin-gw', 'ip' => '203.0.113.1', 'loss' => 0.0, 'snt' => 20, 'last' => 170.0, 'avg' => 170.0, 'best' => 168.0, 'wrst' => 172.0, 'stdev' => 1.1, 'is_timeout' => false],
], null, null, '203.0.113.1', 30, ['samples' => 10, 'baseline_rtt_ms' => 168.0, 'baseline_rtt_stdev' => 1.5, 'dynamic_warn_rtt_ms' => 226.8, 'hop_deltas' => [1 => 168.0]]);
ok($sinNormal['summary']['status'] === 'healthy' && empty($sinNormal['hops'][0]['latency_spike']), 'keeps 170ms FRA->SIN link healthy against its 168ms historical baseline');

// 31. Remote Probe Security Hardening (CIDR allow/deny, RBAC, duplicate secrets, expiry, multi-tier rate limits, nonce signing, audit log, installer hardening)
ok(SettingsStore::get('allow_custom_targets') === false, 'allow_custom_targets defaults to false (secure default for enterprise/OT)');

ok(ProbeSecurityPolicy::ipMatchesCidr('10.50.1.20', '10.50.0.0/16'), 'IPv4 CIDR match succeeds');
ok(! ProbeSecurityPolicy::ipMatchesCidr('10.51.1.20', '10.50.0.0/16'), 'IPv4 CIDR mismatch rejected');
ok(ProbeSecurityPolicy::ipMatchesCidr('2001:db8:abcd::5', '2001:db8:abcd::/48'), 'IPv6 CIDR match succeeds');

$otProbe = ['id' => 'ot-01', 'name' => 'Internal OT', 'segment' => 'internal_ot', 'allow_cidrs' => '10.50.0.0/16', 'deny_cidrs' => '10.50.99.0/24', 'allowed_roles' => 'ot-engineers,alice'];
ProbeSecurityPolicy::assertTargetAllowed('10.50.1.5', $otProbe, ['target_allow_cidrs' => '', 'target_deny_cidrs' => '127.0.0.0/8']);
ok(true, 'permits target inside OT probe CIDR allowlist');

$cidrBlocked = false;
try {
    ProbeSecurityPolicy::assertTargetAllowed('10.50.99.5', $otProbe, ['target_allow_cidrs' => '', 'target_deny_cidrs' => '']);
} catch (RuntimeException) {
    $cidrBlocked = true;
}
ok($cidrBlocked, 'blocks target inside probe CIDR denylist');

$outsideBlocked = false;
try {
    ProbeSecurityPolicy::assertTargetAllowed('8.8.8.8', $otProbe, ['target_allow_cidrs' => '', 'target_deny_cidrs' => '']);
} catch (RuntimeException) {
    $outsideBlocked = true;
}
ok($outsideBlocked, 'blocks target outside probe CIDR allowlist');

// RBAC per probe
$otUser = new class {
    public string $username = 'bob';
    public function hasRole(string $r): bool { return $r === 'ot-engineers'; }
};
$itUser = new class {
    public string $username = 'charlie';
    public function hasRole(string $r): bool { return $r === 'it-ops'; }
};
ok(ProbeSecurityPolicy::canUserAccessVantage($otUser, $otProbe), 'authorizes user with matching OT role');
ok(! ProbeSecurityPolicy::canUserAccessVantage($itUser, $otProbe), 'denies user without matching OT role');

// Duplicate secrets & expiry
$dups = ProbeSecurityPolicy::findDuplicateSecrets([
    ['id' => 'p1', 'secret' => 'shared-secret-12345678'],
    ['id' => 'p2', 'secret' => 'shared-secret-12345678'],
    ['id' => 'p3', 'secret' => 'unique-secret-87654321'],
]);
ok(in_array('p1', $dups, true) && in_array('p2', $dups, true) && ! in_array('p3', $dups, true), 'detects duplicate HMAC secrets across remote probes');
ok(ProbeSecurityPolicy::isSecretExpired('2020-01-01', 1700000000), 'detects expired probe secret');
ok(! ProbeSecurityPolicy::isSecretExpired('2099-01-01', 1700000000), 'accepts non-expired probe secret');

// V2 nonce HMAC signature differs from legacy and matches expected digest
$sigV2 = MtrRunner::signPayload('{"target":"1.1.1.1"}', '1700000000', 'my-secret', 'nonce1234567890ab');
$expectedV2 = hash_hmac('sha256', '1700000000.nonce1234567890ab.{"target":"1.1.1.1"}', 'my-secret');
ok($sigV2 === $expectedV2, 'signPayload computes V2 nonce-bound HMAC-SHA256');

// Remote vantage policy enforcement (HTTPS & expiry)
$httpsRejected = false;
try {
    MtrRunner::validateRemoteVantagePolicy(
        ['id' => 'p1', 'name' => 'P1', 'url' => 'http://10.0.0.5:8765', 'secret' => 'abc12345678901234'],
        ['require_https_probes' => true, 'require_probe_secret' => true, 'enforce_secret_expiry' => true]
    );
} catch (RuntimeException) {
    $httpsRejected = true;
}
ok($httpsRejected, 'rejects plaintext http:// probe when require_https_probes is enabled');

// Multi-dimensional rate limit check (per-target limit = 2)
$rlCounters = [];
$rlFn = static function (string $k) use (&$rlCounters): int {
    $rlCounters[$k] = ($rlCounters[$k] ?? 0) + 1;
    return $rlCounters[$k];
};
$rlCfg = ['rate_limit_per_minute' => 10, 'rate_limit_per_probe' => 10, 'rate_limit_per_target' => 2, 'rate_limit_global' => 10];
ProbeSecurityPolicy::assertRateLimits('u1', 'p1', '10.0.0.1', false, $rlCfg, $rlFn);
ProbeSecurityPolicy::assertRateLimits('u2', 'p2', '10.0.0.1', false, $rlCfg, $rlFn);
$targetRlHit = false;
try {
    ProbeSecurityPolicy::assertRateLimits('u3', 'p3', '10.0.0.1', false, $rlCfg, $rlFn);
} catch (RuntimeException) {
    $targetRlHit = true;
}
ok($targetRlHit, 'enforces per-target rate limit across distinct users and probes');

// Structured audit trail
$tmpAudit = sys_get_temp_dir().'/librenms-mtr-audit-test-'.getmypid().'.log';
@unlink($tmpAudit);
ProbeSecurityPolicy::recordAudit(['user' => 'alice', 'target' => '10.50.1.5', 'vantage_id' => 'ot-01', 'outcome' => 'ok'], $tmpAudit);
$auditContent = is_file($tmpAudit) ? (string) file_get_contents($tmpAudit) : '';
@unlink($tmpAudit);
ok(str_contains($auditContent, '"user":"alice"') && str_contains($auditContent, '"vantage_id":"ot-01"'), 'writes structured JSONL audit log entry');

// Hardened RemoteProbeInstaller script checks (dedicated user + SHA256 verification)
$hardenedScript = RemoteProbeInstaller::buildRemoteScript("# probe\n", "[Unit]\n", 'secret1234567890', 8765, true);
ok(str_contains($hardenedScript, 'librenms-mtr-probe') && str_contains($hardenedScript, 'sha256sum -c -') && str_contains($hardenedScript, 'MTR_PROBE_REQUIRE_NONCE=1'), 'remote installer script uses dedicated service account, SHA-256 verification, and nonce replay protection');

// 32. Automatic Multi-Device Root Cause Analysis (FleetIncidentCorrelator)
$makeRcaSnap = static function (int $id, int $devId, string $host, string $target, string $vid, string $vname, string $status, float $loss, float $rtt, array $hops): array {
    return [
        'id' => $id,
        'device_id' => $devId,
        'device_hostname' => $host,
        'target' => $target,
        'vantage_id' => $vid,
        'vantage_name' => $vname,
        'status' => $status,
        'end_to_end_loss' => $loss,
        'avg_rtt' => $rtt,
        'created_at' => gmdate('c'),
        'payload' => ['hops' => $hops, 'summary' => ['status' => $status, 'end_to_end_loss' => $loss, 'avg_rtt' => $rtt]],
    ];
};

$sharedIspHop = ['hop' => 3, 'host' => 'fra-b3-link.arelion.net', 'ip' => '198.51.100.1', 'kind' => 'isp', 'asn' => 'AS1299', 'owner_label' => 'ISP: AS1299 — Arelion', 'loss' => 15.0, 'avg' => 42.0, 'loss_classification' => 'suspected_forwarding_loss_origin', 'is_timeout' => false];
$rcaSnaps = [
    $makeRcaSnap(1, 101, 'de-edge-01', '10.1.0.1', 'poller-de', 'Germany', 'degraded', 15.0, 48.0, [
        ['hop' => 1, 'host' => 'gw-de', 'ip' => '10.10.0.1', 'kind' => 'internal', 'loss' => 0.0, 'avg' => 1.0, 'is_timeout' => false],
        $sharedIspHop,
        ['hop' => 4, 'host' => 'dc-core', 'ip' => '10.1.0.1', 'kind' => 'internal', 'loss' => 15.0, 'avg' => 48.0, 'loss_classification' => 'loss_propagated', 'is_timeout' => false],
    ]),
    $makeRcaSnap(2, 102, 'ro-edge-01', '10.1.0.2', 'poller-ro', 'Romania', 'degraded', 15.0, 52.0, [
        ['hop' => 1, 'host' => 'gw-ro', 'ip' => '10.20.0.1', 'kind' => 'internal', 'loss' => 0.0, 'avg' => 1.2, 'is_timeout' => false],
        $sharedIspHop,
        ['hop' => 4, 'host' => 'dc-core-2', 'ip' => '10.1.0.2', 'kind' => 'internal', 'loss' => 15.0, 'avg' => 52.0, 'loss_classification' => 'loss_propagated', 'is_timeout' => false],
    ]),
    $makeRcaSnap(3, 103, 'fr-edge-01', '10.1.0.3', 'poller-fr', 'France', 'degraded', 14.0, 45.0, [
        ['hop' => 1, 'host' => 'gw-fr', 'ip' => '10.30.0.1', 'kind' => 'internal', 'loss' => 0.0, 'avg' => 1.1, 'is_timeout' => false],
        $sharedIspHop,
        ['hop' => 4, 'host' => 'dc-core-3', 'ip' => '10.1.0.3', 'kind' => 'internal', 'loss' => 14.0, 'avg' => 45.0, 'loss_classification' => 'loss_propagated', 'is_timeout' => false],
    ]),
    $makeRcaSnap(4, 104, 'pl-edge-01', '10.1.0.4', 'poller-pl', 'Poland', 'degraded', 16.0, 51.0, [
        ['hop' => 1, 'host' => 'gw-pl', 'ip' => '10.40.0.1', 'kind' => 'internal', 'loss' => 0.0, 'avg' => 1.3, 'is_timeout' => false],
        $sharedIspHop,
        ['hop' => 4, 'host' => 'dc-core-4', 'ip' => '10.1.0.4', 'kind' => 'internal', 'loss' => 16.0, 'avg' => 51.0, 'loss_classification' => 'loss_propagated', 'is_timeout' => false],
    ]),
];
$rcaLocs = [101 => 'Germany', 102 => 'Romania', 103 => 'France', 104 => 'Poland'];
$rcaRes = FleetIncidentCorrelator::correlate($rcaSnaps, $rcaLocs);

ok($rcaRes['summary']['active_incidents'] === 1, 'groups 4 multi-site degraded paths into 1 consolidated incident');
$inc0 = $rcaRes['incidents'][0];
ok($inc0['classification'] === 'shared_isp_hop', 'classifies shared ISP hop degradation');
ok(($inc0['suspected_hop']['ip'] ?? '') === '198.51.100.1', 'pinpoints first shared degraded hop IP 198.51.100.1');
ok($inc0['affected_sites_count'] === 4 && $inc0['affected_devices_count'] === 4, 'calculates 4 affected sites and 4 impacted devices');
ok($inc0['isolated_to_single_probe'] === false, 'recognizes multi-probe WAN issue is not isolated to a single probe');
ok(($inc0['common_asns'][0]['asn'] ?? '') === 'AS1299', 'identifies common transit ASN AS1299');
ok(str_contains($inc0['servicenow_report'], 'CONSOLIDATED NETWORK INCIDENT REPORT') && str_contains($inc0['servicenow_report'], '198.51.100.1'), 'generates consolidated ServiceNow incident report');

// Isolated single-probe fault detection
$isoSnaps = [
    $makeRcaSnap(10, 201, 'core-1', '10.9.0.1', 'poller-bad', 'Bad Poller', 'degraded', 20.0, 90.0, []),
    $makeRcaSnap(11, 202, 'core-2', '10.9.0.2', 'poller-bad', 'Bad Poller', 'degraded', 25.0, 95.0, []),
    $makeRcaSnap(12, 201, 'core-1', '10.9.0.1', 'local', 'Local Poller', 'healthy', 0.0, 12.0, []),
    $makeRcaSnap(13, 202, 'core-2', '10.9.0.2', 'local', 'Local Poller', 'healthy', 0.0, 14.0, []),
];
$isoRes = FleetIncidentCorrelator::correlate($isoSnaps);
ok($isoRes['summary']['active_incidents'] === 1 && $isoRes['incidents'][0]['isolated_to_single_probe'] === true && $isoRes['incidents'][0]['classification'] === 'isolated_probe_issue', 'detects fault isolated to a single probe when another probe reaches same targets cleanly');

// SnapshotStore::listLatestDetailedPerDevice hydrates hops for RCA and respects windowMinutes
$freshTrace = $traceA;
$freshTrace['captured_at'] = gmdate('c');
$freshTrace['target'] = '10.0.0.99';
$freshTrace['hops'] = [['hop' => 1, 'host' => 'gw', 'ip' => '10.0.0.99', 'loss' => 0.0, 'snt' => 10, 'last' => 2.0, 'avg' => 2.0, 'best' => 1.8, 'wrst' => 2.2, 'stdev' => 0.1, 'delta_ms' => 2.0, 'is_timeout' => false]];
$dynStore->save(502, 'fresh-gw', $freshTrace, 'manual', 'tester');
$detailedList = $dynStore->listLatestDetailedPerDevice(50, 60);
ok(count($detailedList) >= 1 && is_array($detailedList[0]['payload']['hops'] ?? null), 'listLatestDetailedPerDevice hydrates snapshot hops for fleet RCA');

// 33. Global Hop Explorer (Layer 3 dependency graph, neighbors, first/last seen, route-change frequency)
$hopSnaps = [
    [
        'id' => 1, 'device_id' => 301, 'device_hostname' => 'RO-WAN-01', 'target' => '10.200.1.1',
        'vantage_id' => 'fra', 'vantage_name' => 'Frankfurt', 'status' => 'degraded',
        'end_to_end_loss' => 10.0, 'avg_rtt' => 28.0, 'created_at' => '2026-12-08T08:00:00+00:00',
        'payload' => ['hops' => [
            ['hop' => 1, 'host' => 'fra-gw', 'ip' => '10.1.0.1', 'kind' => 'internal', 'loss' => 0.0, 'avg' => 1.0, 'is_timeout' => false],
            ['hop' => 2, 'host' => 'FRA-CORE-RTR-01', 'ip' => '10.100.0.1', 'kind' => 'librenms', 'librenms_device_id' => 99, 'librenms_hostname' => 'FRA-CORE-RTR-01', 'librenms_interface' => 'xe-0/0/1', 'owner_label' => 'LibreNMS: FRA-CORE-RTR-01', 'loss' => 10.0, 'avg' => 24.0, 'is_timeout' => false],
            ['hop' => 3, 'host' => 'RO-WAN-01', 'ip' => '10.200.1.1', 'kind' => 'internal', 'loss' => 10.0, 'avg' => 28.0, 'is_timeout' => false],
        ]],
    ],
    [
        'id' => 2, 'device_id' => 302, 'device_hostname' => 'PL-WAN-02', 'target' => '10.200.2.2',
        'vantage_id' => 'fra', 'vantage_name' => 'Frankfurt', 'status' => 'healthy',
        'end_to_end_loss' => 0.0, 'avg_rtt' => 25.4, 'created_at' => '2026-12-08T08:30:00+00:00',
        'payload' => ['hops' => [
            ['hop' => 1, 'host' => 'fra-gw', 'ip' => '10.1.0.1', 'kind' => 'internal', 'loss' => 0.0, 'avg' => 1.0, 'is_timeout' => false],
            ['hop' => 2, 'host' => 'FRA-CORE-RTR-01', 'ip' => '10.100.0.1', 'kind' => 'librenms', 'librenms_device_id' => 99, 'librenms_hostname' => 'FRA-CORE-RTR-01', 'librenms_interface' => 'xe-0/0/1', 'owner_label' => 'LibreNMS: FRA-CORE-RTR-01', 'loss' => 0.0, 'avg' => 25.4, 'is_timeout' => false],
            ['hop' => 3, 'host' => 'PL-WAN-02', 'ip' => '10.200.2.2', 'kind' => 'internal', 'loss' => 0.0, 'avg' => 25.4, 'is_timeout' => false],
        ]],
    ],
    // Route change: RO-WAN-01 later bypasses 10.100.0.1 via backup core 10.100.0.2
    [
        'id' => 3, 'device_id' => 301, 'device_hostname' => 'RO-WAN-01', 'target' => '10.200.1.1',
        'vantage_id' => 'fra', 'vantage_name' => 'Frankfurt', 'status' => 'healthy',
        'end_to_end_loss' => 0.0, 'avg_rtt' => 22.0, 'created_at' => '2026-12-08T09:00:00+00:00',
        'payload' => ['hops' => [
            ['hop' => 1, 'host' => 'fra-gw', 'ip' => '10.1.0.1', 'kind' => 'internal', 'loss' => 0.0, 'avg' => 1.0, 'is_timeout' => false],
            ['hop' => 2, 'host' => 'FRA-CORE-RTR-02', 'ip' => '10.100.0.2', 'kind' => 'librenms', 'loss' => 0.0, 'avg' => 18.0, 'is_timeout' => false],
            ['hop' => 3, 'host' => 'RO-WAN-01', 'ip' => '10.200.1.1', 'kind' => 'internal', 'loss' => 0.0, 'avg' => 22.0, 'is_timeout' => false],
        ]],
    ],
];
$hopLocs = [301 => 'Romania', 302 => 'Poland'];
$hopIndex = HopExplorerService::buildIndex($hopSnaps, $hopLocs, '10.100.0.1', 'all', 'paths_desc');
ok($hopIndex['summary']['total_unique_hops'] === 5 && count($hopIndex['hops']) === 1, 'HopExplorerService indexes unique hops and filters by IP search');

$hopDetail = HopExplorerService::inspectHop('10.100.0.1', $hopSnaps, $hopLocs);
ok($hopDetail !== null && $hopDetail['paths_count'] === 2 && $hopDetail['degraded_paths_count'] === 1, 'inspectHop computes traversing paths and degraded path count');
ok($hopDetail['affected_locations_count'] === 2 && $hopDetail['librenms_hostname'] === 'FRA-CORE-RTR-01' && $hopDetail['librenms_interface'] === 'xe-0/0/1', 'inspectHop tracks affected locations and LibreNMS device/interface');
ok($hopDetail['first_seen'] === '2026-12-08T08:00:00+00:00' && $hopDetail['last_seen'] === '2026-12-08T08:30:00+00:00', 'inspectHop records accurate first_seen and last_seen timestamps');
ok(count($hopDetail['upstream_hops']) === 1 && $hopDetail['upstream_hops'][0]['ip'] === '10.1.0.1' && count($hopDetail['downstream_hops']) === 2, 'inspectHop builds upstream and downstream L3 neighbor lists');
ok($hopDetail['route_changes_count'] === 1 && str_contains($hopDetail['route_changes'][0]['change'], 'dropped'), 'inspectHop tracks route-change frequency when a path drops the hop');

$recentDetailed = $dynStore->listDetailedRecent(50, 7);
ok(count($recentDetailed) >= 1 && is_array($recentDetailed[0]['payload']['hops'] ?? null), 'listDetailedRecent hydrates recent snapshot hops for Hop Explorer');

// 34. LibreNMS Interface & Device Telemetry Correlation (LibreNmsMetricsCorrelator)
$wanCongestionDiag = LibreNmsMetricsCorrelator::diagnose([
    'hostname' => 'wan-rtr-01',
    'mapping_confidence' => 'confirmed',
    'interface' => [
        'ifName' => 'xe-0/0/1',
        'speed_human' => '1 Gbps',
        'oper_status' => 'up',
        'in_util_pct' => 42.0,
        'out_util_pct' => 98.2,
        'max_util_pct' => 98.2,
        'in_errors_delta' => 0,
        'out_errors_delta' => 0,
        'in_discards_delta' => 0,
        'out_discards_delta' => 420,
        'crc_errors' => 0,
    ],
    'optical' => null,
    'cpu_pct' => 35.0,
    'uptime_sec' => 864000,
    'uptime_human' => '10d 0h 0m',
    'interface_status_changes_24h' => 0,
    'bgp' => ['total' => 4, 'established' => 4, 'down_count' => 0],
    'active_alerts' => [],
], ['loss' => 15.0, 'avg' => 48.0]);
ok($wanCongestionDiag['suspected_cause'] === 'WAN / interface congestion' && $wanCongestionDiag['severity'] === 'critical', 'correlates high utilization + discards with MTR loss as WAN interface congestion');
ok(str_contains($wanCongestionDiag['narrative'], 'confirmed IP-to-interface mapping') && str_contains($wanCongestionDiag['narrative'], '98.2%'), 'includes confirmed mapping indicator and utilization metric in narrative');

$optCrcDiag = LibreNmsMetricsCorrelator::diagnose([
    'hostname' => 'core-sw-02',
    'mapping_confidence' => 'inferred',
    'interface' => [
        'ifName' => 'et-0/0/48',
        'speed_human' => '10 Gbps',
        'oper_status' => 'up',
        'in_util_pct' => 12.0,
        'out_util_pct' => 15.0,
        'max_util_pct' => 15.0,
        'in_errors_delta' => 25,
        'out_errors_delta' => 0,
        'in_discards_delta' => 0,
        'out_discards_delta' => 0,
        'crc_errors' => 18,
    ],
    'optical' => ['rx_dbm' => -25.4, 'tx_dbm' => -2.1, 'status' => 'low_optical_power'],
    'cpu_pct' => 18.0,
    'uptime_sec' => 1800,
    'uptime_human' => '30m',
    'interface_status_changes_24h' => 3,
    'bgp' => ['total' => 2, 'established' => 1, 'down_count' => 1],
    'active_alerts' => [['rule' => 'High Port Errors', 'severity' => 'critical', 'timestamp' => gmdate('c')]],
], ['loss' => 8.0, 'avg' => 12.0]);
ok($optCrcDiag['severity'] === 'critical' && str_contains($optCrcDiag['narrative'], 'inferred interface mapping') && count($optCrcDiag['findings']) >= 5, 'correlates CRC errors, low optical RX, recent reboot, BGP down, and active alerts with inferred mapping');

ok(LibreNmsMetricsCorrelator::formatSpeed(10_000_000_000) === '10 Gbps' && LibreNmsMetricsCorrelator::formatUptime(90060) === '1d 1h 1m', 'formats interface speed and device uptime cleanly');

// 35. Adaptive Statistical Baselines & Anomaly Detection (AdaptiveBaselineEngine)
$pk1 = AdaptiveBaselineEngine::buildProfileKey(['target' => '1.1.1.1', 'vantage_id' => 'poller2', 'protocol' => 'tcp', 'port' => 443, 'ip_version' => '4', 'tos' => 184, 'packet_size' => 1472]);
$pk2 = AdaptiveBaselineEngine::buildProfileKey(['target' => '1.1.1.1', 'vantage_id' => 'poller2', 'protocol' => 'tcp', 'port' => 443, 'ip_version' => '4', 'tos' => 0, 'packet_size' => 64]);
ok($pk1 !== $pk2 && str_contains($pk1, 'dscp:184') && str_contains($pk1, 'sz:1472'), 'buildProfileKey distinguishes target, probe, protocol, port, IP version, DSCP, and packet size');

$abHist = [];
for ($i = 0; $i < 8; $i++) {
    $abHist[] = [
        'vantage_id' => 'poller2',
        'protocol' => 'icmp',
        'avg_rtt' => 25.0 + ($i % 3),
        'end_to_end_loss' => 0.0,
        'created_at' => sprintf('2026-12-%02dT14:00:00+00:00', 1 + $i),
        'payload' => [
            'protocol' => 'icmp', 'ip_version' => '4', 'tos' => 0, 'packet_size' => 64,
            'hops' => [
                ['hop' => 1, 'host' => 'gw', 'ip' => '10.0.0.1', 'delta_ms' => 1.0, 'is_timeout' => false],
                ['hop' => 2, 'host' => 'isp', 'ip' => '198.51.100.1', 'asn' => 'AS1299', 'owner_label' => 'ISP: AS1299', 'delta_ms' => 24.0, 'is_timeout' => false],
                ['hop' => 3, 'host' => 'dst', 'ip' => '1.1.1.1', 'delta_ms' => 1.0, 'is_timeout' => false],
            ],
        ],
    ];
}
// Add 2 recent elevated & lossy samples so a 3rd triggers sustained latency + persistent loss
$abHist[] = ['vantage_id' => 'poller2', 'protocol' => 'icmp', 'avg_rtt' => 82.0, 'end_to_end_loss' => 5.0, 'created_at' => '2026-12-08T14:10:00+00:00', 'payload' => ['protocol' => 'icmp', 'ip_version' => '4', 'tos' => 0, 'packet_size' => 64, 'hops' => []]];
$abHist[] = ['vantage_id' => 'poller2', 'protocol' => 'icmp', 'avg_rtt' => 84.0, 'end_to_end_loss' => 6.0, 'created_at' => '2026-12-08T14:15:00+00:00', 'payload' => ['protocol' => 'icmp', 'ip_version' => '4', 'tos' => 0, 'packet_size' => 64, 'hops' => []]];

$abBase = AdaptiveBaselineEngine::computeBaseline($abHist, ['target' => '1.1.1.1', 'vantage_id' => 'poller2', 'protocol' => 'icmp', 'ip_version' => '4', 'tos' => 0, 'packet_size' => 64], 14);
ok($abBase['time_of_day_active'] === true && $abBase['baseline_rtt_ms'] >= 25.0 && $abBase['baseline_rtt_ms'] <= 27.0 && $abBase['mad_ms'] !== null && $abBase['p95_rtt_ms'] !== null && $abBase['p99_rtt_ms'] !== null, 'computeBaseline calculates rolling median, MAD, P95, P99, and time-of-day baseline');

$anomTrace = [
    'summary' => ['avg_rtt' => 85.0, 'end_to_end_loss' => 8.0],
    'hops' => [
        ['hop' => 1, 'host' => 'gw', 'ip' => '10.0.0.1'],
        ['hop' => 2, 'host' => 'new-isp', 'ip' => '203.0.113.1', 'asn' => 'AS3356', 'owner_label' => 'ISP: AS3356 · Lumen'],
        ['hop' => 3, 'host' => 'h3', 'ip' => '203.0.113.2'],
        ['hop' => 4, 'host' => 'h4', 'ip' => '203.0.113.3'],
        ['hop' => 5, 'host' => 'h5', 'ip' => '203.0.113.4'],
        ['hop' => 6, 'host' => 'dst', 'ip' => '1.1.1.1'],
    ],
];
$abReport = AdaptiveBaselineEngine::detectAnomalies($anomTrace, $abBase);
$anomTypes = array_map(static fn (array $a): string => $a['type'], $abReport['anomalies']);
ok(in_array('time_of_day_deviation', $anomTypes, true), 'detects time-of-day latency deviation');
ok(in_array('sustained_latency_increase', $anomTypes, true), 'detects sustained latency increase across 3+ consecutive runs');
ok(in_array('persistent_packet_loss', $anomTypes, true), 'detects persistent packet loss across 3+ consecutive runs');
ok(in_array('route_length_change', $anomTypes, true), 'detects sudden route-length change (+3 hops)');
ok(in_array('unexpected_asn_change', $anomTypes, true), 'detects unexpected ASN change (AS3356 not in baseline)');

$series = AdaptiveBaselineEngine::buildAdaptiveSeries($abHist);
ok(count($series) === 10 && $series[9]['is_anomaly'] === true && $series[9]['expected_rtt'] < 30.0, 'buildAdaptiveSeries flags 84ms spike as anomaly while keeping rolling median expected RTT unpoisoned');

// 36. Adaptive Probing Frequency & Incident-Capture Policy (AdaptiveProbingPolicy)
$nowTs = strtotime('2026-12-08T10:00:00Z');
$hNonCrit = AdaptiveProbingPolicy::evaluatePathState([
    ['status' => 'healthy', 'created_at' => gmdate('c', $nowTs - 600)],
], false, [], $nowTs);
ok($hNonCrit['state'] === 'healthy' && $hNonCrit['interval_minutes'] === 60 && $hNonCrit['due_now'] === false, 'healthy non-critical path uses 60m interval and skips when last run was 10m ago');

$hCritDue = AdaptiveProbingPolicy::evaluatePathState([
    ['status' => 'healthy', 'created_at' => gmdate('c', $nowTs - 960)],
], true, [], $nowTs);
ok($hCritDue['state'] === 'healthy_critical' && $hCritDue['interval_minutes'] === 15 && $hCritDue['due_now'] === true, 'healthy critical WAN path uses 15m interval and is due after 16m');

$warnEval = AdaptiveProbingPolicy::evaluatePathState([
    ['status' => 'warning', 'created_at' => gmdate('c', $nowTs - 310)],
], false, [], $nowTs);
ok($warnEval['state'] === 'warning' && $warnEval['interval_minutes'] === 5 && $warnEval['due_now'] === true, 'warning path escalates to 5m interval');

$degBurst = AdaptiveProbingPolicy::evaluatePathState([
    ['status' => 'degraded', 'created_at' => gmdate('c', $nowTs - 70)],
    ['status' => 'degraded', 'created_at' => gmdate('c', $nowTs - 300)],
], false, [], $nowTs);
ok($degBurst['state'] === 'degraded' && $degBurst['interval_minutes'] === 1 && $degBurst['burst_capped'] === false && $degBurst['due_now'] === true, 'confirmed degradation probes every 1m during burst window');

$degCapped = AdaptiveProbingPolicy::evaluatePathState([
    ['status' => 'degraded', 'created_at' => gmdate('c', $nowTs - 120)],
    ['status' => 'degraded', 'created_at' => gmdate('c', $nowTs - 1200)],
], false, ['adaptive_degraded_burst_minutes' => 15], $nowTs);
ok($degCapped['state'] === 'degraded' && $degCapped['burst_capped'] === true && $degCapped['interval_minutes'] === 5, 'caps 1m degraded burst after 15m and backs off to 5m to protect router CPU');

$recEval = AdaptiveProbingPolicy::evaluatePathState([
    ['status' => 'healthy', 'created_at' => gmdate('c', $nowTs - 320)],
    ['status' => 'healthy', 'created_at' => gmdate('c', $nowTs - 620)],
    ['status' => 'degraded', 'created_at' => gmdate('c', $nowTs - 920)],
], false, [], $nowTs);
ok($recEval['state'] === 'recovery' && $recEval['interval_minutes'] === 5 && $recEval['due_now'] === true, 'stays in 5m recovery state until 3 consecutive healthy samples');

$stableAgain = AdaptiveProbingPolicy::evaluatePathState([
    ['status' => 'healthy', 'created_at' => gmdate('c', $nowTs - 600)],
    ['status' => 'healthy', 'created_at' => gmdate('c', $nowTs - 900)],
    ['status' => 'healthy', 'created_at' => gmdate('c', $nowTs - 1200)],
    ['status' => 'degraded', 'created_at' => gmdate('c', $nowTs - 1500)],
], false, [], $nowTs);
ok($stableAgain['state'] === 'healthy' && $stableAgain['interval_minutes'] === 60 && $stableAgain['due_now'] === false, 'returns to original 60m interval after 3 consecutive healthy recovery samples');

$lightPol = AdaptiveProbingPolicy::selectIncidentCaptureOptions('healthy', ['count' => 10]);
$deepPol = AdaptiveProbingPolicy::selectIncidentCaptureOptions('degraded', ['count' => 10]);
ok($lightPol['count'] === 5 && $lightPol['use_all_vantages'] === false && $deepPol['count'] === 20 && $deepPol['confirm_repeat'] === true && $deepPol['use_all_vantages'] === true, 'incident-capture policy selects lightweight 5-pkt checks when healthy and deep 20-pkt multi-vantage confirmation when degraded');

// 37. Named Test Profiles (Standard WAN, M365, SAP, Voice, Video, VPN, OT)
$defProfiles = SettingsStore::defaultTestProfiles();
ok(count($defProfiles) === 7, 'defaultTestProfiles provides all 7 enterprise monitoring presets');
$sanProfiles = SettingsStore::sanitizeTestProfiles([
    ['name' => 'SAP Prod', 'protocol' => 'tcp', 'port' => 3200, 'tos' => 72, 'packet_size' => 128, 'count' => 15, 'schedule' => 'hourly', 'vantage' => 'poller2', 'targets' => 'group:SAP', 'warn_rtt_ms' => 75, 'degraded_loss_pct' => 2, 'retention_days' => 90, 'exclude_maintenance' => true, 'confirm_repeat' => true, 'max_retries' => 2, 'enabled' => true],
]);
ok(count($sanProfiles) === 1 && $sanProfiles[0]['id'] === 'sap-prod' && $sanProfiles[0]['tos'] === 72 && $sanProfiles[0]['confirm_repeat'] === true, 'sanitizeTestProfiles preserves all profile fields including DSCP, thresholds, retention, maintenance, and retry policy');
$foundVoice = SettingsStore::findTestProfile('Voice', ['test_profiles' => $defProfiles]);
ok($foundVoice !== null && $foundVoice['protocol'] === 'udp' && $foundVoice['tos'] === 184, 'findTestProfile resolves Voice preset by name (UDP + EF DSCP 184)');

// 38. Global Network Health Map (GlobalHealthMapService)
$pFra = GlobalHealthMapService::project(50.11, 8.68);
$pSin = GlobalHealthMapService::project(1.35, 103.82);
ok($pFra['x'] > 500 && $pFra['x'] < 550 && $pSin['x'] > $pFra['x'] && $pSin['y'] > $pFra['y'], 'projects LibreNMS lat/lng coordinates accurately onto SVG world map');

$mapLocs = [
    1 => ['id' => 1, 'name' => 'Frankfurt', 'lat' => 50.11, 'lng' => 8.68],
    2 => ['id' => 2, 'name' => 'Singapore', 'lat' => 1.35, 'lng' => 103.82],
    3 => ['id' => 3, 'name' => 'New York', 'lat' => 40.71, 'lng' => -74.01],
];
$mapDevLocs = [401 => 2, 402 => 3];
$mapVantages = [['id' => 'fra', 'name' => 'Frankfurt']];
$mapSnaps = [
    [
        'id' => 1, 'device_id' => 401, 'device_hostname' => 'sin-wan-01', 'target' => '10.65.0.1',
        'vantage_id' => 'fra', 'vantage_name' => 'Frankfurt', 'status' => 'degraded',
        'end_to_end_loss' => 15.0, 'avg_rtt' => 172.0, 'created_at' => gmdate('c'),
        'payload' => ['hops' => [['hop' => 2, 'host' => 'isp', 'ip' => '198.51.100.1', 'asn' => 'AS1299', 'owner_label' => 'ISP: AS1299 · Arelion', 'loss' => 15.0, 'avg' => 170.0, 'is_timeout' => false]]],
    ],
    [
        'id' => 2, 'device_id' => 402, 'device_hostname' => 'nyc-wan-01', 'target' => '10.66.0.1',
        'vantage_id' => 'fra', 'vantage_name' => 'Frankfurt', 'status' => 'healthy',
        'end_to_end_loss' => 0.0, 'avg_rtt' => 86.0, 'created_at' => gmdate('c'),
        'payload' => ['hops' => [['hop' => 2, 'host' => 'isp2', 'ip' => '203.0.113.1', 'asn' => 'AS3356', 'owner_label' => 'ISP: AS3356 · Lumen', 'loss' => 0.0, 'avg' => 85.0, 'is_timeout' => false]]],
    ],
];
$mapData = GlobalHealthMapService::buildMapData($mapSnaps, $mapLocs, $mapDevLocs, $mapVantages);
ok($mapData['summary']['mapped_sites'] === 3 && $mapData['summary']['degraded_sites'] === 1 && $mapData['summary']['affected_circuits'] === 1, 'builds mapped sites, degraded site count, and affected WAN circuits');
ok(count($mapData['links']) === 2 && $mapData['links'][0]['drawable'] === true, 'constructs drawable inter-region WAN circuit arcs between mapped probe and branches');
ok(isset($mapData['available_isps']['AS1299']) && isset($mapData['available_isps']['AS3356']), 'extracts available ISPs/ASNs for carrier filtering');

$mapFiltered = GlobalHealthMapService::buildMapData($mapSnaps, $mapLocs, $mapDevLocs, $mapVantages, 'AS1299');
ok(count($mapFiltered['links']) === 1 && $mapFiltered['links'][0]['target_name'] === 'Singapore', 'filters Global Health Map circuits by specific ISP/ASN');

// 39. Bidirectional MTR (Asymmetric Routing, ISP Diff, Hop Diff, One-Way Degradation)
$fwdTrace = [
    'summary' => ['status' => 'healthy', 'avg_rtt' => 24.0, 'end_to_end_loss' => 0.0],
    'hops' => [
        ['hop' => 1, 'host' => 'gw-ro', 'ip' => '10.20.0.1', 'loss' => 0.0, 'avg' => 1.0, 'is_timeout' => false],
        ['hop' => 2, 'host' => 'arelion', 'ip' => '198.51.100.1', 'asn' => 'AS1299', 'owner_label' => 'ISP: AS1299 · Arelion', 'loss' => 0.0, 'avg' => 18.0, 'is_timeout' => false],
        ['hop' => 3, 'host' => 'fra-probe', 'ip' => '10.10.0.5', 'loss' => 0.0, 'avg' => 24.0, 'is_timeout' => false],
    ],
];
$revTrace = [
    'summary' => ['status' => 'degraded', 'avg_rtt' => 70.0, 'end_to_end_loss' => 10.0],
    'hops' => [
        ['hop' => 1, 'host' => 'gw-fra', 'ip' => '10.10.0.1', 'loss' => 0.0, 'avg' => 1.0, 'is_timeout' => false],
        ['hop' => 2, 'host' => 'lumen-1', 'ip' => '203.0.113.1', 'asn' => 'AS3356', 'owner_label' => 'ISP: AS3356 · Lumen', 'loss' => 10.0, 'avg' => 45.0, 'is_timeout' => false],
        ['hop' => 3, 'host' => 'lumen-2', 'ip' => '203.0.113.2', 'asn' => 'AS3356', 'owner_label' => 'ISP: AS3356 · Lumen', 'loss' => 10.0, 'avg' => 62.0, 'is_timeout' => false],
        ['hop' => 4, 'host' => 'lumen-3', 'ip' => '203.0.113.3', 'asn' => 'AS3356', 'owner_label' => 'ISP: AS3356 · Lumen', 'loss' => 10.0, 'avg' => 68.0, 'is_timeout' => false],
        ['hop' => 5, 'host' => 'ro-probe', 'ip' => '10.20.0.5', 'loss' => 10.0, 'avg' => 70.0, 'is_timeout' => false],
    ],
];
$biCmp = BidirectionalMtrService::compare($fwdTrace, $revTrace);
ok($biCmp['asymmetric_routing'] === true && $biCmp['different_isps'] === true, 'detects asymmetric routing and different transit ISPs between forward and reverse paths');
ok($biCmp['hop_count_diff'] === 2 && $biCmp['rtt_diff_ms'] === 46.0, 'calculates hop count difference and 46ms RTT asymmetry');
ok($biCmp['one_way_degradation'] === true && $biCmp['degradation_direction'] === 'reverse_only', 'identifies reverse-only one-way degradation');

$symCmp = BidirectionalMtrService::compare($fwdTrace, $fwdTrace);
ok($symCmp['asymmetric_routing'] === false && $symCmp['different_isps'] === false && $symCmp['one_way_degradation'] === false, 'reports symmetric healthy path when forward and reverse match');

// 40. Better ECMP, Multi-Level Route Fingerprints & Paris-Style Flow-Consistent Probing
$pathNormal = [
    ['hop' => 1, 'host' => 'xe-0-0-1.core-rtr-01.corp.net', 'ip' => '10.0.0.1', 'kind' => 'internal', 'is_timeout' => false],
    ['hop' => 2, 'host' => 'isp-a.net', 'ip' => '198.51.100.1', 'asn' => 'AS1299', 'is_timeout' => false],
    ['hop' => 3, 'host' => 'dst.net', 'ip' => '1.1.1.1', 'is_timeout' => false],
];
$pathWithTimeout = [
    ['hop' => 1, 'host' => 'xe-0-0-1.core-rtr-01.corp.net', 'ip' => '10.0.0.1', 'kind' => 'internal', 'is_timeout' => false],
    ['hop' => 2, 'host' => '???', 'ip' => '', 'is_timeout' => true],
    ['hop' => 3, 'host' => 'isp-a.net', 'ip' => '198.51.100.1', 'asn' => 'AS1299', 'is_timeout' => false],
    ['hop' => 4, 'host' => 'dst.net', 'ip' => '1.1.1.1', 'is_timeout' => false],
];
$pathSameRouterOtherIf = [
    ['hop' => 1, 'host' => 'xe-0-0-2.core-rtr-01.corp.net', 'ip' => '10.0.0.2', 'kind' => 'internal', 'is_timeout' => false],
    ['hop' => 2, 'host' => 'isp-a.net', 'ip' => '198.51.100.1', 'asn' => 'AS1299', 'is_timeout' => false],
    ['hop' => 3, 'host' => 'dst.net', 'ip' => '1.1.1.1', 'is_timeout' => false],
];
$pathIspB = [
    ['hop' => 1, 'host' => 'xe-0-0-1.core-rtr-01.corp.net', 'ip' => '10.0.0.1', 'kind' => 'internal', 'is_timeout' => false],
    ['hop' => 2, 'host' => 'isp-b.net', 'ip' => '203.0.113.1', 'asn' => 'AS3356', 'is_timeout' => false],
    ['hop' => 3, 'host' => 'dst.net', 'ip' => '1.1.1.1', 'is_timeout' => false],
];

$fp1 = RouteFingerprintAnalyzer::fingerprint($pathNormal);
$fp2 = RouteFingerprintAnalyzer::fingerprint($pathWithTimeout);
$fp3 = RouteFingerprintAnalyzer::fingerprint($pathSameRouterOtherIf);
$fp4 = RouteFingerprintAnalyzer::fingerprint($pathIspB);

ok($fp1['strict_hash'] !== $fp2['strict_hash'] && $fp1['normalized_hash'] === $fp2['normalized_hash'], 'normalized_hash ignores transient ??? timeouts that change strict_hash');
ok($fp1['router_identity_hash'] === $fp3['router_identity_hash'], 'router_identity_hash matches same router across different interfaces (xe-0-0-1 vs xe-0-0-2)');
ok($fp1['asn_path_hash'] !== $fp4['asn_path_hash'], 'asn_path_hash detects ISP provider switch (AS1299 -> AS3356)');

$histAnalysis = RouteFingerprintAnalyzer::analyzeHistory([
    ['id' => 1, 'created_at' => '2026-12-08T08:00:00Z', 'avg_rtt' => 42.0, 'vantage_id' => 'local', 'vantage_name' => 'Local', 'hops' => $pathNormal],
    ['id' => 2, 'created_at' => '2026-12-08T08:05:00Z', 'avg_rtt' => 42.5, 'vantage_id' => 'local', 'vantage_name' => 'Local', 'hops' => $pathWithTimeout],
    ['id' => 3, 'created_at' => '2026-12-08T08:10:00Z', 'avg_rtt' => 89.0, 'vantage_id' => 'local', 'vantage_name' => 'Local', 'hops' => $pathIspB],
    ['id' => 4, 'created_at' => '2026-12-08T08:15:00Z', 'avg_rtt' => 88.5, 'vantage_id' => 'local', 'vantage_name' => 'Local', 'hops' => $pathIspB],
]);
ok($histAnalysis['transient_ignored_count'] === 1 && $histAnalysis['real_change_count'] === 1, 'suppresses transient timeout false positive and counts 1 real provider change');
ok($histAnalysis['events'][0]['classification'] === 'provider_change' && $histAnalysis['events'][0]['persistence'] === 'persistent' && $histAnalysis['events'][0]['rtt_delta_ms'] === 46.5, 'classifies confirmed ISP switch as persistent provider_change with +46.5ms RTT impact');
ok(count($histAnalysis['fingerprint_history']) === 2, 'builds deduplicated route fingerprint history');

$parisArgv = MtrRunner::buildArgv('/usr/bin/mtr', '1.1.1.1', 'tcp', 10, 30, 443, false, null, '4', 0, 33434);
ok(in_array('-L', $parisArgv, true) && in_array('33434', $parisArgv, true), 'supports Paris-style flow-consistent probing via -L local port lock');

// 41. Automated Path MTU Discovery & PMTUD Black-Hole / VPN Analysis (MtuDiscoveryService)
$parsedFrag = MtuDiscoveryService::parsePingOutput("From 10.0.0.1 icmp_seq=1 Frag needed and DF set (mtu = 1400)\n", 1);
ok($parsedFrag['outcome'] === 'frag_needed' && $parsedFrag['next_hop_mtu'] === 1400, 'parses ICMP Fragmentation Needed next-hop MTU (1400B)');

$mtu1500 = MtuDiscoveryService::discover('10.0.0.10', 'local', ['ip_version' => '4'], static fn (int $sz): array => ['outcome' => 'ok', 'rtt_ms' => 12.0, 'next_hop_mtu' => null, 'raw' => 'ok']);
ok($mtu1500['ok'] === true && $mtu1500['suspected_path_mtu'] === 1500 && $mtu1500['status'] === 'healthy', 'confirms full 1500B Path MTU in fast path');

$mtuIpsec = MtuDiscoveryService::discover('10.0.0.20', 'local', ['ip_version' => '4'], static fn (int $sz): array => $sz <= 1372
    ? ['outcome' => 'ok', 'rtt_ms' => 18.0, 'next_hop_mtu' => null, 'raw' => 'ok']
    : ['outcome' => 'frag_needed', 'rtt_ms' => null, 'next_hop_mtu' => 1400, 'raw' => 'Frag needed (mtu = 1400)']);
ok($mtuIpsec['suspected_path_mtu'] === 1400 && $mtuIpsec['frag_needed_received'] === true && $mtuIpsec['pmtud_black_hole_suspected'] === false && $mtuIpsec['vpn_impact']['recommended_tcp_mss'] === 1360, 'discovers 1400B IPsec tunnel MTU via ICMP Frag Needed and recommends 1360B TCP MSS');

$mtuBlackHole = MtuDiscoveryService::discover('10.0.0.30', 'local', ['ip_version' => '4'], static fn (int $sz): array => $sz <= 1392
    ? ['outcome' => 'ok', 'rtt_ms' => 20.0, 'next_hop_mtu' => null, 'raw' => 'ok']
    : ['outcome' => 'timeout', 'rtt_ms' => null, 'next_hop_mtu' => null, 'raw' => '100% packet loss']);
ok($mtuBlackHole['pmtud_black_hole_suspected'] === true && $mtuBlackHole['status'] === 'degraded' && $mtuBlackHole['suspected_path_mtu'] >= 1416 && $mtuBlackHole['suspected_path_mtu'] <= 1424, 'detects PMTUD black hole when large packets silently time out while control packets pass');

$mtuUnreach = MtuDiscoveryService::discover('10.0.0.40', 'local', ['ip_version' => '4'], static fn (int $sz): array => ['outcome' => 'timeout', 'rtt_ms' => null, 'next_hop_mtu' => null, 'raw' => 'timeout']);
ok($mtuUnreach['ok'] === false && $mtuUnreach['status'] === 'unreachable' && $mtuUnreach['pmtud_black_hole_suspected'] === false, 'does not falsely blame MTU when baseline 56B control probe fails');

$probeMtuCmp = MtuDiscoveryService::compareAcrossProbes([
    ['vantage_id' => 'local', 'suspected_path_mtu' => 1500],
    ['vantage_id' => 'poller-vpn', 'suspected_path_mtu' => 1380],
]);
ok($probeMtuCmp['mismatch'] === true && $probeMtuCmp['diff_bytes'] === 120, 'detects Path MTU mismatch across probes (1500B vs 1380B)');

// 42. Application-Level Synthetic Monitoring / Network Experience (SyntheticMonitorService)
$m365AppSlow = SyntheticMonitorService::diagnoseExperience([
    'dns' => ['ok' => true, 'resolution_ms' => 18.0],
    'icmp' => ['available' => true, 'avg_rtt_ms' => 24.0, 'loss_pct' => 0.0],
    'tcp' => ['connected' => true, 'connect_ms' => 27.0],
    'tls' => ['ok' => true, 'handshake_ms' => 45.0, 'cert_days_remaining' => 90, 'cert_expired' => false],
    'http' => ['ok' => true, 'http_code' => 200, 'total_ms' => 1850.0],
]);
ok($m365AppSlow['fault_domain'] === 'application' && str_contains($m365AppSlow['diagnosis'], 'application or service response'), 'distinguishes healthy network from slow 1850ms HTTP application response');

$dnsFail = SyntheticMonitorService::diagnoseExperience([
    'dns' => ['ok' => false, 'resolution_ms' => 500.0],
    'icmp' => ['available' => false, 'avg_rtt_ms' => 0.0, 'loss_pct' => 100.0],
]);
ok($dnsFail['fault_domain'] === 'dns', 'isolates DNS resolution failure before blaming network');

$tlsExp = SyntheticMonitorService::diagnoseExperience([
    'dns' => ['ok' => true, 'resolution_ms' => 12.0],
    'icmp' => ['available' => true, 'avg_rtt_ms' => 15.0, 'loss_pct' => 0.0],
    'tcp' => ['connected' => true, 'connect_ms' => 18.0],
    'tls' => ['ok' => true, 'handshake_ms' => 35.0, 'cert_days_remaining' => -2, 'cert_expired' => true],
    'http' => ['ok' => true, 'http_code' => 200, 'total_ms' => 120.0],
]);
ok($tlsExp['fault_domain'] === 'tls', 'flags expired TLS certificate as TLS fault domain');

$iperfGuarded = false;
try {
    SyntheticMonitorService::runIperf3('10.0.0.1', 5201, 5, false);
} catch (RuntimeException) {
    $iperfGuarded = true;
}
ok($iperfGuarded, 'enforces strict opt-in confirmation before running iPerf3 throughput tests');

// --- Versioned REST API v1 & MCP Deterministic Evidence Engine (v3.9.0) ---
$apiSnaps = [
    [
        'id' => 501,
        'device_id' => 11,
        'device_hostname' => 'ro-bucharest-wan-01',
        'target' => '10.90.1.1',
        'vantage_id' => 'bucharest',
        'vantage_label' => 'Bucharest',
        'status' => 'degraded',
        'avg_rtt' => 88.5,
        'end_to_end_loss' => 12.0,
        'hop_count' => 3,
        'created_at' => '2026-12-08T09:00:00Z',
        'payload' => [
            'hops' => [
                ['hop' => 1, 'ip' => '10.10.0.1', 'host' => 'gw-ro', 'asn' => 'AS64512', 'owner_label' => 'Corp WAN', 'avg' => 2.0, 'loss' => 0.0, 'delta_ms' => 2.0],
                ['hop' => 2, 'ip' => '80.150.1.1', 'host' => 'fra-edge.dtag.de', 'asn' => 'AS3320', 'owner_label' => 'Deutsche Telekom', 'avg' => 84.0, 'loss' => 12.0, 'delta_ms' => 82.0],
                ['hop' => 3, 'ip' => '10.90.1.1', 'host' => 'sap-gw-01', 'asn' => 'AS64512', 'owner_label' => 'Corp WAN', 'avg' => 88.5, 'loss' => 12.0, 'delta_ms' => 4.5],
            ],
        ],
    ],
    [
        'id' => 502,
        'device_id' => 12,
        'device_hostname' => 'de-frankfurt-wan-01',
        'target' => '10.90.1.2',
        'vantage_id' => 'frankfurt',
        'vantage_label' => 'Frankfurt',
        'status' => 'healthy',
        'avg_rtt' => 14.0,
        'end_to_end_loss' => 0.0,
        'hop_count' => 2,
        'created_at' => '2026-12-08T09:01:00Z',
        'payload' => [
            'hops' => [
                ['hop' => 1, 'ip' => '62.115.1.1', 'host' => 'fra-b1.twelve99.net', 'asn' => 'AS1299', 'owner_label' => 'Arelion', 'avg' => 8.0, 'loss' => 0.0, 'delta_ms' => 8.0],
                ['hop' => 2, 'ip' => '10.90.1.2', 'host' => 'sap-gw-02', 'asn' => 'AS64512', 'owner_label' => 'Corp WAN', 'avg' => 14.0, 'loss' => 0.0, 'delta_ms' => 6.0],
            ],
        ],
    ],
];
$apiLocs = [11 => 'Romania - Bucharest', 12 => 'Germany - Frankfurt'];

$provHealth = MtrApiEvidenceService::buildProviderHealth($apiSnaps, $apiLocs, '3320');
ok(
    count($provHealth['providers']) === 1
    && $provHealth['providers'][0]['asn'] === 'AS3320'
    && $provHealth['providers'][0]['status'] === 'degraded'
    && in_array('Romania - Bucharest', $provHealth['providers'][0]['affected_sites'], true),
    'aggregates degraded ISP/ASN health and affected sites deterministically'
);

$affectedRo = MtrApiEvidenceService::filterAffectedDevices($apiSnaps, $apiLocs, ['location' => 'Romania']);
ok(
    $affectedRo['summary']['affected_count'] === 1
    && $affectedRo['devices'][0]['hostname'] === 'ro-bucharest-wan-01'
    && $affectedRo['devices'][0]['worst_hop']['ip'] === '80.150.1.1',
    'filters impacted devices by LibreNMS location and identifies worst hop'
);

$affectedByAsn = MtrApiEvidenceService::filterAffectedDevices($apiSnaps, $apiLocs, ['asn' => 'AS1299']);
ok(
    $affectedByAsn['summary']['affected_count'] === 0,
    'excludes healthy paths from affected-devices by default'
);

// --- Combined Layer 2 / Layer 3 LAN Topology Correlation (v4.1.0) ---
$lanTrace = [
    'device_id' => 900,
    'device_hostname' => 'Industrial workstation',
    'target' => '10.120.50.25',
    'hops' => [
        ['hop' => 1, 'ip' => '10.120.50.1', 'host' => 'lan-core-01', 'librenms_device_id' => 300, 'librenms_hostname' => 'LAN core switch', 'loss' => 0.0, 'avg' => 1.4, 'kind' => 'internal'],
        ['hop' => 2, 'ip' => '10.120.0.1', 'host' => 'fg-plant-01', 'librenms_device_id' => 400, 'librenms_hostname' => 'FortiGate firewall', 'loss' => 0.0, 'avg' => 2.1, 'kind' => 'internal'],
        ['hop' => 3, 'ip' => '172.16.10.1', 'host' => 'veloc-edge-01', 'loss' => 0.0, 'avg' => 4.2, 'kind' => 'isp', 'owner_label' => 'WAN team responsibility'],
    ],
];
$lanCtx = [
    'arp' => [['device_id' => 300, 'port_id' => 3001, 'mac_address' => '00:1b:21:aa:bb:cc', 'ipv4_address' => '10.120.50.25']],
    'fdb' => [
        ['device_id' => 100, 'port_id' => 1024, 'mac_address' => '00:1b:21:aa:bb:cc', 'vlan_id' => 750],
        ['device_id' => 200, 'port_id' => 2001, 'mac_address' => '00:1b:21:aa:bb:cc', 'vlan_id' => 750],
    ],
    'vlans' => [750 => ['vlan_id' => 750, 'vlan_vlan' => 750, 'vlan_name' => 'OT-Plant']],
    'links' => [
        ['local_device_id' => 100, 'local_port_id' => 1049, 'remote_device_id' => 200, 'remote_port_id' => 2001, 'protocol' => 'lldp'],
        ['local_device_id' => 200, 'local_port_id' => 2010, 'remote_device_id' => 300, 'remote_port_id' => 3010, 'protocol' => 'lldp'],
    ],
    'lacp' => [
        ['device_id' => 200, 'lag_port_id' => 2910, 'member_port_id' => 2001],
    ],
    'ports' => [
        1024 => ['port_id' => 1024, 'device_id' => 100, 'ifName' => '1/1/24', 'ifSpeed' => 1_000_000_000, 'ifOperStatus' => 'up', 'in_errors_delta' => 0, 'out_errors_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0],
        2001 => ['port_id' => 2001, 'device_id' => 200, 'ifName' => '1/1/1', 'ifSpeed' => 10_000_000_000, 'ifOperStatus' => 'up', 'in_errors_delta' => 0, 'out_errors_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0],
        2910 => ['port_id' => 2910, 'device_id' => 200, 'ifName' => 'LACP 10', 'ifSpeed' => 20_000_000_000, 'ifOperStatus' => 'up', 'in_errors_delta' => 0, 'out_errors_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 42],
        3010 => ['port_id' => 3010, 'device_id' => 300, 'ifName' => 'Eth1/10', 'ifSpeed' => 20_000_000_000, 'ifOperStatus' => 'up', 'in_errors_delta' => 0, 'out_errors_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0],
    ],
    'devices' => [
        100 => ['device_id' => 100, 'hostname' => 'sw-acc-01', 'sysName' => 'ALE OS6860', 'hardware' => 'OS6860E-P24', 'type' => 'network'],
        200 => ['device_id' => 200, 'hostname' => 'sw-dist-01', 'sysName' => 'Distribution-01', 'hardware' => 'OS6900', 'type' => 'network'],
        300 => ['device_id' => 300, 'hostname' => 'sw-core-01', 'sysName' => 'LAN Core', 'hardware' => 'OS9900', 'type' => 'network'],
    ],
    'active_alerts' => [],
];

$combinedL2L3 = LanTopologyCorrelator::buildCombinedPath($lanTrace, $lanCtx);
ok(
    $combinedL2L3['l2_available'] === true
    && $combinedL2L3['l2_nodes_count'] === 3
    && $combinedL2L3['vlan'] === 750
    && $combinedL2L3['fault_layer'] === 'L2'
    && str_contains($combinedL2L3['suspected_problem'], 'LACP 10'),
    'correlates ARP/FDB/LLDP/LACP into combined L2/L3 path and pinpoints distribution LACP discards'
);

$l2Nodes = array_values(array_filter($combinedL2L3['nodes'], static fn (array $n): bool => $n['layer'] === 'L2'));
$l3Nodes = array_values(array_filter($combinedL2L3['nodes'], static fn (array $n): bool => $n['layer'] === 'L3'));
ok(
    count($l2Nodes) === 3
    && $l2Nodes[0]['mapping_confidence'] === 'inferred'
    && $l2Nodes[1]['badge'] === 'Errors detected'
    && count($l3Nodes) === 2
    && $l3Nodes[0]['mapping_confidence'] === 'observed',
    'marks Layer 2 hops explicitly as inferred and Layer 3 MTR hops as observed without duplicating gateway'
);

// --- Extended Interface & Device Health Correlation (v4.2.0: LACP, STP, Memory, Flapping, Duplex) ---
$switchDiag = LibreNmsMetricsCorrelator::diagnose([
    'hostname' => 'ALE-CORE-01',
    'mapping_confidence' => 'confirmed',
    'interface' => [
        'ifName' => '1/1/48',
        'speed_human' => '10 Gbps',
        'duplex' => 'Half',
        'oper_status' => 'up',
        'max_util_pct' => 94.0,
        'in_util_pct' => 80.0,
        'out_util_pct' => 94.0,
        'crc_errors' => 1284,
        'out_discards_delta' => 8420,
        'in_discards_delta' => 0,
        'in_errors_delta' => 0,
        'out_errors_delta' => 0,
    ],
    'optical' => ['rx_dbm' => -18.4, 'tx_dbm' => -2.1, 'status' => 'low_optical_power'],
    'cpu_pct' => 12.0,
    'memory_pct' => 92.5,
    'lacp' => ['active_members' => 1, 'total_members' => 2, 'label' => '1 / 2', 'degraded' => true],
    'stp' => ['topology_changes' => 5, 'time_since_tc_sec' => 120, 'recent_tc' => true],
    'interface_status_changes_24h' => 4,
    'uptime_sec' => 864000,
    'active_alerts' => [],
]);
$findingsText = implode(' | ', $switchDiag['findings']);
ok(
    $switchDiag['severity'] === 'critical'
    && str_contains($findingsText, 'flapping')
    && str_contains($findingsText, 'LACP')
    && str_contains($findingsText, 'STP')
    && str_contains($findingsText, 'Half Duplex')
    && str_contains($findingsText, 'memory'),
    'diagnoses interface flapping, degraded LACP bundle, STP topology changes, high memory, and half-duplex mismatch'
);

// --- LAN vs WAN Responsibility Detection (v4.3.0) ---
$wanEscalation = ResponsibilityDetector::evaluate(
    ['summary' => ['status' => 'degraded', 'end_to_end_loss' => 24.0, 'avg_rtt' => 45.0], 'hops' => []],
    [
        'nodes' => [
            ['layer' => 'L2', 'role' => 'access', 'title' => 'Access switch', 'status' => 'healthy'],
            ['layer' => 'L2', 'role' => 'distribution', 'title' => 'Distribution switch', 'status' => 'healthy'],
            ['layer' => 'L2', 'role' => 'core', 'title' => 'LAN core switch', 'status' => 'healthy'],
            ['layer' => 'L3', 'role' => 'firewall', 'title' => 'FortiGate firewall', 'status' => 'healthy'],
            ['layer' => 'L3', 'role' => 'wan', 'title' => 'VeloCloud WAN edge', 'status' => 'healthy'],
        ],
    ]
);
ok(
    $wanEscalation['escalation_required'] === true
    && $wanEscalation['recommended_team'] === 'WAN team'
    && str_contains($wanEscalation['summary'], 'Available LAN telemetry does not show an obvious fault'),
    'recommends WAN team escalation when LAN/firewall/WAN-edge are healthy and remote destination has 24% loss'
);

$lanEscalation = ResponsibilityDetector::evaluate(
    ['summary' => ['status' => 'degraded', 'end_to_end_loss' => 15.0, 'avg_rtt' => 30.0], 'hops' => []],
    $combinedL2L3
);
ok(
    $lanEscalation['escalation_required'] === true
    && $lanEscalation['recommended_team'] === 'LAN team',
    'recommends LAN team escalation when distribution switch shows LACP discards before escalating to WAN'
);

$fwEscalation = ResponsibilityDetector::evaluate(
    ['summary' => ['status' => 'degraded', 'end_to_end_loss' => 10.0, 'avg_rtt' => 22.0], 'hops' => []],
    [
        'nodes' => [
            ['layer' => 'L2', 'role' => 'access', 'title' => 'Access switch', 'status' => 'healthy'],
            ['layer' => 'L2', 'role' => 'core', 'title' => 'LAN core', 'status' => 'healthy'],
            ['layer' => 'L3', 'role' => 'firewall', 'title' => 'FortiGate firewall', 'status' => 'degraded', 'badge' => '10.0% loss'],
        ],
    ]
);
ok(
    $fwEscalation['recommended_team'] === 'Security / Firewall team',
    'recommends Security / Firewall team when LAN is healthy and degradation starts at site firewall'
);

// --- Site Troubleshooting Workspace (v4.4.0) ---
$siteReport = SiteWorkspaceService::assembleSiteReport(
    'Romania — Plant 01',
    [
        ['device_id' => 1, 'hostname' => 'ro-p01-core-01', 'hardware' => 'OS9900', 'type' => 'network', 'status' => 1, 'ping_ms' => 1.0],
        ['device_id' => 2, 'hostname' => 'ro-p01-dist-01', 'hardware' => 'OS6900', 'type' => 'network', 'status' => 1, 'ping_ms' => 2.0],
        ['device_id' => 3, 'hostname' => 'ro-p01-acc-01', 'hardware' => 'OS6860', 'type' => 'network', 'status' => 1, 'ping_ms' => 2.5],
        ['device_id' => 4, 'hostname' => 'ro-p01-fg-ot-01', 'hardware' => 'FortiGate 200F', 'type' => 'firewall', 'status' => 1, 'ping_ms' => 3.0],
        ['device_id' => 5, 'hostname' => 'ro-p01-velo-01', 'hardware' => 'VeloCloud 640', 'type' => 'network', 'status' => 1, 'ping_ms' => 2.0],
    ],
    [
        ['port_id' => 10, 'device_id' => 2, 'ifName' => 'LACP 10', 'ifAlias' => 'Core Uplink', 'max_util_pct' => 92.0, 'in_util_pct' => 70.0, 'out_util_pct' => 92.0, 'errors_delta' => 12, 'discards_delta' => 45],
    ],
    [
        ['device_id' => 2, 'rule' => 'Port Errors', 'severity' => 'warning', 'timestamp' => '2026-12-08 09:00:00'],
    ],
    [
        ['device_id' => 4, 'datetime' => '2026-12-07 14:10:00', 'type' => 'oxidized', 'message' => 'Policy config changed'],
    ],
    [
        ['device_id' => null, 'label' => 'Frankfurt datacenter', 'target' => '10.90.0.1', 'status' => 'healthy', 'avg_rtt' => 28.0, 'end_to_end_loss' => 0.0],
    ]
);
ok(
    $siteReport['status'] === 'degraded'
    && $siteReport['summary']['lan_devices'] === 3
    && $siteReport['summary']['unreachable_count'] === 0
    && $siteReport['summary']['interfaces_with_errors'] === 1
    && $siteReport['summary']['high_util_interfaces'] === 1
    && $siteReport['summary']['active_alerts_count'] === 1
    && $siteReport['summary']['config_changes_7d'] === 1
    && count($siteReport['roles']['core']) === 1
    && count($siteReport['roles']['firewall']) === 1
    && count($siteReport['roles']['wan']) === 1
    && count($siteReport['diagnostic_targets']) === 5,
    'assembles complete site troubleshooting workspace with role classification, errors, alerts, config changes & diagnostic targets'
);

// --- Offline Enterprise Mode, Custom IP Prefix Classification & Nautobot Import (v4.5.0) ---
$pfxRules = PrefixClassifier::parseTextRules("10.10.0.0/16 | Datacenter | Frankfurt\n10.30.0.0/16 | OT infrastructure\n10.30.5.0/24 | PLC Cell A | Plant 01\n10.50.0.0/16 | Management network");
$lpmMatch = PrefixClassifier::classify('10.30.5.25', $pfxRules);
ok(
    $lpmMatch !== null && $lpmMatch['classification'] === 'PLC Cell A' && $lpmMatch['prefix'] === '10.30.5.0/24' && $lpmMatch['location'] === 'Plant 01',
    'applies longest-prefix-match (LPM) CIDR classification for internal networks'
);

$nbImported = PrefixClassifier::parseNautobotPayload([
    'results' => [
        ['prefix' => '10.20.0.0/16', 'role' => ['name' => 'Corporate LAN'], 'location' => ['name' => 'Bucharest']],
        ['prefix' => '10.40.0.0/16', 'role' => ['name' => 'WAN transit'], 'site' => ['name' => 'Frankfurt']],
    ],
]);
ok(
    count($nbImported) === 2 && $nbImported[0]['classification'] === 'Corporate LAN' && $nbImported[0]['source'] === 'nautobot',
    'imports IPAM prefix classifications and locations from Nautobot API payload'
);

$offlineEnricher = new HopEnricher();
$offlineRes = $offlineEnricher->enrich([
    ['hop' => 1, 'host' => '10.30.1.5', 'ip' => '10.30.1.5', 'is_timeout' => false, 'loss' => 0.0, 'avg' => 1.5],
    ['hop' => 2, 'host' => '1.1.1.1', 'ip' => '1.1.1.1', 'is_timeout' => false, 'loss' => 0.0, 'avg' => 14.0],
], false, true, $pfxRules, true);
ok(
    $offlineRes['hops'][0]['prefix_classification'] === 'OT infrastructure'
    && str_contains($offlineRes['hops'][0]['owner_label'], 'OT infrastructure')
    && $offlineRes['hops'][1]['asn'] === null
    && str_contains($offlineRes['hops'][1]['owner_label'], 'Offline Mode'),
    'enforces Offline Enterprise Mode (blocks external ASN lookups) while applying custom IP prefix classifications'
);

// --- Audit P0/P1 Regression Tests (v4.7.0: 2.1 - 2.5) ---
// 2.1: 80% ICMP rate-limited firewall hop must NOT be flagged as degraded or escalated to Firewall team
$rlAnalyzed = MtrRunner::analyzeHops([
    ['hop' => 1, 'host' => 'lan-core', 'ip' => '10.10.0.1', 'is_timeout' => false, 'loss' => 0.0, 'snt' => 20, 'avg' => 1.0, 'wrst' => 1.5, 'stdev' => 0.1, 'delta_ms' => 1.0],
    ['hop' => 2, 'host' => 'fg-site-01', 'ip' => '10.10.0.254', 'is_timeout' => false, 'loss' => 80.0, 'snt' => 20, 'avg' => 2.0, 'wrst' => 3.0, 'stdev' => 0.2, 'delta_ms' => 1.0],
    ['hop' => 3, 'host' => 'velo-wan', 'ip' => '172.16.0.1', 'is_timeout' => false, 'loss' => 0.0, 'snt' => 20, 'avg' => 5.0, 'wrst' => 6.0, 'stdev' => 0.3, 'delta_ms' => 3.0],
    ['hop' => 4, 'host' => '10.90.0.1', 'ip' => '10.90.0.1', 'is_timeout' => false, 'loss' => 0.0, 'snt' => 20, 'avg' => 25.0, 'wrst' => 26.0, 'stdev' => 0.4, 'delta_ms' => 20.0],
], null, null, '10.90.0.1', 30);
$rlL2 = LanTopologyCorrelator::buildCombinedPath(['target' => '10.90.0.1', 'hops' => $rlAnalyzed['hops'], 'summary' => $rlAnalyzed['summary']], []);
$rlResp = ResponsibilityDetector::evaluate(['hops' => $rlAnalyzed['hops'], 'summary' => $rlAnalyzed['summary']], $rlL2);
ok(
    $rlAnalyzed['hops'][1]['loss_classification'] === 'rate_limited'
    && $rlL2['fault_layer'] === 'none'
    && $rlResp['escalation_required'] === false
    && $rlResp['recommended_team'] === 'No escalation required',
    '2.1: does not misclassify 80% ICMP rate-limited firewall hop as firewall degradation'
);

// 2.2: Missing LAN telemetry + unreachable destination must return Insufficient evidence (not Escalate to WAN)
$missingLanResp = ResponsibilityDetector::evaluate(
    ['summary' => ['status' => 'unreachable', 'end_to_end_loss' => 100.0, 'destination_reached' => false], 'hops' => []],
    ['nodes' => []]
);
ok(
    $missingLanResp['recommended_team'] === 'Insufficient evidence'
    && $missingLanResp['evidence_sufficient'] === false
    && $missingLanResp['escalation_required'] === false,
    '2.2: returns Insufficient evidence instead of escalating to WAN when LAN telemetry is not observed'
);

$emptyTelemetryResp = ResponsibilityDetector::evaluate(['summary' => [], 'hops' => []], ['nodes' => []]);
ok(
    $emptyTelemetryResp['severity'] === 'unknown' && $emptyTelemetryResp['evidence_sufficient'] === false,
    '2.2: never defaults missing destination telemetry to healthy'
);

// 2.3 & 2.4: Short trace stopping at 10.30.0.1 (0% loss) when target was 10.40.0.1 must be unreachable (100% loss) in BOTH MtrRunner and LossAnalyzer
$shortHops = [
    ['hop' => 1, 'host' => '10.10.0.1', 'ip' => '10.10.0.1', 'is_timeout' => false, 'loss' => 0.0, 'snt' => 10, 'avg' => 1.0, 'wrst' => 1.2, 'stdev' => 0.1, 'delta_ms' => 1.0],
    ['hop' => 2, 'host' => '10.20.0.1', 'ip' => '10.20.0.1', 'is_timeout' => false, 'loss' => 0.0, 'snt' => 10, 'avg' => 2.0, 'wrst' => 2.3, 'stdev' => 0.1, 'delta_ms' => 1.0],
    ['hop' => 3, 'host' => '10.30.0.1', 'ip' => '10.30.0.1', 'is_timeout' => false, 'loss' => 0.0, 'snt' => 10, 'avg' => 3.0, 'wrst' => 3.4, 'stdev' => 0.1, 'delta_ms' => 1.0],
];
$shortRunner = MtrRunner::analyzeHops($shortHops, null, null, '10.40.0.1', 30);
$shortAnalyzer = \LibreNMS\Plugins\Mtr\Analysis\LossAnalyzer::analyze($shortHops, '10.40.0.1', 30);
ok(
    $shortRunner['summary']['destination_reached'] === false
    && $shortRunner['summary']['path_completion'] === 'unreachable'
    && $shortRunner['summary']['status'] === 'unreachable'
    && $shortRunner['summary']['end_to_end_loss'] === 100.0
    && $shortAnalyzer['reachable'] === false
    && $shortAnalyzer['status'] === 'unreachable'
    && $shortAnalyzer['end_to_end_loss'] === 100.0,
    '2.3 & 2.4: marks short trace not reaching requested IP 10.40.0.1 as unreachable (100% loss) identically in MtrRunner & LossAnalyzer'
);

// 2.5: Strict MAC + LACP uplink binding prevents selecting wrong access switch or other-MAC FDB entry
$macBindCtx = [
    'arp' => [
        ['device_id' => 300, 'port_id' => 3001, 'mac_address' => 'aa:bb:cc:11:22:33', 'ipv4_address' => '10.120.50.25'],
    ],
    'fdb' => [
        // Different MAC on a non-uplink port (must be ignored!)
        ['device_id' => 999, 'port_id' => 9901, 'mac_address' => 'de:ad:be:ef:00:01', 'vlan_id' => 750],
        // Correct MAC on an LACP LAG whose physical member 2001 has an LLDP neighbor (must be treated as uplink!)
        ['device_id' => 200, 'port_id' => 2910, 'mac_address' => 'aa:bb:cc:11:22:33', 'vlan_id' => 750],
        // Correct MAC on true physical access port 1024 on switch 100
        ['device_id' => 100, 'port_id' => 1024, 'mac_address' => 'aa:bb:cc:11:22:33', 'vlan_id' => 750],
    ],
    'links' => [
        ['local_device_id' => 100, 'local_port_id' => 1049, 'remote_device_id' => 200, 'remote_port_id' => 2001, 'protocol' => 'lldp'],
    ],
    'lacp' => [
        ['device_id' => 200, 'lag_port_id' => 2910, 'member_port_id' => 2001],
    ],
    'ports' => [
        1024 => ['port_id' => 1024, 'device_id' => 100, 'ifName' => '1/1/24', 'ifSpeed' => 1_000_000_000, 'ifOperStatus' => 'up'],
        2910 => ['port_id' => 2910, 'device_id' => 200, 'ifName' => 'LACP 10', 'ifType' => 'ieee8023adLag', 'ifSpeed' => 20_000_000_000, 'ifOperStatus' => 'up'],
    ],
    'devices' => [
        100 => ['device_id' => 100, 'hostname' => 'true-access-sw'],
        200 => ['device_id' => 200, 'hostname' => 'dist-lag-sw'],
        999 => ['device_id' => 999, 'hostname' => 'wrong-mac-sw'],
    ],
];
$macBindRes = LanTopologyCorrelator::buildCombinedPath(['target' => '10.120.50.25', 'hops' => []], $macBindCtx);
$firstL2 = array_values(array_filter($macBindRes['nodes'], static fn (array $n): bool => $n['layer'] === 'L2'))[0] ?? null;
ok(
    $firstL2 !== null && (int) $firstL2['device_id'] === 100 && $firstL2['interface'] === '1/1/24',
    '2.5: binds ARP MAC strictly and propagates LLDP uplink status across LACP LAGs to pick true access switch'
);

// 2.6: STP-aware path selection skips STP-blocked redundant Distribution B and picks forwarding Distribution A
$stpDiamondCtx = [
    'arp' => [['device_id' => 300, 'port_id' => 3001, 'mac_address' => 'aa:bb:cc:00:00:01', 'ipv4_address' => '10.120.50.25']],
    'fdb' => [
        ['device_id' => 100, 'port_id' => 1024, 'mac_address' => 'aa:bb:cc:00:00:01', 'vlan_id' => 750],
        ['device_id' => 201, 'port_id' => 2101, 'mac_address' => 'aa:bb:cc:00:00:01', 'vlan_id' => 750],
    ],
    'links' => [
        // Dist B (202) listed FIRST in LLDP, but port 1050 is STP blocking!
        ['local_device_id' => 100, 'local_port_id' => 1050, 'remote_device_id' => 202, 'remote_port_id' => 2201, 'protocol' => 'lldp'],
        ['local_device_id' => 202, 'local_port_id' => 2202, 'remote_device_id' => 300, 'remote_port_id' => 3002, 'protocol' => 'lldp'],
        // Dist A (201) is STP forwarding
        ['local_device_id' => 100, 'local_port_id' => 1049, 'remote_device_id' => 201, 'remote_port_id' => 2101, 'protocol' => 'lldp'],
        ['local_device_id' => 201, 'local_port_id' => 2102, 'remote_device_id' => 300, 'remote_port_id' => 3001, 'protocol' => 'lldp'],
    ],
    'stp_ports' => [
        1050 => 'blocking',
        1049 => 'forwarding',
    ],
    'ports' => [
        1024 => ['port_id' => 1024, 'device_id' => 100, 'ifName' => '1/1/24', 'ifSpeed' => 1_000_000_000, 'ifOperStatus' => 'up'],
        1049 => ['port_id' => 1049, 'device_id' => 100, 'ifName' => '1/1/49', 'ifSpeed' => 10_000_000_000, 'ifOperStatus' => 'up'],
        1050 => ['port_id' => 1050, 'device_id' => 100, 'ifName' => '1/1/50', 'ifSpeed' => 10_000_000_000, 'ifOperStatus' => 'up'],
    ],
    'devices' => [
        100 => ['device_id' => 100, 'hostname' => 'access-sw'],
        201 => ['device_id' => 201, 'hostname' => 'dist-a'],
        202 => ['device_id' => 202, 'hostname' => 'dist-b'],
        300 => ['device_id' => 300, 'hostname' => 'core-sw'],
    ],
];
$stpRes = LanTopologyCorrelator::buildCombinedPath(['target' => '10.120.50.25', 'hops' => []], $stpDiamondCtx);
$stpL2Ids = array_values(array_map(static fn (array $n): int => (int) $n['device_id'], array_filter($stpRes['nodes'], static fn (array $n): bool => $n['layer'] === 'L2')));
ok(
    $stpL2Ids === [100, 201, 300] && $stpRes['partial_topology'] === false,
    '2.6: skips STP-blocked redundant Distribution B and follows forwarding Distribution A to Core'
);

// 2.8: Physical LACP member 1/1/50 CRC errors must NOT be hidden when aggregate LACP 10 is UP with 0 errors
$lacpMemberCtx = [
    'arp' => [['device_id' => 200, 'port_id' => 2910, 'mac_address' => 'aa:bb:cc:00:00:02', 'ipv4_address' => '10.120.50.26']],
    'fdb' => [['device_id' => 100, 'port_id' => 1024, 'mac_address' => 'aa:bb:cc:00:00:02', 'vlan_id' => 750]],
    'links' => [['local_device_id' => 100, 'local_port_id' => 1049, 'remote_device_id' => 200, 'remote_port_id' => 2049, 'protocol' => 'lldp']],
    'lacp' => [
        ['device_id' => 200, 'lag_port_id' => 2910, 'member_port_id' => 2049],
        ['device_id' => 200, 'lag_port_id' => 2910, 'member_port_id' => 2050],
    ],
    'ports' => [
        1024 => ['port_id' => 1024, 'device_id' => 100, 'ifName' => '1/1/24', 'ifSpeed' => 1_000_000_000, 'ifOperStatus' => 'up'],
        2910 => ['port_id' => 2910, 'device_id' => 200, 'ifName' => 'LACP 10', 'ifSpeed' => 20_000_000_000, 'ifOperStatus' => 'up', 'in_errors_delta' => 0, 'out_errors_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0],
        2049 => ['port_id' => 2049, 'device_id' => 200, 'ifName' => '1/1/49', 'ifSpeed' => 10_000_000_000, 'ifOperStatus' => 'up', 'in_errors_delta' => 0, 'out_errors_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0],
        2050 => ['port_id' => 2050, 'device_id' => 200, 'ifName' => '1/1/50', 'ifSpeed' => 10_000_000_000, 'ifOperStatus' => 'up', 'in_errors_delta' => 12840, 'out_errors_delta' => 0, 'in_discards_delta' => 0, 'out_discards_delta' => 0],
    ],
    'devices' => [
        100 => ['device_id' => 100, 'hostname' => 'access-sw'],
        200 => ['device_id' => 200, 'hostname' => 'core-sw'],
    ],
];
$lacpRes = LanTopologyCorrelator::buildCombinedPath(['target' => '10.120.50.26', 'hops' => []], $lacpMemberCtx);
$coreNode = array_values(array_filter($lacpRes['nodes'], static fn (array $n): bool => ($n['device_id'] ?? 0) === 200))[0] ?? null;
ok(
    $lacpRes['fault_layer'] === 'L2'
    && $coreNode !== null
    && $coreNode['badge'] === 'Member degraded'
    && count($coreNode['lacp_members']) === 2
    && str_contains($lacpRes['suspected_problem'], '1/1/50'),
    '2.8: surfaces physical LACP member 1/1/50 errors even when aggregate LACP 10 is UP with 0 errors'
);

// 2.9: 7-tier ownership priority evaluates device_groups & device_ownership over hostname patterns and leaves unknown L3 nodes unclassified
$tierResp = ResponsibilityDetector::evaluate(
    ['summary' => ['status' => 'degraded', 'end_to_end_loss' => 15.0], 'hops' => []],
    [
        'nodes' => [
            // Hostname says "wan-helper" but LibreNMS group says Plant-LAN -> must classify as LAN (core), not WAN!
            ['layer' => 'L3', 'title' => 'wan-helper-01', 'device_groups' => ['Plant-LAN'], 'status' => 'degraded', 'badge' => '15% loss'],
        ],
    ],
    ['lan_groups' => ['Plant-LAN']]
);
ok(
    $tierResp['recommended_team'] === 'LAN team',
    '2.9: LibreNMS device group ownership overrides misleading hostname substring patterns'
);

// 2.10: TelemetryStatus surfaces DB/schema failures instead of swallowing exceptions silently
$ts = new \LibreNMS\Plugins\Mtr\Contracts\TelemetryStatus();
$ts->recordFailure('ports_stack', 'LACP telemetry could not be retrieved', new RuntimeException('Unknown column ifStackStatus'));
$ts->recordFailure('stp', 'STP telemetry could not be retrieved', new RuntimeException('Table stp missing'));
$tsOut = $ts->toArray();
ok(
    $tsOut['telemetry_complete'] === false
    && $tsOut['unavailable_sources'] === ['ports_stack', 'stp']
    && count($tsOut['warnings']) === 2,
    '2.10: TelemetryStatus emits telemetry_complete=false, unavailable_sources, and warnings on DB failures'
);

// 2.1 & 2.2 (v4.9.1): Explicit 5-state incident telemetry replay classification
ok(
    MtrDataService::resolveReplayState(['incident_telemetry_status' => 'preserved', 'incident_telemetry' => ['nodes' => []]])['state'] === 'preserved'
    && MtrDataService::resolveReplayState(['incident_telemetry_status' => 'partial', 'incident_telemetry' => ['nodes' => [], 'telemetry_complete' => false]])['state'] === 'partial'
    && MtrDataService::resolveReplayState(['incident_telemetry_status' => 'failed', 'incident_telemetry_error' => 'Topology collection failed'])['can_replay'] === false
    && MtrDataService::resolveReplayState(['incident_telemetry_status' => 'failed', 'incident_telemetry_error' => 'Topology collection failed'])['state'] === 'failed'
    && MtrDataService::resolveReplayState(['incident_telemetry_status' => 'not_requested'])['state'] === 'not_requested'
    && MtrDataService::resolveReplayState([])['state'] === 'pre_preservation',
    'v4.9.1: distinguishes all 5 incident telemetry replay states (preserved, partial, failed, not_requested, pre_preservation)'
);

// 2.3 & 2.4 (v4.9.2): Single healthy LAN core + unknown access/dist/firewall/WAN-edge must return Insufficient evidence (partially_healthy), and missing node status defaults to unknown
$partialLanResp = ResponsibilityDetector::evaluate(
    ['summary' => ['status' => 'unreachable', 'end_to_end_loss' => 100.0, 'destination_reached' => false], 'hops' => []],
    [
        'nodes' => [
            ['layer' => 'L2', 'role' => 'core', 'title' => 'LAN core', 'status' => 'healthy'],
        ],
    ]
);
ok(
    $partialLanResp['lan_assessment'] === 'partially_healthy'
    && $partialLanResp['recommended_team'] === 'Insufficient evidence'
    && $partialLanResp['evidence_sufficient'] === false,
    '2.3: returns Insufficient evidence (partially_healthy) when only LAN core is healthy and other LAN/boundary stages are unknown'
);

$missingNodeStatusResp = ResponsibilityDetector::evaluate(
    ['summary' => ['status' => 'unreachable', 'end_to_end_loss' => 100.0, 'destination_reached' => false], 'hops' => []],
    [
        'nodes' => [
            ['layer' => 'L2', 'role' => 'access', 'title' => 'Access switch'], // missing 'status' key!
            ['layer' => 'L2', 'role' => 'core', 'title' => 'LAN core'],         // missing 'status' key!
        ],
    ]
);
ok(
    $missingNodeStatusResp['lan_assessment'] === 'unknown'
    && $missingNodeStatusResp['recommended_team'] === 'Insufficient evidence',
    '2.4: treats nodes with missing status key as unknown instead of healthy'
);

// 2.5 (v4.9.3): Hostname destination verification via resolved IP + normalized binary IPv6 comparison
$hostShortHops = [
    ['hop' => 1, 'host' => '10.10.1.1', 'ip' => '10.10.1.1', 'is_timeout' => false, 'loss' => 0.0, 'snt' => 10, 'avg' => 1.0, 'wrst' => 1.2, 'stdev' => 0.1, 'delta_ms' => 1.0],
    ['hop' => 2, 'host' => '10.10.2.1', 'ip' => '10.10.2.1', 'is_timeout' => false, 'loss' => 0.0, 'snt' => 10, 'avg' => 2.0, 'wrst' => 2.3, 'stdev' => 0.1, 'delta_ms' => 1.0],
    ['hop' => 3, 'host' => '10.10.3.1', 'ip' => '10.10.3.1', 'is_timeout' => false, 'loss' => 0.0, 'snt' => 10, 'avg' => 3.0, 'wrst' => 3.4, 'stdev' => 0.1, 'delta_ms' => 1.0],
];
$hostUnreached = MtrRunner::analyzeHops($hostShortHops, null, null, 'server.internal.company', 30, null, '10.50.20.15');
ok(
    $hostUnreached['summary']['requested_target'] === 'server.internal.company'
    && $hostUnreached['summary']['resolved_target'] === '10.50.20.15'
    && $hostUnreached['summary']['destination_reached'] === false
    && $hostUnreached['summary']['status'] === 'unreachable'
    && $hostUnreached['summary']['end_to_end_loss'] === 100.0,
    '2.5: rejects short trace to hostname when final hop does not match resolved IP 10.50.20.15'
);

$ipv6Hops = [
    ['hop' => 1, 'host' => '2001:db8::1', 'ip' => '2001:db8::1', 'is_timeout' => false, 'loss' => 0.0, 'snt' => 10, 'avg' => 4.0, 'wrst' => 4.5, 'stdev' => 0.1, 'delta_ms' => 4.0],
];
$ipv6Norm = MtrRunner::analyzeHops($ipv6Hops, null, null, '2001:0db8:0000:0000:0000:0000:0000:0001', 30);
ok(
    MtrRunner::ipsEqual('2001:0db8::0001', '2001:db8::1')
    && $ipv6Norm['summary']['destination_reached'] === true
    && $ipv6Norm['summary']['status'] === 'healthy',
    '2.5: compares IPv6 destinations using normalized binary addresses (inet_pton)'
);

// 2.6, 2.7, 2.8 (v4.9.4): VLAN/Site-consistent FDB scoring + ambiguity detection + provenance + source_measurement_at
$ambigCtx = [
    'arp' => [['device_id' => 300, 'port_id' => 3001, 'mac_address' => 'aa:bb:cc:dd:ee:01', 'ipv4_address' => '10.120.50.99', 'vlan_id' => 750]],
    'fdb' => [
        // Two equally credible non-uplink access switches on VLAN 750 in the same location -> must flag ambiguous!
        ['device_id' => 101, 'port_id' => 1101, 'mac_address' => 'aa:bb:cc:dd:ee:01', 'vlan_id' => 750],
        ['device_id' => 102, 'port_id' => 1201, 'mac_address' => 'aa:bb:cc:dd:ee:01', 'vlan_id' => 750],
    ],
    'ports' => [
        1101 => ['port_id' => 1101, 'device_id' => 101, 'ifName' => '1/1/1', 'ifOperStatus' => 'up'],
        1201 => ['port_id' => 1201, 'device_id' => 102, 'ifName' => '1/1/1', 'ifOperStatus' => 'up'],
    ],
    'devices' => [
        101 => ['device_id' => 101, 'hostname' => 'sw-a', 'location_id' => 5, 'last_polled' => '2026-12-08 10:00:00', 'device_groups' => ['Plant-LAN']],
        102 => ['device_id' => 102, 'hostname' => 'sw-b', 'location_id' => 5, 'last_polled' => '2026-12-08 10:00:00', 'device_groups' => ['Plant-LAN']],
        300 => ['device_id' => 300, 'hostname' => 'core-1', 'location_id' => 5],
    ],
];
$ambigRes = LanTopologyCorrelator::buildCombinedPath(['target' => '10.120.50.99', 'hops' => []], $ambigCtx);
ok(
    $ambigRes['access_switch_ambiguous'] === true
    && count($ambigRes['access_candidates']) === 2
    && $ambigRes['source_measurement_at'] === '2026-12-08 10:00:00',
    '2.6 & 2.8: detects ambiguous equally-credible access switches and preserves LibreNMS source_measurement_at timestamp'
);

ok(
    $tierResp['classification_source'] === 'librenms_device_group'
    && $tierResp['classification_confidence'] === 'high',
    '2.7: emits classification_source (librenms_device_group) and classification_confidence (high) provenance'
);

// 3.4 (v4.10.0): Healthy vs Degraded snapshot telemetry comparison
$beforeSnap = [
    'id' => 10, 'avg_rtt' => 2.1, 'end_to_end_loss' => 0.0, 'created_at' => '2026-12-08T10:00:00Z',
    'payload' => [
        'hops' => [],
        'incident_telemetry' => [
            'device_health_card' => [
                'interface' => ['crc_errors' => 0, 'max_util_pct' => 32.0],
                'lacp' => ['active_members' => 4, 'total_members' => 4, 'label' => '4 / 4'],
                'stp' => ['topology_changes' => 0],
            ],
        ],
    ],
];
$duringSnap = [
    'id' => 11, 'avg_rtt' => 24.7, 'end_to_end_loss' => 18.0, 'created_at' => '2026-12-08T10:20:00Z',
    'payload' => [
        'hops' => [],
        'incident_telemetry' => [
            'device_health_card' => [
                'interface' => ['crc_errors' => 1247, 'max_util_pct' => 87.0],
                'lacp' => ['active_members' => 3, 'total_members' => 4, 'label' => '3 / 4'],
                'stp' => ['topology_changes' => 3],
            ],
        ],
    ],
];
$cmpDiff = SnapshotStore::diff($beforeSnap, $duringSnap);
ok(
    count($cmpDiff['telemetry_comparison']['rows']) === 6
    && count($cmpDiff['telemetry_comparison']['worsened_metrics']) === 6,
    '3.4: compares before-incident vs during-incident telemetry (loss, RTT, LACP, CRC, util, STP) and highlights all 6 worsened metrics'
);

// --- ResponsibilityDetector Accuracy Fixes (v4.10.3) ---
// 1. Partial telemetry (only Core healthy, all other stages unknown) must return partial/unverified, NOT healthy/sufficient
$coreOnlyResp = ResponsibilityDetector::evaluate(
    ['summary' => [], 'hops' => []],
    [
        'nodes' => [
            ['layer' => 'L2', 'role' => 'core', 'title' => 'LAN core', 'status' => 'healthy'],
        ],
    ]
);
ok(
    $coreOnlyResp['severity'] === 'partial'
    && $coreOnlyResp['evidence_sufficient'] === false
    && $coreOnlyResp['escalation_required'] === false
    && $coreOnlyResp['lan_assessment'] === 'partially_healthy'
    && str_contains($coreOnlyResp['summary'], 'End-to-end health remains unverified'),
    'v4.10.3 #1: classifies single healthy LAN core with unknown access/dist/boundary/destination as partial/unverified rather than healthy'
);

// 2. Differentiated unconfirmed destination classifications must NOT collapse into "Unreachable (100% loss)"
$filteredResp = ResponsibilityDetector::evaluate(
    ['summary' => ['status' => 'warning', 'path_completion' => 'destination_filtered', 'destination_reached' => false], 'hops' => []],
    ['nodes' => [['layer' => 'L2', 'role' => 'core', 'title' => 'LAN core', 'status' => 'healthy']]]
);
$filteredRemote = array_values(array_filter($filteredResp['stages'], static fn (array $s): bool => $s['key'] === 'remote'))[0];
$maxTtlResp = ResponsibilityDetector::evaluate(
    ['summary' => ['status' => 'degraded', 'path_completion' => 'incomplete_max_ttl', 'destination_reached' => false], 'hops' => []],
    ['nodes' => [['layer' => 'L2', 'role' => 'core', 'title' => 'LAN core', 'status' => 'healthy']]]
);
$maxTtlRemote = array_values(array_filter($maxTtlResp['stages'], static fn (array $s): bool => $s['key'] === 'remote'))[0];
$unconfResp = ResponsibilityDetector::evaluate(
    ['summary' => ['destination_reached' => false], 'hops' => []],
    ['nodes' => [['layer' => 'L2', 'role' => 'core', 'title' => 'LAN core', 'status' => 'healthy']]]
);
$unconfRemote = array_values(array_filter($unconfResp['stages'], static fn (array $s): bool => $s['key'] === 'remote'))[0];
ok(
    $filteredRemote['status'] === 'warning'
    && str_contains($filteredRemote['detail'], 'Destination filtered')
    && ! str_contains($filteredRemote['detail'], '100% loss')
    && $maxTtlRemote['status'] === 'degraded'
    && str_contains($maxTtlRemote['detail'], 'max TTL')
    && ! str_contains($maxTtlRemote['detail'], '100% loss')
    && $unconfRemote['status'] === 'warning'
    && str_contains($unconfRemote['detail'], 'Destination not confirmed')
    && ! str_contains($unconfRemote['detail'], '100% loss'),
    'v4.10.3 #2: preserves differentiated destination_filtered, incomplete_max_ttl, and unconfirmed states without asserting 100% loss'
);

// 3. Last observed hop must ONLY become destination evidence when its identity is confirmed
$unconfirmedLastHopResp = ResponsibilityDetector::evaluate(
    [
        'target' => '10.90.0.1',
        'summary' => [],
        'hops' => [
            ['hop' => 1, 'host' => 'lan-core', 'ip' => '10.10.0.1', 'is_timeout' => false, 'loss' => 0.0, 'avg' => 1.0],
            ['hop' => 2, 'host' => 'transit-rtr', 'ip' => '10.20.0.1', 'is_timeout' => false, 'loss' => 0.0, 'avg' => 3.0],
        ],
    ],
    ['nodes' => []]
);
$unconfLastRemote = array_values(array_filter($unconfirmedLastHopResp['stages'], static fn (array $s): bool => $s['key'] === 'remote'))[0];
$confirmedLastHopResp = ResponsibilityDetector::evaluate(
    [
        'target' => '10.90.0.1',
        'summary' => [],
        'hops' => [
            ['hop' => 1, 'host' => 'lan-core', 'ip' => '10.10.0.1', 'is_timeout' => false, 'loss' => 0.0, 'avg' => 1.0],
            ['hop' => 2, 'host' => '10.90.0.1', 'ip' => '10.90.0.1', 'is_timeout' => false, 'loss' => 0.0, 'avg' => 12.0],
        ],
    ],
    ['nodes' => []]
);
$confLastRemote = array_values(array_filter($confirmedLastHopResp['stages'], static fn (array $s): bool => $s['key'] === 'remote'))[0];
ok(
    $unconfLastRemote['status'] === 'unknown'
    && $confLastRemote['status'] === 'healthy',
    'v4.10.3 #3: ignores unconfirmed last-hop metrics for remote destination while accepting identity-confirmed destination hops'
);

// 4. Raw MTR hops must still be merged with provenance even when partial L2 nodes are present
$mergedPartialResp = ResponsibilityDetector::evaluate(
    [
        'target' => '10.90.0.1',
        'summary' => ['status' => 'degraded', 'end_to_end_loss' => 20.0, 'destination_reached' => true],
        'hops' => [
            ['hop' => 1, 'host' => 'fg-site-01', 'ip' => '10.10.0.254', 'is_timeout' => false, 'loss' => 20.0, 'forwarding_loss_pct' => 20.0, 'loss_classification' => 'loss_origin', 'avg' => 4.0],
            ['hop' => 2, 'host' => '10.90.0.1', 'ip' => '10.90.0.1', 'is_timeout' => false, 'loss' => 20.0, 'avg' => 25.0],
        ],
    ],
    [
        'partial_topology' => true,
        'nodes' => [
            ['layer' => 'L2', 'role' => 'access', 'title' => 'Access switch', 'status' => 'healthy'],
        ],
    ]
);
$mergedAccess = array_values(array_filter($mergedPartialResp['stages'], static fn (array $s): bool => $s['key'] === 'access'))[0];
$mergedFw = array_values(array_filter($mergedPartialResp['stages'], static fn (array $s): bool => $s['key'] === 'firewall'))[0];
ok(
    $mergedAccess['status'] === 'healthy'
    && in_array('l2_topology', $mergedAccess['evidence_sources'] ?? [], true)
    && $mergedFw['status'] === 'degraded'
    && in_array('mtr_hop', $mergedFw['evidence_sources'] ?? [], true)
    && $mergedPartialResp['recommended_team'] === 'Security / Firewall team',
    'v4.10.3 #4: merges raw MTR hop evidence with partial L2 topology while preserving per-stage evidence provenance'
);

echo "\nAll {$passed} unit assertions passed.\n";

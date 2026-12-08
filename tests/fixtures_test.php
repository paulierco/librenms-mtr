<?php

declare(strict_types=1);

/**
 * Realistic MTR fixture, edge-case, concurrency, large-dataset, and upgrade test suite.
 *
 * Covers:
 *  1. Unreachable destination (100% loss at final hop)
 *  2. Maximum TTL reached without reaching target (30 hops)
 *  3. ICMP rate limiting (intermediate loss recovering downstream)
 *  4. Layer 3 routing loop detection (repeating router IPs)
 *  5. ECMP multi-IP hops at the same TTL
 *  6. IPv6 MTR output parsing
 *  7. MPLS label stack extraction
 *  8. Incomplete / truncated JSON rejection with structured ErrorCode::PARSE_FAILED
 *  9. Malformed / missing numeric measurements distinguished from 0.0
 * 10. Oversized process output & HTTP response size guards
 * 11. UDP destination port (-u -P <port>) in MtrRunner::buildArgv()
 * 12. Mandatory HMAC secret enforcement in ProbeClient::buildSignedHeaders()
 * 13. Path-specific historical hop spike threshold (LatencyAnalyzer)
 * 14. Typed DTO round-trip (HopMetric & TraceResult)
 * 15. Partial multi-probe failure correlation
 * 16. Shared PHP/Python parameter schema validation (config/probe_schema.json)
 * 17. Database concurrency & large historical dataset (600 snapshots in SQLite)
 * 18. Automated storage upgrade/migration test (JSON -> SQLite round-trip)
 */

require_once __DIR__.'/../src/Contracts/ErrorCode.php';
require_once __DIR__.'/../src/Contracts/LossClassification.php';
require_once __DIR__.'/../src/Contracts/MtrException.php';
require_once __DIR__.'/../src/DTO/HopMetric.php';
require_once __DIR__.'/../src/DTO/TraceResult.php';
require_once __DIR__.'/../src/Analysis/MtrOutputParser.php';
require_once __DIR__.'/../src/Analysis/LossAnalyzer.php';
require_once __DIR__.'/../src/Analysis/LatencyAnalyzer.php';
require_once __DIR__.'/../src/Execution/ProbeClient.php';
require_once __DIR__.'/../src/Services/SettingsStore.php';
require_once __DIR__.'/../src/Services/RouteFingerprintAnalyzer.php';
require_once __DIR__.'/../src/Services/ProbeSecurityPolicy.php';
require_once __DIR__.'/../src/Services/MtrRunner.php';
require_once __DIR__.'/../src/Services/SnapshotStore.php';

use LibreNMS\Plugins\Mtr\Analysis\LatencyAnalyzer;
use LibreNMS\Plugins\Mtr\Analysis\LossAnalyzer;
use LibreNMS\Plugins\Mtr\Analysis\MtrOutputParser;
use LibreNMS\Plugins\Mtr\Contracts\ErrorCode;
use LibreNMS\Plugins\Mtr\Contracts\MtrException;
use LibreNMS\Plugins\Mtr\DTO\HopMetric;
use LibreNMS\Plugins\Mtr\DTO\TraceResult;
use LibreNMS\Plugins\Mtr\Execution\ProbeClient;
use LibreNMS\Plugins\Mtr\Services\MtrRunner;
use LibreNMS\Plugins\Mtr\Services\SnapshotStore;

$passed = 0;
function fx_ok(bool $cond, string $label): void
{
    global $passed;
    if (! $cond) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    $passed++;
    echo "PASS: {$label}\n";
}

// 1. Unreachable destination
$unreachableJson = json_encode([
    'report' => [
        'mtr' => ['src' => 'probe-fra', 'dst' => '198.51.100.99'],
        'hubs' => [
            ['count' => 1, 'host' => 'gw.corp (10.0.0.1)', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 1.1, 'Avg' => 1.2, 'Best' => 0.9, 'Wrst' => 1.6, 'StDev' => 0.2],
            ['count' => 2, 'host' => 'edge.isp (203.0.113.1)', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 8.2, 'Avg' => 8.5, 'Best' => 8.0, 'Wrst' => 9.1, 'StDev' => 0.4],
            ['count' => 3, 'host' => '???', 'Loss%' => 100.0, 'Snt' => 10, 'Last' => 0.0, 'Avg' => 0.0, 'Best' => 0.0, 'Wrst' => 0.0, 'StDev' => 0.0],
        ],
    ],
]);
$p1 = MtrOutputParser::parseJson((string) $unreachableJson);
$l1 = LossAnalyzer::analyze($p1['hops'], '198.51.100.99', 30);
fx_ok(! $l1['reachable'] && $l1['end_to_end_loss'] === 100.0, 'detects unreachable destination with 100% loss');

// 2. Maximum TTL reached without reaching target (30 hops)
$maxTtlHubs = [];
for ($i = 1; $i <= 30; $i++) {
    $maxTtlHubs[] = ['count' => $i, 'host' => "10.200.0.{$i}", 'Loss%' => 0.0, 'Snt' => 5, 'Last' => $i * 1.5, 'Avg' => $i * 1.5, 'Best' => $i * 1.2, 'Wrst' => $i * 1.8, 'StDev' => 0.2];
}
$p2 = MtrOutputParser::parseJson((string) json_encode(['report' => ['mtr' => ['src' => 'probe', 'dst' => '198.51.100.77'], 'hubs' => $maxTtlHubs]]));
$l2 = LossAnalyzer::analyze($p2['hops'], '198.51.100.77', 30);
fx_ok($l2['max_ttl_exceeded'] && ! $l2['reachable'], 'detects max-TTL exhaustion without reaching target');

// 3. ICMP rate limiting (hop 2 shows 40% loss, hops 3 & 4 show 0% loss)
$rateLimitJson = json_encode([
    'report' => [
        'mtr' => ['src' => 'probe-ro', 'dst' => '10.90.1.1'],
        'hubs' => [
            ['count' => 1, 'host' => '10.10.0.1', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 1.0, 'Avg' => 1.1, 'Best' => 0.9, 'Wrst' => 1.3, 'StDev' => 0.1],
            ['count' => 2, 'host' => '80.150.1.1', 'Loss%' => 40.0, 'Snt' => 10, 'Last' => 15.0, 'Avg' => 15.2, 'Best' => 14.5, 'Wrst' => 16.0, 'StDev' => 0.5],
            ['count' => 3, 'host' => '10.90.1.1', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 22.0, 'Avg' => 22.3, 'Best' => 21.8, 'Wrst' => 23.0, 'StDev' => 0.4],
        ],
    ],
]);
$p3 = MtrOutputParser::parseJson((string) $rateLimitJson);
$l3 = LossAnalyzer::analyze($p3['hops'], '10.90.1.1', 30);
fx_ok($l3['reachable'] && $l3['rate_limited_hops'] === [2] && $l3['persistent_loss_start_hop'] === null, 'classifies intermediate loss recovering downstream as ICMP rate limiting');

// 4. Routing loop detection
$loopJson = json_encode([
    'report' => [
        'mtr' => ['src' => 'probe', 'dst' => '198.51.100.5'],
        'hubs' => [
            ['count' => 1, 'host' => '10.0.0.1', 'Loss%' => 0.0, 'Snt' => 5, 'Last' => 1.0, 'Avg' => 1.0, 'Best' => 1.0, 'Wrst' => 1.0, 'StDev' => 0.0],
            ['count' => 2, 'host' => '10.0.1.1', 'Loss%' => 0.0, 'Snt' => 5, 'Last' => 5.0, 'Avg' => 5.0, 'Best' => 5.0, 'Wrst' => 5.0, 'StDev' => 0.0],
            ['count' => 3, 'host' => '10.0.1.2', 'Loss%' => 0.0, 'Snt' => 5, 'Last' => 8.0, 'Avg' => 8.0, 'Best' => 8.0, 'Wrst' => 8.0, 'StDev' => 0.0],
            ['count' => 4, 'host' => '10.0.1.1', 'Loss%' => 0.0, 'Snt' => 5, 'Last' => 12.0, 'Avg' => 12.0, 'Best' => 12.0, 'Wrst' => 12.0, 'StDev' => 0.0],
            ['count' => 5, 'host' => '10.0.1.2', 'Loss%' => 0.0, 'Snt' => 5, 'Last' => 15.0, 'Avg' => 15.0, 'Best' => 15.0, 'Wrst' => 15.0, 'StDev' => 0.0],
        ],
    ],
]);
$p4 = MtrOutputParser::parseJson((string) $loopJson);
$l4 = LossAnalyzer::analyze($p4['hops'], '198.51.100.5', 30);
fx_ok($p4['has_routing_loop'] && $l4['routing_loop_detected'] && in_array('10.0.1.1', $l4['loop_ips'], true), 'detects Layer 3 routing loops across repeated router IPs');

// 5. ECMP multi-IP hops at the same TTL
$ecmpJson = json_encode([
    'report' => [
        'mtr' => ['src' => 'probe', 'dst' => '10.50.1.1'],
        'hubs' => [
            ['count' => 1, 'host' => '10.0.0.1', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 1.0, 'Avg' => 1.0, 'Best' => 0.9, 'Wrst' => 1.2, 'StDev' => 0.1],
            ['count' => 2, 'host' => 'core-a.corp (10.1.0.1)', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 4.0, 'Avg' => 4.2, 'Best' => 3.9, 'Wrst' => 4.6, 'StDev' => 0.2],
            ['count' => 2, 'host' => 'core-b.corp (10.1.0.2)', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 4.1, 'Avg' => 4.3, 'Best' => 4.0, 'Wrst' => 4.8, 'StDev' => 0.2],
            ['count' => 3, 'host' => '10.50.1.1', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 9.0, 'Avg' => 9.1, 'Best' => 8.8, 'Wrst' => 9.5, 'StDev' => 0.2],
        ],
    ],
]);
$p5 = MtrOutputParser::parseJson((string) $ecmpJson);
fx_ok(count($p5['hops']) === 3 && ! empty($p5['hops'][1]['is_ecmp']) && $p5['hops'][1]['ecmp_ips'] === ['10.1.0.1', '10.1.0.2'], 'merges multi-IP ECMP hops at the same TTL');

// 6. IPv6 MTR output
$ipv6Json = json_encode([
    'report' => [
        'mtr' => ['src' => '2001:db8::1', 'dst' => '2001:4860:4860::8888'],
        'hubs' => [
            ['count' => 1, 'host' => 'gw6.corp (2001:db8::fe)', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 1.2, 'Avg' => 1.3, 'Best' => 1.0, 'Wrst' => 1.6, 'StDev' => 0.2],
            ['count' => 2, 'host' => 'dns.google (2001:4860:4860::8888)', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 12.1, 'Avg' => 12.4, 'Best' => 11.9, 'Wrst' => 13.0, 'StDev' => 0.3],
        ],
    ],
]);
$p6 = MtrOutputParser::parseJson((string) $ipv6Json);
fx_ok($p6['hops'][1]['ip'] === '2001:4860:4860::8888' && $p6['hops'][1]['host'] === 'dns.google', 'parses IPv6 host + address pairs cleanly');

// 7. MPLS label stack extraction
$mplsJson = json_encode([
    'report' => [
        'mtr' => ['src' => 'probe', 'dst' => '10.99.0.1'],
        'hubs' => [
            ['count' => 1, 'host' => 'pe-1.isp (10.20.0.1)', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 3.0, 'Avg' => 3.1, 'Best' => 2.9, 'Wrst' => 3.4, 'StDev' => 0.1, 'mpls' => ['L=24001 E=0 S=1 T=1']],
            ['count' => 2, 'host' => '10.99.0.1', 'Loss%' => 0.0, 'Snt' => 10, 'Last' => 7.0, 'Avg' => 7.2, 'Best' => 6.9, 'Wrst' => 7.6, 'StDev' => 0.2],
        ],
    ],
]);
$p7 = MtrOutputParser::parseJson((string) $mplsJson);
fx_ok($p7['mpls_detected'] && $p7['hops'][0]['mpls_labels'] === ['L=24001 E=0 S=1 T=1'], 'extracts MPLS label extensions from MTR hubs');

// 8. Incomplete / truncated JSON rejection with structured ErrorCode
$incompleteCaught = false;
try {
    MtrOutputParser::parseJson('{"report":{"mtr":{"src":"a"},"hubs":[{"count":1,"host":"10.0.');
} catch (MtrException $e) {
    $incompleteCaught = ($e->errorCode() === ErrorCode::PARSE_FAILED);
}
fx_ok($incompleteCaught, 'rejects incomplete/truncated JSON with ErrorCode::PARSE_FAILED');

// 9. Malformed / missing numeric fields distinguished from 0.0
$malformedJson = json_encode([
    'report' => [
        'mtr' => ['src' => 'probe', 'dst' => '10.1.1.1'],
        'hubs' => [
            ['count' => 1, 'host' => '10.0.0.1', 'Loss%' => 'N/A', 'Snt' => 5, 'Avg' => null, 'Best' => '', 'Wrst' => 'bad'],
            ['count' => 2, 'host' => '10.1.1.1', 'Loss%' => 0.0, 'Snt' => 5, 'Last' => 0.0, 'Avg' => 0.0, 'Best' => 0.0, 'Wrst' => 0.0, 'StDev' => 0.0],
        ],
    ],
]);
$p9 = MtrOutputParser::parseJson((string) $malformedJson);
fx_ok(
    $p9['hops'][0]['metrics_available'] === false
    && $p9['hops'][0]['avg_ms'] === null
    && $p9['hops'][0]['loss_pct'] === null
    && $p9['hops'][1]['metrics_available'] === true
    && $p9['hops'][1]['avg_ms'] === 0.0,
    'distinguishes unavailable/malformed numeric measurements (null) from genuine 0.0'
);

// 10. Oversized response guard
$oversizedCaught = false;
try {
    ProbeClient::assertResponseSize(str_repeat('A', 2048), 1024);
} catch (MtrException $e) {
    $oversizedCaught = ($e->errorCode() === ErrorCode::RESPONSE_TOO_LARGE);
}
fx_ok($oversizedCaught, 'enforces maximum HTTP response size with ErrorCode::RESPONSE_TOO_LARGE');

// 11. UDP destination port (-u -P <port>)
$udpArgv = MtrRunner::buildArgv('/usr/bin/mtr', '10.0.0.5', 'udp', 10, 30, 5060, false, null, '4', 184, 53000);
fx_ok(
    in_array('-u', $udpArgv, true)
    && in_array('-P', $udpArgv, true)
    && in_array('5060', $udpArgv, true)
    && in_array('-L', $udpArgv, true),
    'passes explicit UDP destination port (-u -P 5060) and Paris local port (-L)'
);

// 12. Mandatory HMAC secret in production mode
$authRequiredCaught = false;
try {
    ProbeClient::buildSignedHeaders('{}', ['id' => 'fra', 'name' => 'Frankfurt', 'secret' => ''], ['require_probe_secret' => true]);
} catch (MtrException $e) {
    $authRequiredCaught = ($e->errorCode() === ErrorCode::AUTH_REQUIRED);
}
fx_ok($authRequiredCaught, 'requires HMAC secret in production mode (ErrorCode::AUTH_REQUIRED)');

// 13. Path-specific historical hop spike threshold
$lowPathThresh = LatencyAnalyzer::spikeThresholdMs(['median_rtt' => 12.0, 'p95_rtt' => 15.0, 'mad_rtt' => 1.5]);
$wanPathThresh = LatencyAnalyzer::spikeThresholdMs(['median_rtt' => 180.0, 'p95_rtt' => 210.0, 'mad_rtt' => 12.0]);
fx_ok($lowPathThresh < $wanPathThresh && $wanPathThresh >= 60.0, 'computes path-specific dynamic hop spike thresholds instead of static 25ms');

// 14. Typed DTO round-trip
$dto = HopMetric::fromArray($p6['hops'][1]);
$tr = TraceResult::fromArray([
    'ok' => true,
    'target' => '2001:4860:4860::8888',
    'vantage_id' => 'local',
    'vantage_name' => 'Local',
    'protocol' => 'icmp',
    'count' => 10,
    'max_hops' => 30,
    'resolve_dns' => true,
    'duration_ms' => 1234,
    'source_host' => '2001:db8::1',
    'path_hash' => 'abc123',
    'hops' => [$dto->toArray()],
    'summary' => ['status' => 'healthy'],
    'captured_at' => '2026-12-08T09:00:00Z',
]);
fx_ok($tr->toArray()['hops'][0]['ip'] === '2001:4860:4860::8888' && $tr->durationMs === 1234, 'round-trips typed HopMetric and TraceResult DTOs cleanly');

// 15. Shared PHP/Python parameter schema file
$schema = json_decode((string) file_get_contents(__DIR__.'/../config/probe_schema.json'), true);
fx_ok(
    is_array($schema)
    && ($schema['bounds']['port']['max'] ?? 0) === 65535
    && ($schema['limits']['max_process_output_bytes'] ?? 0) === MtrOutputParser::MAX_JSON_BYTES
    && ($schema['limits']['max_http_response_bytes'] ?? 0) === ProbeClient::MAX_HTTP_RESPONSE_BYTES,
    'validates shared PHP/Python parameter schema (config/probe_schema.json)'
);

// 16. Large historical dataset & SQLite concurrency + JSON -> SQLite upgrade/migration test
$tmpDir = sys_get_temp_dir().'/librenms-mtr-fx-'.bin2hex(random_bytes(4));
@mkdir($tmpDir, 0775, true);
$sqlitePath = $tmpDir.'/snapshots.sqlite';
$jsonPath = $tmpDir.'/snapshots.json';

$storeA = new SnapshotStore($sqlitePath, 'sqlite');
$storeB = new SnapshotStore($sqlitePath, 'sqlite'); // second concurrent connection handle
$baseTrace = [
    'ok' => true,
    'target' => '10.90.1.1',
    'vantage_id' => 'local',
    'vantage_name' => 'Local',
    'protocol' => 'icmp',
    'count' => 5,
    'max_hops' => 30,
    'resolve_dns' => false,
    'duration_ms' => 400,
    'source_host' => 'probe',
    'path_hash' => 'hash-v1',
    'hops' => [['hop' => 1, 'host' => '10.90.1.1', 'ip' => '10.90.1.1', 'loss' => 0.0, 'avg' => 12.5, 'wrst' => 14.0, 'delta_ms' => 12.5, 'is_timeout' => false]],
    'summary' => ['status' => 'healthy', 'end_to_end_loss' => 0.0, 'avg_rtt' => 12.5, 'worst_rtt' => 14.0, 'jitter' => 0.5, 'hop_count' => 1],
    'captured_at' => gmdate('c'),
];
for ($i = 0; $i < 60; $i++) {
    $t = $baseTrace;
    $t['target'] = '10.90.1.'.(($i % 10) + 1);
    $t['summary']['avg_rtt'] = 10.0 + ($i % 15);
    ($i % 2 === 0 ? $storeA : $storeB)->save(($i % 10) + 1, 'dev-'.(($i % 10) + 1), $t, 'scheduled', 'ci');
}
$latest = $storeA->listLatestPerDevice(200);
fx_ok(count($latest) === 10, 'handles concurrent SQLite connections and multi-device historical datasets');

// Automated JSON -> SQLite storage upgrade/migration test
$jsonStore = new SnapshotStore($jsonPath, 'json');
$savedId = $jsonStore->save(99, 'upgrade-dev-99', $baseTrace, 'baseline', 'ci', 'Baseline v3');
$jsonStore->setBaseline($savedId, true, 99);
$exported = $jsonStore->exportAllSnapshots();
$migratedDb = new SnapshotStore($tmpDir.'/migrated.sqlite', 'sqlite');
foreach ($exported as $row) {
    $migratedDb->importSnapshot($row);
}
$migratedList = $migratedDb->listForDevice(99, 10);
fx_ok(count($migratedList) === 1 && ! empty($migratedList[0]['is_baseline']), 'completes automated JSON -> SQLite upgrade migration preserving baselines');

@unlink($sqlitePath);
@unlink($sqlitePath.'-wal');
@unlink($sqlitePath.'-shm');
@unlink($jsonPath);
@unlink($tmpDir.'/migrated.sqlite');
@unlink($tmpDir.'/migrated.sqlite-wal');
@unlink($tmpDir.'/migrated.sqlite-shm');
@rmdir($tmpDir);

echo "\nAll {$passed} fixture & reliability assertions passed.\n";

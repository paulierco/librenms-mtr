<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use App\Models\Device;
use App\Models\Eventlog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use LibreNMS\Enum\Severity;
use RuntimeException;
use Throwable;

/**
 * Orchestrates MTR execution, LibreNMS hop enrichment, BGP quick-targets,
 * per-user rate limiting, Eventlog auditing, and SnapshotStore persistence.
 */
final class MtrDataService
{
    public function __construct(
        private readonly MtrRunner $runner = new MtrRunner(),
        private readonly HopEnricher $enricher = new HopEnricher(),
        private readonly SnapshotStore $snapshots = new SnapshotStore(),
    ) {}

    /**
     * Build the initial Blade payload for the device MTR tab.
     *
     * @return array<string, mixed>
     */
    public function deviceTabPayload(Device $device, Request $request): array
    {
        $settings = SettingsStore::all();
        $defaultTarget = $this->resolveDeviceTarget($device);
        $quickTargets = $this->quickTargetsForDevice($device, $defaultTarget);
        $vantages = $this->availableVantages($settings, $request->user());
        $defaultVantage = $this->resolveDefaultVantageForDevice($device, $settings);
        $pinnedVantages = SettingsStore::getDeviceVantages((int) $device->device_id);
        $snapshots = $this->snapshots->listForDevice((int) $device->device_id, 50);
        $vantageSummaries = $this->snapshots->listLatestByVantageForDevice((int) $device->device_id);

        $latestSnapshot = null;
        if ($snapshots !== []) {
            $latestSnapshot = $this->snapshots->find((int) $snapshots[0]['id']);
            if ($latestSnapshot !== null && is_array($latestSnapshot['payload'] ?? null) && empty($latestSnapshot['payload']['text_summary'])) {
                $latestSnapshot['payload']['text_summary'] = MtrRunner::formatWorkNote(
                    $latestSnapshot['payload'],
                    (string) ($latestSnapshot['alert_rule'] ?? '')
                );
            }
        }

        return [
            'device' => $device,
            'defaultTarget' => $defaultTarget,
            'defaultVantage' => $defaultVantage,
            'pinnedVantages' => $pinnedVantages,
            'vantageSummaries' => $vantageSummaries,
            'devicePollerGroup' => isset($device->poller_group) ? (int) $device->poller_group : 0,
            'quickTargets' => $quickTargets,
            'vantages' => $vantages,
            'snapshots' => $snapshots,
            'latestSnapshot' => $latestSnapshot,
            'defaultProtocol' => (string) $settings['default_protocol'],
            'defaultCount' => (int) $settings['default_count'],
            'defaultTcpPort' => (int) $settings['default_tcp_port'],
            'allowCustomTargets' => (bool) $settings['allow_custom_targets'],
            'testProfiles' => array_values(array_filter((array) ($settings['test_profiles'] ?? []), static fn (mixed $p): bool => is_array($p) && ! empty($p['enabled']))),
            'binaryCheck' => $this->runner->testLocalBinary((string) $settings['mtr_binary']),
        ];
    }

    /**
     * Execute an enriched MTR trace for a LibreNMS device and optionally persist it.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function runForDevice(
        Device $device,
        ?string $target,
        array $options,
        string $triggeredBy,
        string $triggerType = 'manual',
        ?string $alertRule = null,
        bool $saveSnapshot = true
    ): array {
        $resolvedTarget = trim((string) ($target ?? ''));
        if ($resolvedTarget === '') {
            $resolvedTarget = $this->resolveDeviceTarget($device);
        }
        $thresholds = SettingsStore::resolveThresholds((int) $device->device_id, $resolvedTarget);
        $vantageId = (string) ($options['vantage'] ?? 'local');
        $profile = [
            'protocol' => $options['protocol'] ?? SettingsStore::get('default_protocol', 'icmp'),
            'port' => $options['port'] ?? SettingsStore::get('default_tcp_port', 443),
            'ip_version' => $options['ip_version'] ?? 'auto',
            'tos' => $options['tos'] ?? 0,
            'packet_size' => $options['packet_size'] ?? null,
        ];
        $histBaseline = $this->snapshots->historicalBaselineStats((int) $device->device_id, $resolvedTarget, $vantageId, 30, $profile);
        $options = array_merge($thresholds, ['historical_baseline' => $histBaseline, 'user' => $triggeredBy], $options);

        try {
            $trace = $this->runner->run($resolvedTarget, $options);
        } catch (RuntimeException $e) {
            ProbeSecurityPolicy::recordAudit([
                'user' => $triggeredBy,
                'target' => $resolvedTarget,
                'vantage_id' => $vantageId,
                'protocol' => (string) ($options['protocol'] ?? 'icmp'),
                'count' => (int) ($options['count'] ?? 10),
                'outcome' => 'error',
                'reason' => $e->getMessage(),
            ]);
            throw $e;
        }
        $enriched = $this->enricher->enrich($trace['hops']);
        $trace['hops'] = $enriched['hops'];
        $trace['internal_count'] = $enriched['internal_count'];
        $trace['isp_count'] = $enriched['isp_count'];
        $trace['adaptive_baseline'] = AdaptiveBaselineEngine::detectAnomalies($trace, $histBaseline);

        ProbeSecurityPolicy::recordAudit([
            'user' => $triggeredBy,
            'target' => (string) ($trace['target'] ?? $resolvedTarget),
            'vantage_id' => (string) ($trace['vantage_id'] ?? $vantageId),
            'protocol' => (string) ($trace['protocol'] ?? 'icmp'),
            'count' => (int) ($trace['count'] ?? 10),
            'outcome' => 'ok',
            'duration_ms' => (int) ($trace['duration_ms'] ?? 0),
        ]);

        $inMaint = SettingsStore::isDeviceInMaintenance((int) $device->device_id);
        $trace['in_maintenance'] = $inMaint;
        $effectiveTrigger = ($inMaint && $triggerType === 'scheduled') ? 'maintenance' : $triggerType;

        if ($saveSnapshot) {
            $trace = $this->preserveIncidentTelemetry($trace, $device, $effectiveTrigger, $options);
        }

        $snapshotId = null;
        if ($saveSnapshot) {
            $snapshotId = $this->snapshots->save(
                (int) $device->device_id,
                (string) $device->hostname,
                $trace,
                $effectiveTrigger,
                $triggeredBy,
                $alertRule,
                isset($options['note']) ? (string) $options['note'] : null
            );
        }

        if ($saveSnapshot) {
            $summary = $trace['summary'];
            $this->logEvent(
                $device,
                sprintf(
                    '[MTR:%s] %s trace to %s via %s (%s): %.1f%% loss, %.1f ms avg (%d hops)',
                    $triggeredBy,
                    strtoupper($triggerType),
                    $trace['target'],
                    $trace['vantage_id'],
                    strtoupper((string) $trace['protocol']),
                    (float) ($summary['end_to_end_loss'] ?? 0.0),
                    (float) ($summary['avg_rtt'] ?? 0.0),
                    (int) ($summary['hop_count'] ?? 0)
                )
            );
        }

        $trace['snapshot_id'] = $snapshotId;
        $trace['text_summary'] = MtrRunner::formatWorkNote($trace, $alertRule ?? '');

        return $trace;
    }

    /**
     * Execute enriched MTR traces from multiple vantages in parallel for a single device.
     *
     * @param array<int, string> $vantageIds
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function runMultiForDevice(
        Device $device,
        ?string $target,
        array $vantageIds,
        array $options,
        string $triggeredBy,
        string $triggerType = 'manual',
        ?string $alertRule = null,
        bool $saveSnapshot = true
    ): array {
        $resolvedTarget = trim((string) ($target ?? ''));
        if ($resolvedTarget === '') {
            $resolvedTarget = $this->resolveDeviceTarget($device);
        }

        $rawResults = $this->runner->runMulti($resolvedTarget, $vantageIds, array_merge(['user' => $triggeredBy], $options));
        $finalResults = [];
        $okCount = 0;

        foreach ($rawResults as $trace) {
            if (empty($trace['ok'])) {
                $finalResults[] = $trace;
                continue;
            }
            $enriched = $this->enricher->enrich((array) ($trace['hops'] ?? []));
            $trace['hops'] = $enriched['hops'];
            $trace['internal_count'] = $enriched['internal_count'];
            $trace['isp_count'] = $enriched['isp_count'];

            $inMaint = SettingsStore::isDeviceInMaintenance((int) $device->device_id);
            $trace['in_maintenance'] = $inMaint;
            $effectiveTrigger = ($inMaint && $triggerType === 'scheduled') ? 'maintenance' : $triggerType;

            if ($saveSnapshot) {
                $trace = $this->preserveIncidentTelemetry($trace, $device, $effectiveTrigger, $options);
            }

            $snapshotId = null;
            if ($saveSnapshot) {
                $snapshotId = $this->snapshots->save(
                    (int) $device->device_id,
                    (string) $device->hostname,
                    $trace,
                    $effectiveTrigger,
                    $triggeredBy,
                    $alertRule,
                    isset($options['note']) ? (string) $options['note'] : null
                );
            }
            $trace['snapshot_id'] = $snapshotId;
            $trace['text_summary'] = MtrRunner::formatWorkNote($trace, $alertRule ?? '');
            $finalResults[] = $trace;
            $okCount++;
        }

        $this->logEvent(
            $device,
            sprintf(
                '[MTR:%s] Multi-vantage %s trace to %s from %d location(s) (%d succeeded)',
                $triggeredBy,
                strtoupper($triggerType),
                $resolvedTarget,
                count($rawResults),
                $okCount
            )
        );

        return [
            'ok' => $okCount > 0,
            'multi' => true,
            'target' => $resolvedTarget,
            'results' => $finalResults,
            'vantage_summaries' => $this->snapshots->listLatestByVantageForDevice((int) $device->device_id),
        ];
    }

    /**
     * Return all enabled vantage IDs (local + enabled remote pollers).
     *
     * @param array<string, mixed>|null $settings
     * @return array<int, string>
     */
    public function allEnabledVantageIds(?array $settings = null, ?object $user = null): array
    {
        return array_map(
            static fn (array $v): string => (string) $v['id'],
            $this->availableVantages($settings, $user)
        );
    }

    /**
     * Assert that the user is authorized to invoke the given vantage ID.
     *
     * @param array<string, mixed>|null $settings
     */
    public function assertVantageAccess(?object $user, string $vantageId, ?array $settings = null): void
    {
        $vid = trim($vantageId);
        if ($vid === '' || $vid === 'local' || $vid === '__all__') {
            return;
        }
        $cfg = $settings ?? SettingsStore::all();
        foreach ((array) ($cfg['vantages'] ?? []) as $v) {
            if (is_array($v) && ($v['id'] ?? '') === $vid) {
                if (! ProbeSecurityPolicy::canUserAccessVantage($user, $v)) {
                    ProbeSecurityPolicy::recordAudit([
                        'user' => (string) ($user?->username ?? 'anonymous'),
                        'vantage_id' => $vid,
                        'segment' => (string) ($v['segment'] ?? 'general'),
                        'outcome' => 'denied_rbac',
                        'reason' => "User not authorized for probe '{$v['name']}'",
                    ]);
                    throw new RuntimeException("You are not authorized to run MTR from probe '{$v['name']}'.");
                }

                return;
            }
        }
    }

    /**
     * Execute an ad-hoc enriched MTR trace from the fleet overview page.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function runAdHoc(string $target, array $options, string $triggeredBy, bool $saveSnapshot = true, ?string $label = null, string $triggerType = 'manual'): array
    {
        $thresholds = SettingsStore::resolveThresholds(null, $target);
        $vantageId = (string) ($options['vantage'] ?? 'local');
        $profile = [
            'protocol' => $options['protocol'] ?? SettingsStore::get('default_protocol', 'icmp'),
            'port' => $options['port'] ?? SettingsStore::get('default_tcp_port', 443),
            'ip_version' => $options['ip_version'] ?? 'auto',
            'tos' => $options['tos'] ?? 0,
            'packet_size' => $options['packet_size'] ?? null,
        ];
        $histBaseline = $this->snapshots->historicalBaselineStats(null, $target, $vantageId, 30, $profile);
        $options = array_merge($thresholds, ['historical_baseline' => $histBaseline, 'user' => $triggeredBy], $options);
        try {
            $trace = $this->runner->run($target, $options);
        } catch (RuntimeException $e) {
            ProbeSecurityPolicy::recordAudit([
                'user' => $triggeredBy,
                'target' => $target,
                'vantage_id' => $vantageId,
                'protocol' => (string) ($options['protocol'] ?? 'icmp'),
                'count' => (int) ($options['count'] ?? 10),
                'outcome' => 'error',
                'reason' => $e->getMessage(),
            ]);
            throw $e;
        }
        $enriched = $this->enricher->enrich($trace['hops']);
        $trace['hops'] = $enriched['hops'];
        $trace['internal_count'] = $enriched['internal_count'];
        $trace['isp_count'] = $enriched['isp_count'];
        $trace['adaptive_baseline'] = AdaptiveBaselineEngine::detectAnomalies($trace, $histBaseline);

        ProbeSecurityPolicy::recordAudit([
            'user' => $triggeredBy,
            'target' => (string) ($trace['target'] ?? $target),
            'vantage_id' => (string) ($trace['vantage_id'] ?? $vantageId),
            'protocol' => (string) ($trace['protocol'] ?? 'icmp'),
            'count' => (int) ($trace['count'] ?? 10),
            'outcome' => 'ok',
            'duration_ms' => (int) ($trace['duration_ms'] ?? 0),
        ]);

        $snapshotId = null;
        if ($saveSnapshot) {
            $snapshotId = $this->snapshots->save(
                null,
                ($label !== null && trim($label) !== '') ? trim($label) : $trace['target'],
                $trace,
                $triggerType,
                $triggeredBy,
                null,
                isset($options['note']) ? (string) $options['note'] : null
            );
        }

        $trace['snapshot_id'] = $snapshotId;
        $trace['text_summary'] = MtrRunner::formatWorkNote($trace);

        return $trace;
    }

    /**
     * Execute an external / ad-hoc target from multiple vantages in parallel.
     *
     * @param array<int, string> $vantageIds
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function runMultiAdHoc(string $target, array $vantageIds, array $options, string $triggeredBy, bool $saveSnapshot = true, ?string $label = null, string $triggerType = 'manual'): array
    {
        $thresholds = SettingsStore::resolveThresholds(null, $target);
        $options = array_merge($thresholds, ['user' => $triggeredBy], $options);
        $rawResults = $this->runner->runMulti($target, $vantageIds, $options);
        $final = [];
        $okCount = 0;

        foreach ($rawResults as $trace) {
            if (empty($trace['ok'])) {
                $final[] = $trace;
                continue;
            }
            $enriched = $this->enricher->enrich((array) ($trace['hops'] ?? []));
            $trace['hops'] = $enriched['hops'];
            $trace['internal_count'] = $enriched['internal_count'];
            $trace['isp_count'] = $enriched['isp_count'];

            $snapshotId = null;
            if ($saveSnapshot) {
                $snapshotId = $this->snapshots->save(
                    null,
                    ($label !== null && trim($label) !== '') ? trim($label) : (string) $trace['target'],
                    $trace,
                    $triggerType,
                    $triggeredBy,
                    null,
                    isset($options['note']) ? (string) $options['note'] : null
                );
            }
            $trace['snapshot_id'] = $snapshotId;
            $trace['text_summary'] = MtrRunner::formatWorkNote($trace);
            $final[] = $trace;
            $okCount++;
        }

        return [
            'ok' => $okCount > 0,
            'multi' => true,
            'target' => $target,
            'results' => $final,
            'vantage_summaries' => $this->snapshots->listLatestByVantageForTarget($target),
        ];
    }

    /**
     * Match a device's LibreNMS `poller_group` to a configured remote vantage (or fall back to `local`).
     *
     * @param array<string, mixed>|null $settings
     */
    public function resolveDefaultVantageForDevice(Device $device, ?array $settings = null): string
    {
        $group = isset($device->poller_group) && is_numeric($device->poller_group)
            ? (int) $device->poller_group
            : null;

        return self::matchVantageForPollerGroup($group, (array) (($settings ?? SettingsStore::all())['vantages'] ?? []));
    }

    /**
     * Pure helper to match a poller_group integer to an enabled vantage ID.
     *
     * @param array<int, array<string, mixed>> $vantages
     */
    public static function matchVantageForPollerGroup(?int $pollerGroup, array $vantages): string
    {
        if ($pollerGroup === null) {
            return 'local';
        }
        foreach ($vantages as $v) {
            if (is_array($v)
                && ! empty($v['enabled'])
                && array_key_exists('poller_group', $v)
                && $v['poller_group'] !== null
                && (int) $v['poller_group'] === $pollerGroup) {
                return (string) $v['id'];
            }
        }

        return 'local';
    }

    /**
     * Enforce multi-dimensional rate limits (per-user, per-probe, per-target, and global).
     */
    public function assertRateLimit(string $userKey, bool $isLiveTick = false, string $vantageId = 'local', string $target = ''): void
    {
        try {
            ProbeSecurityPolicy::assertRateLimits($userKey, $vantageId, $target, $isLiveTick);
        } catch (RuntimeException $e) {
            ProbeSecurityPolicy::recordAudit([
                'user' => $userKey,
                'target' => $target,
                'vantage_id' => $vantageId,
                'outcome' => 'rate_limited',
                'reason' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Available vantage points (Local Poller + enabled remote probes authorized for the user).
     *
     * @param array<string, mixed>|null $settings
     * @return array<int, array<string, mixed>>
     */
    public function availableVantages(?array $settings = null, ?object $user = null): array
    {
        $cfg = $settings ?? SettingsStore::all();
        $list = [[
            'id' => 'local',
            'name' => 'Local Poller ('.(gethostname() ?: 'localhost').')',
            'segment' => 'general',
            'is_local' => true,
        ]];

        foreach ((array) ($cfg['vantages'] ?? []) as $v) {
            if (! is_array($v) || empty($v['enabled'])) {
                continue;
            }
            if ($user !== null && ! ProbeSecurityPolicy::canUserAccessVantage($user, $v)) {
                continue;
            }
            $pg = $v['poller_group'] ?? null;
            $seg = (string) ($v['segment'] ?? 'general');
            $segLabel = $seg !== 'general' && isset(ProbeSecurityPolicy::SEGMENTS[$seg])
                ? ' ['.ProbeSecurityPolicy::SEGMENTS[$seg].']'
                : '';
            $list[] = [
                'id' => (string) $v['id'],
                'name' => (string) $v['name'].$segLabel.($pg !== null ? " [Poller Group {$pg}]" : ''),
                'poller_group' => $pg,
                'segment' => $seg,
                'is_local' => false,
            ];
        }

        return $list;
    }

    /**
     * Build the list of Poller Mesh nodes with each poller's probeable IP/hostname.
     *
     * @param array<string, mixed>|null $settings
     * @return array<int, array{id: string, name: string, host: string, is_local: bool}>
     */
    public function meshNodes(?array $settings = null): array
    {
        $cfg = $settings ?? SettingsStore::all();
        $localHost = gethostname() ?: 'localhost';
        $localIp = gethostbyname($localHost);
        $localTarget = ($localIp !== $localHost && filter_var($localIp, FILTER_VALIDATE_IP) !== false && ! str_starts_with($localIp, '127.'))
            ? $localIp
            : $localHost;

        $nodes = [[
            'id' => 'local',
            'name' => 'Local Poller ('.$localHost.')',
            'host' => $localTarget,
            'is_local' => true,
        ]];

        foreach ((array) ($cfg['vantages'] ?? []) as $v) {
            if (! is_array($v) || empty($v['enabled'])) {
                continue;
            }
            $host = (string) (parse_url((string) ($v['url'] ?? ''), PHP_URL_HOST) ?? '');
            if ($host === '') {
                continue;
            }
            $nodes[] = [
                'id' => (string) $v['id'],
                'name' => (string) $v['name'],
                'host' => trim($host, '[]'),
                'is_local' => false,
            ];
        }

        return $nodes;
    }

    /**
     * Build an N x N Poller <-> Poller mesh matrix from recent snapshots.
     *
     * @param array<int, array{id: string, name: string, host: string, is_local: bool}> $nodes
     * @return array<string, array<string, array<string, mixed>>>
     */
    public function buildMeshMatrix(array $nodes): array
    {
        $recent = $this->snapshots->listRecent(200);
        $byHost = [];
        foreach ($nodes as $n) {
            $byHost[strtolower($n['host'])] = $n['id'];
        }

        $matrix = [];
        foreach ($recent as $r) {
            $srcId = (string) ($r['vantage_id'] ?? 'local');
            $dstId = null;
            $note = (string) ($r['note'] ?? '');
            if (preg_match('/^mesh:([^->\s]+)->([^->\s]+)$/', $note, $m)) {
                $srcId = $m[1];
                $dstId = $m[2];
            } else {
                $tgt = strtolower(trim((string) ($r['target'] ?? '')));
                if (isset($byHost[$tgt])) {
                    $dstId = $byHost[$tgt];
                }
            }
            if ($dstId === null || $dstId === $srcId) {
                continue;
            }
            // listRecent is newest-first, so keep first match per (src, dst)
            if (! isset($matrix[$srcId][$dstId])) {
                $matrix[$srcId][$dstId] = $r;
            }
        }

        return $matrix;
    }

    /**
     * Run a single Poller -> Poller mesh MTR trace and store it tagged with `mesh:<src>-><dst>`.
     *
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function runMeshPair(string $srcId, string $dstId, string $triggeredBy, array $options = []): array
    {
        if ($srcId === $dstId) {
            throw new RuntimeException('Source and destination pollers must be different.');
        }
        $nodes = $this->meshNodes();
        $nodeMap = [];
        foreach ($nodes as $n) {
            $nodeMap[$n['id']] = $n;
        }
        if (! isset($nodeMap[$srcId], $nodeMap[$dstId])) {
            throw new RuntimeException('Unknown source or destination poller.');
        }

        $src = $nodeMap[$srcId];
        $dst = $nodeMap[$dstId];
        $trace = $this->runner->run($dst['host'], array_merge($options, ['vantage' => $srcId]));
        $enriched = $this->enricher->enrich($trace['hops']);
        $trace['hops'] = $enriched['hops'];
        $trace['internal_count'] = $enriched['internal_count'];
        $trace['isp_count'] = $enriched['isp_count'];

        $snapshotId = $this->snapshots->save(
            null,
            "Mesh: {$src['name']} → {$dst['name']}",
            $trace,
            'manual',
            $triggeredBy,
            null,
            "mesh:{$srcId}->{$dstId}"
        );
        $trace['snapshot_id'] = $snapshotId;

        return $trace;
    }

    public function snapshotStore(): SnapshotStore
    {
        return $this->snapshots;
    }

    public function runner(): MtrRunner
    {
        return $this->runner;
    }

    public function resolveDeviceTarget(Device $device): string
    {
        $ip = trim((string) ($device->overwrite_ip ?? ''));
        if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return $ip;
        }
        if (! empty($device->ip)) {
            $ipStr = is_string($device->ip) ? $device->ip : (string) $device->ip;
            if (filter_var($ipStr, FILTER_VALIDATE_IP) !== false) {
                return $ipStr;
            }
            $unpacked = @inet_ntop($ipStr);
            if ($unpacked !== false) {
                return $unpacked;
            }
        }

        return trim((string) $device->hostname);
    }

    /**
     * Collect quick-pick target buttons for a device (management IP + BGP peers).
     *
     * @return array<int, array{label: string, target: string, type: string}>
     */
    private function quickTargetsForDevice(Device $device, string $defaultTarget): array
    {
        $targets = [[
            'label' => 'Device Management ('.$defaultTarget.')',
            'target' => $defaultTarget,
            'type' => 'device',
        ]];

        if (! class_exists(DB::class)) {
            return $targets;
        }

        try {
            $peers = DB::table('bgpPeers')
                ->where('device_id', (int) $device->device_id)
                ->select(['bgpPeerIdentifier', 'bgpPeerRemoteAs', 'bgpPeerState'])
                ->limit(10)
                ->get();

            foreach ($peers as $p) {
                $peerIp = trim((string) ($p->bgpPeerIdentifier ?? ''));
                if ($peerIp === '' || $peerIp === $defaultTarget) {
                    continue;
                }
                $as = (string) ($p->bgpPeerRemoteAs ?? '');
                $state = (string) ($p->bgpPeerState ?? '');
                $targets[] = [
                    'label' => "BGP Peer {$peerIp}".($as !== '' ? " (AS{$as})" : '').($state !== '' && strtolower($state) !== 'established' ? " [{$state}]" : ''),
                    'target' => $peerIp,
                    'type' => 'bgp',
                ];
            }
        } catch (Throwable) {
            // bgpPeers query is optional
        }

        return $targets;
    }

    /**
     * Shared incident-time telemetry preservation invoked by both single-vantage (`runForDevice`)
     * and multi-vantage (`runMultiForDevice`) execution paths.
     *
     * Sets explicit `incident_telemetry_status` (`preserved`, `partial`, `failed`, or `not_requested`)
     * and logs any underlying exception instead of silently swallowing failures.
     *
     * @param array<string, mixed> $trace
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function preserveIncidentTelemetry(array $trace, Device $device, string $effectiveTrigger, array $options): array
    {
        $traceStatus = strtolower((string) ($trace['summary']['status'] ?? 'healthy'));
        $shouldPreserve = (
            $effectiveTrigger === 'alert'
            || in_array($traceStatus, ['degraded', 'unreachable', 'warning'], true)
            || ! empty($options['preserve_telemetry'])
        );

        if (! $shouldPreserve) {
            $trace['incident_telemetry_status'] = 'not_requested';

            return $trace;
        }

        try {
            $correlateInput = $trace;
            $correlateInput['device_id'] = (int) $device->device_id;
            $correlateInput['device_hostname'] = (string) $device->hostname;
            $preserved = LanTopologyCorrelator::correlateTrace($correlateInput);
            $preserved['captured_at'] = gmdate('c');
            $preserved['preserved'] = true;
            $isComplete = ! array_key_exists('telemetry_complete', $preserved) || (bool) $preserved['telemetry_complete'];
            $trace['incident_telemetry'] = $preserved;
            $trace['incident_telemetry_status'] = $isComplete ? 'preserved' : 'partial';
        } catch (Throwable $e) {
            $trace['incident_telemetry_status'] = 'failed';
            $trace['incident_telemetry_error'] = 'Topology collection failed';
            if (class_exists(Log::class)) {
                try {
                    Log::warning('[librenms-mtr] Incident telemetry preservation failed', [
                        'device_id' => (int) $device->device_id,
                        'hostname' => (string) $device->hostname,
                        'trigger' => $effectiveTrigger,
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                    ]);
                } catch (Throwable) {
                    // Logging facade unavailable
                }
            }
        }

        return $trace;
    }

    /**
     * Classify a stored snapshot payload's historical telemetry replay state into one of 5 explicit modes:
     *  - `preserved`: Telemetry successfully preserved at incident time
     *  - `partial`: Telemetry partially preserved (some LibreNMS sources were unavailable)
     *  - `failed`: Preservation was attempted at incident time but failed
     *  - `not_requested`: Healthy trace where preservation was not requested
     *  - `pre_preservation`: Legacy snapshot created before incident telemetry preservation was supported
     *
     * @param array<string, mixed> $trace
     * @return array{state: string, can_replay: bool, error: ?string}
     */
    public static function resolveReplayState(array $trace, bool $forceLive = false): array
    {
        if ($forceLive) {
            return ['state' => 'live_requested', 'can_replay' => false, 'error' => null];
        }

        $status = strtolower(trim((string) ($trace['incident_telemetry_status'] ?? '')));
        $hasPreserved = is_array($trace['incident_telemetry'] ?? null);

        if ($status === 'preserved' && $hasPreserved) {
            return ['state' => 'preserved', 'can_replay' => true, 'error' => null];
        }
        if ($status === 'partial' && $hasPreserved) {
            return ['state' => 'partial', 'can_replay' => true, 'error' => null];
        }
        if ($status === 'failed') {
            return [
                'state' => 'failed',
                'can_replay' => false,
                'error' => (string) ($trace['incident_telemetry_error'] ?? 'Topology collection failed'),
            ];
        }
        if ($status === 'not_requested') {
            return ['state' => 'not_requested', 'can_replay' => false, 'error' => null];
        }
        if ($hasPreserved) {
            $complete = ! array_key_exists('telemetry_complete', $trace['incident_telemetry'])
                || (bool) $trace['incident_telemetry']['telemetry_complete'];

            return ['state' => $complete ? 'preserved' : 'partial', 'can_replay' => true, 'error' => null];
        }

        return ['state' => 'pre_preservation', 'can_replay' => false, 'error' => null];
    }

    private function logEvent(Device $device, string $message): void
    {
        try {
            if (class_exists(Eventlog::class)) {
                Eventlog::log($message, $device, 'mtr', class_exists(Severity::class) ? Severity::Info : 2);
            }
        } catch (Throwable) {
            // Non-fatal
        }
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Console;

use App\Models\Device;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\Mtr\MtrServiceProvider;
use LibreNMS\Plugins\Mtr\Services\AdaptiveProbingPolicy;
use LibreNMS\Plugins\Mtr\Services\MtrDataService;
use LibreNMS\Plugins\Mtr\Services\SettingsStore;
use Throwable;

/**
 * Artisan command for scheduled/batch MTR captures (usable via LibreNMS scheduler or cron).
 *
 * Examples:
 *   php artisan mtr:capture --group="WAN" --baseline
 *   php artisan mtr:capture --device=104 --device=core-rtr-01 --count=20
 *   php artisan mtr:capture --from-settings
 */
final class MtrCaptureCommand extends Command
{
    protected $signature = 'mtr:capture
        {--device=* : Specific device ID(s) or hostname(s)}
        {--group=* : LibreNMS device group name(s) or ID(s)}
        {--poller-group= : Restrict to devices in this LibreNMS poller_group}
        {--protocol= : Override protocol (icmp|tcp|udp)}
        {--count= : Override packet cycles (3-50)}
        {--vantage=* : Override source vantage ID(s) (repeatable)}
        {--all-vantages : Run from all enabled locations in parallel}
        {--external : Also capture configured External / SaaS targets}
        {--baseline : Pin captured snapshots as baselines}
        {--limit=50 : Maximum number of devices to probe in one run}
        {--profile= : Run a saved Named Test Profile by ID or name (e.g. --profile=SAP)}
        {--adaptive : Use Adaptive Probing Frequency & Incident-Capture Policy (skips targets not yet due)}
        {--from-settings : Run using the Scheduled Capture settings configured in the LibreNMS UI}';

    protected $description = 'Run scheduled or batch MTR path captures for LibreNMS devices or device groups';

    public function handle(MtrDataService $service): int
    {
        if (! MtrServiceProvider::isEnabled()) {
            $this->warn('LibreNMS MTR plugin is disabled.');

            return self::SUCCESS;
        }

        $settings = SettingsStore::all(true);
        $fromSettings = (bool) $this->option('from-settings');

        if ($fromSettings && empty($settings['schedule_enabled'])) {
            $this->info('Scheduled MTR captures are disabled in plugin settings.');

            return self::SUCCESS;
        }

        $devicesOpt = (array) $this->option('device');
        $groupsOpt = (array) $this->option('group');
        $asBaseline = (bool) $this->option('baseline');
        $limit = SettingsStore::clampInt((int) $this->option('limit'), 1, 200);
        $profileOpt = trim((string) ($this->option('profile') ?? ''));
        $activeProfile = null;
        $profileExternalTargets = [];

        if ($profileOpt !== '') {
            $activeProfile = SettingsStore::findTestProfile($profileOpt, $settings);
            if ($activeProfile === null) {
                $this->error("Named Test Profile '{$profileOpt}' not found in settings.");

                return self::FAILURE;
            }
            if (empty($activeProfile['enabled'])) {
                $this->warn("Named Test Profile '{$activeProfile['name']}' is disabled.");

                return self::SUCCESS;
            }
            // Parse profile targets: `group:<Name>` -> device groups; existing devices -> device; else external target
            $rawTargets = array_values(array_filter(array_map('trim', explode(',', (string) ($activeProfile['targets'] ?? '')))));
            foreach ($rawTargets as $rt) {
                if (stripos($rt, 'group:') === 0) {
                    $groupsOpt[] = trim(substr($rt, 6));
                } elseif (class_exists(Device::class) && Device::query()->where('hostname', $rt)->exists()) {
                    $devicesOpt[] = $rt;
                } else {
                    $profileExternalTargets[] = [
                        'id' => 'profile-'.$activeProfile['id'].'-'.substr(md5($rt), 0, 6),
                        'name' => $activeProfile['name'].': '.$rt,
                        'target' => $rt,
                        'protocol' => (string) ($activeProfile['protocol'] ?? 'icmp'),
                        'port' => (int) ($activeProfile['port'] ?? 443),
                        'enabled' => true,
                    ];
                }
            }
            $this->info(sprintf(
                'Applying Named Test Profile "%s" [%s port=%d, DSCP=%d, size=%dB, count=%d]...',
                (string) $activeProfile['name'],
                strtoupper((string) $activeProfile['protocol']),
                (int) $activeProfile['port'],
                (int) $activeProfile['tos'],
                (int) $activeProfile['packet_size'],
                (int) $activeProfile['count']
            ));
        }

        if ($fromSettings) {
            if ($groupsOpt === [] && ! empty($settings['schedule_groups'])) {
                $groupsOpt = array_values(array_filter(array_map('trim', explode(',', (string) $settings['schedule_groups']))));
            }
            if ($devicesOpt === [] && ! empty($settings['schedule_devices'])) {
                $devicesOpt = array_values(array_filter(array_map('trim', explode(',', (string) $settings['schedule_devices']))));
            }
            if (! $asBaseline) {
                $asBaseline = ! empty($settings['schedule_as_baseline']);
            }
            $limit = SettingsStore::clampInt((int) ($settings['schedule_max_devices'] ?? 25), 1, 200);
        }

        $pollerGroupOpt = $this->option('poller-group');
        $pollerGroup = ($pollerGroupOpt !== null && $pollerGroupOpt !== '' && is_numeric($pollerGroupOpt))
            ? (int) $pollerGroupOpt
            : null;

        $devices = $this->resolveDevices($devicesOpt, $groupsOpt, $pollerGroup, $limit);
        $runExternal = (bool) $this->option('external') || $fromSettings;
        $externalTargets = $profileExternalTargets;
        if ($runExternal) {
            $externalTargets = array_merge(
                $externalTargets,
                array_values(array_filter((array) ($settings['external_targets'] ?? []), static fn (mixed $e): bool => is_array($e) && ! empty($e['enabled'])))
            );
        }

        if ($devices === [] && $externalTargets === []) {
            $this->warn('No matching active devices or external targets found. Specify --group=<name>, --device=<id|hostname>, --profile=<name>, --external, or configure Scheduled Captures in Settings.');

            return self::SUCCESS;
        }

        $protocol = trim((string) ($this->option('protocol') ?: ($activeProfile['protocol'] ?? $settings['default_protocol'])));
        $count = (int) ($this->option('count') ?: ($activeProfile['count'] ?? $settings['default_count']));
        $profilePort = (int) ($activeProfile['port'] ?? $settings['default_tcp_port']);
        $profileTos = (int) ($activeProfile['tos'] ?? 0);
        $profilePacketSize = isset($activeProfile['packet_size']) ? (int) $activeProfile['packet_size'] : null;
        $profileConfirm = ! empty($activeProfile['confirm_repeat']);
        $profileWarnRtt = $activeProfile['warn_rtt_ms'] ?? null;
        $profileDegLoss = $activeProfile['degraded_loss_pct'] ?? null;
        $profileExcludeMaint = $activeProfile !== null && ! empty($activeProfile['exclude_maintenance']);
        $vantagesOpt = array_values(array_filter(array_map('trim', (array) $this->option('vantage'))));
        $allVantages = (bool) $this->option('all-vantages');
        if ($activeProfile !== null && $vantagesOpt === [] && ! $allVantages) {
            $pv = (string) ($activeProfile['vantage'] ?? 'auto');
            if ($pv === 'all') {
                $allVantages = true;
            } elseif ($pv !== '' && $pv !== 'auto') {
                $vantagesOpt = [$pv];
            }
        }
        $schedMode = (string) ($settings['schedule_vantage_mode'] ?? 'auto');
        $schedSelected = array_values(array_filter(array_map('trim', explode(',', (string) ($settings['schedule_vantages'] ?? '')))));

        $adaptive = (bool) $this->option('adaptive');
        $criticalDeviceSet = $adaptive ? AdaptiveProbingPolicy::resolveCriticalDeviceIdSet($settings) : [];
        $skippedCount = 0;

        $this->info(sprintf(
            'Running MTR capture for %d device(s) [protocol=%s, count=%d, baseline=%s, adaptive=%s]...',
            count($devices),
            strtoupper($protocol),
            $count,
            $asBaseline ? 'yes' : 'no',
            $adaptive ? 'yes' : 'no'
        ));

        $okCount = 0;
        $failCount = 0;

        foreach ($devices as $device) {
            if ($profileExcludeMaint && SettingsStore::isDeviceInMaintenance((int) $device->device_id)) {
                $skippedCount++;
                continue;
            }
            $effCount = $count;
            $confirmRepeat = $profileConfirm;
            $adaptiveAllVantages = false;

            if ($adaptive) {
                $recent = $service->snapshotStore()->listForDevice((int) $device->device_id, 10);
                $isCrit = isset($criticalDeviceSet[(int) $device->device_id]);
                $eval = AdaptiveProbingPolicy::evaluatePathState($recent, $isCrit, $settings);
                if (! $eval['due_now']) {
                    $skippedCount++;
                    continue;
                }
                $policy = AdaptiveProbingPolicy::selectIncidentCaptureOptions($eval['state'], ['count' => $count]);
                $effCount = $policy['count'];
                $confirmRepeat = $policy['confirm_repeat'];
                $adaptiveAllVantages = $policy['use_all_vantages'];
            }

            $runVantages = $vantagesOpt;
            if ($allVantages || $adaptiveAllVantages || ($fromSettings && $runVantages === [] && $schedMode === 'all')) {
                $runVantages = $service->allEnabledVantageIds($settings);
            } elseif ($fromSettings && $runVantages === [] && $schedMode === 'selected' && $schedSelected !== []) {
                $runVantages = $schedSelected;
            } elseif ($runVantages === []) {
                $pinned = SettingsStore::getDeviceVantages((int) $device->device_id);
                $runVantages = $pinned !== [] ? $pinned : [$service->resolveDefaultVantageForDevice($device, $settings)];
            }

            try {
                $multiRes = $service->runMultiForDevice(
                    $device,
                    null,
                    $runVantages,
                    [
                        'protocol' => $protocol,
                        'count' => $effCount,
                        'confirm_repeat' => $confirmRepeat,
                        'port' => $profilePort,
                        'tos' => $profileTos,
                        'packet_size' => $profilePacketSize,
                        'warn_rtt_ms' => $profileWarnRtt,
                        'degraded_loss_pct' => $profileDegLoss,
                        'note' => $activeProfile !== null ? 'profile:'.$activeProfile['id'] : null,
                        'resolve_dns' => (bool) $settings['resolve_dns'],
                    ],
                    'scheduler',
                    $asBaseline ? 'baseline' : 'scheduled',
                    null,
                    true
                );

                foreach ((array) ($multiRes['results'] ?? []) as $res) {
                    if (empty($res['ok'])) {
                        $this->error(sprintf('  [FAIL] %s via %s: %s', (string) $device->hostname, (string) ($res['vantage_id'] ?? '?'), (string) ($res['error'] ?? 'Unknown error')));
                        $failCount++;
                        continue;
                    }
                    $sum = $res['summary'] ?? [];
                    $this->line(sprintf(
                        '  [OK] %-30s via %-12s -> %s (%.1f%% loss, %.1f ms avg, %d hops, #%s)',
                        (string) $device->hostname,
                        (string) ($res['vantage_id'] ?? 'local'),
                        strtoupper((string) ($sum['status'] ?? 'ok')),
                        (float) ($sum['end_to_end_loss'] ?? 0.0),
                        (float) ($sum['avg_rtt'] ?? 0.0),
                        (int) ($sum['hop_count'] ?? 0),
                        (string) ($res['snapshot_id'] ?? '-')
                    ));
                    $okCount++;
                }
            } catch (Throwable $e) {
                $this->error(sprintf('  [FAIL] %s: %s', (string) $device->hostname, $e->getMessage()));
                $failCount++;
            }
        }

        foreach ($externalTargets as $ext) {
            $effCount = $count;
            $confirmRepeat = false;
            $adaptiveAllVantages = false;

            if ($adaptive) {
                $recent = $service->snapshotStore()->listForTarget((string) $ext['target'], 10);
                $eval = AdaptiveProbingPolicy::evaluatePathState($recent, true, $settings);
                if (! $eval['due_now']) {
                    $skippedCount++;
                    continue;
                }
                $policy = AdaptiveProbingPolicy::selectIncidentCaptureOptions($eval['state'], ['count' => $count]);
                $effCount = $policy['count'];
                $confirmRepeat = $policy['confirm_repeat'];
                $adaptiveAllVantages = $policy['use_all_vantages'];
            }

            $runVantages = $vantagesOpt;
            if ($allVantages || $adaptiveAllVantages || ($fromSettings && $runVantages === [] && $schedMode === 'all')) {
                $runVantages = $service->allEnabledVantageIds($settings);
            } elseif ($fromSettings && $runVantages === [] && $schedMode === 'selected' && $schedSelected !== []) {
                $runVantages = $schedSelected;
            } elseif ($runVantages === []) {
                $runVantages = ['local'];
            }

            try {
                $extRes = $service->runMultiAdHoc(
                    (string) $ext['target'],
                    $runVantages,
                    [
                        'protocol' => (string) ($ext['protocol'] ?? $protocol),
                        'port' => (int) ($ext['port'] ?? $settings['default_tcp_port']),
                        'count' => $effCount,
                        'confirm_repeat' => $confirmRepeat,
                        'resolve_dns' => (bool) $settings['resolve_dns'],
                        'note' => 'external:'.$ext['id'],
                    ],
                    'scheduler',
                    true,
                    (string) $ext['name'],
                    $asBaseline ? 'baseline' : 'scheduled'
                );
                foreach ((array) ($extRes['results'] ?? []) as $res) {
                    if (empty($res['ok'])) {
                        $this->error(sprintf('  [FAIL] External %s via %s: %s', (string) $ext['name'], (string) ($res['vantage_id'] ?? '?'), (string) ($res['error'] ?? 'Unknown error')));
                        $failCount++;
                        continue;
                    }
                    $sum = $res['summary'] ?? [];
                    $this->line(sprintf(
                        '  [OK] %-30s via %-12s -> %s (%.1f%% loss, %.1f ms avg, %d hops, #%s)',
                        '[EXT] '.$ext['name'],
                        (string) ($res['vantage_id'] ?? 'local'),
                        strtoupper((string) ($sum['status'] ?? 'ok')),
                        (float) ($sum['end_to_end_loss'] ?? 0.0),
                        (float) ($sum['avg_rtt'] ?? 0.0),
                        (int) ($sum['hop_count'] ?? 0),
                        (string) ($res['snapshot_id'] ?? '-')
                    ));
                    $okCount++;
                }
            } catch (Throwable $e) {
                $this->error(sprintf('  [FAIL] External %s: %s', (string) $ext['name'], $e->getMessage()));
                $failCount++;
            }
        }

        $this->info("Completed: {$okCount} succeeded, {$failCount} failed".($skippedCount > 0 ? ", {$skippedCount} skipped (not due yet)" : '').'.');

        return $failCount > 0 && $okCount === 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param array<int, string> $deviceRefs
     * @param array<int, string> $groupRefs
     * @return array<int, Device>
     */
    private function resolveDevices(array $deviceRefs, array $groupRefs, ?int $pollerGroup, int $limit): array
    {
        $ids = [];

        if ($deviceRefs !== []) {
            $numIds = array_values(array_filter($deviceRefs, static fn (string $v): bool => ctype_digit($v)));
            $hostnames = array_values(array_filter($deviceRefs, static fn (string $v): bool => ! ctype_digit($v)));

            $q = Device::query()->where('disabled', 0);
            $q->where(static function ($sub) use ($numIds, $hostnames): void {
                if ($numIds !== []) {
                    $sub->orWhereIn('device_id', array_map('intval', $numIds));
                }
                if ($hostnames !== []) {
                    $sub->orWhereIn('hostname', $hostnames);
                }
            });
            foreach ($q->pluck('device_id') as $id) {
                $ids[(int) $id] = true;
            }
        }

        if ($groupRefs !== []) {
            try {
                $gIds = array_values(array_filter($groupRefs, static fn (string $v): bool => ctype_digit($v)));
                $gNames = array_values(array_filter($groupRefs, static fn (string $v): bool => ! ctype_digit($v)));

                $gq = DB::table('device_groups');
                $gq->where(static function ($sub) use ($gIds, $gNames): void {
                    if ($gIds !== []) {
                        $sub->orWhereIn('id', array_map('intval', $gIds));
                    }
                    if ($gNames !== []) {
                        $sub->orWhereIn('name', $gNames);
                    }
                });
                $matchedGroupIds = $gq->pluck('id')->all();

                if ($matchedGroupIds !== []) {
                    $devIds = DB::table('device_group_device')
                        ->whereIn('device_group_id', $matchedGroupIds)
                        ->pluck('device_id')
                        ->all();
                    foreach ($devIds as $id) {
                        $ids[(int) $id] = true;
                    }
                }
            } catch (Throwable) {
                // Ignore if device_groups table unavailable
            }
        }

        $query = Device::query()->where('disabled', 0);
        if ($ids !== []) {
            $query->whereIn('device_id', array_keys($ids));
        } elseif ($pollerGroup === null) {
            return [];
        }

        if ($pollerGroup !== null) {
            $query->where('poller_group', $pollerGroup);
        }

        return $query->orderBy('hostname')->limit($limit)->get()->all();
    }
}

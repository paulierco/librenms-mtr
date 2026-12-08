<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

/**
 * Adaptive Probing Frequency & Incident-Capture Policy Engine.
 *
 * Dynamically adjusts probing intervals and capture depth per path based on live condition:
 *  - Healthy, non-critical : 60 min (lightweight check)
 *  - Healthy, critical WAN : 15 min (lightweight check)
 *  - Warning               :  5 min (standard trace)
 *  - Confirmed degradation :  1 min for a capped burst window (deep incident capture)
 *  - Recovery              :  5 min until 3 consecutive healthy samples
 *  - Stable again          : returns to original healthy / critical interval
 */
final class AdaptiveProbingPolicy
{
    public const DEFAULT_HEALTHY_MIN = 60;
    public const DEFAULT_CRITICAL_MIN = 15;
    public const DEFAULT_WARNING_MIN = 5;
    public const DEFAULT_DEGRADED_MIN = 1;
    public const DEFAULT_RECOVERY_MIN = 5;
    public const DEFAULT_DEGRADED_BURST_MIN = 15;
    public const RECOVERY_STABLE_STREAK = 3;

    /**
     * Evaluate a path's adaptive state, next interval, and whether it is due for capture right now.
     *
     * @param array<int, array<string, mixed>> $recentSnapshots Recent snapshots for this path (newest-first or any order)
     * @param bool $isCriticalWan Whether this device/target belongs to a Critical WAN group
     * @param array<string, mixed> $config Optional interval overrides from SettingsStore
     * @param int|null $now Optional Unix timestamp for deterministic testing
     * @return array{
     *   state: string,
     *   interval_minutes: int,
     *   due_now: bool,
     *   seconds_since_last: int|null,
     *   burst_capped: bool,
     *   reason: string
     * }
     */
    public static function evaluatePathState(
        array $recentSnapshots,
        bool $isCriticalWan = false,
        array $config = [],
        ?int $now = null
    ): array {
        $healthyMin = SettingsStore::clampInt((int) ($config['adaptive_healthy_interval'] ?? self::DEFAULT_HEALTHY_MIN), 5, 1440);
        $criticalMin = SettingsStore::clampInt((int) ($config['adaptive_critical_interval'] ?? self::DEFAULT_CRITICAL_MIN), 1, 240);
        $warningMin = SettingsStore::clampInt((int) ($config['adaptive_warning_interval'] ?? self::DEFAULT_WARNING_MIN), 1, 60);
        $degradedMin = SettingsStore::clampInt((int) ($config['adaptive_degraded_interval'] ?? self::DEFAULT_DEGRADED_MIN), 1, 15);
        $recoveryMin = SettingsStore::clampInt((int) ($config['adaptive_recovery_interval'] ?? self::DEFAULT_RECOVERY_MIN), 1, 60);
        $burstCapMin = SettingsStore::clampInt((int) ($config['adaptive_degraded_burst_minutes'] ?? self::DEFAULT_DEGRADED_BURST_MIN), 3, 60);

        $curNow = $now ?? time();

        if ($recentSnapshots === []) {
            $baseInterval = $isCriticalWan ? $criticalMin : $healthyMin;

            return [
                'state' => $isCriticalWan ? 'healthy_critical' : 'healthy',
                'interval_minutes' => $baseInterval,
                'due_now' => true,
                'seconds_since_last' => null,
                'burst_capped' => false,
                'reason' => 'No prior snapshot — initial baseline capture due now.',
            ];
        }

        // Order newest-first
        $ordered = $recentSnapshots;
        usort($ordered, static fn (array $a, array $b): int => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

        $latest = $ordered[0];
        $latestStatus = strtolower((string) ($latest['status'] ?? 'healthy'));
        $latestTs = strtotime((string) ($latest['created_at'] ?? ''));
        $secondsSince = ($latestTs !== false) ? max(0, $curNow - $latestTs) : null;

        // 1. Confirmed degradation (degraded / unreachable) with burst-window cap to protect router CoPP
        if (in_array($latestStatus, ['degraded', 'unreachable'], true)) {
            $degradedStartedTs = $latestTs !== false ? $latestTs : $curNow;
            foreach ($ordered as $snap) {
                $st = strtolower((string) ($snap['status'] ?? 'healthy'));
                if (in_array($st, ['degraded', 'unreachable'], true)) {
                    $ts = strtotime((string) ($snap['created_at'] ?? ''));
                    if ($ts !== false && $ts < $degradedStartedTs) {
                        $degradedStartedTs = $ts;
                    }
                } else {
                    break;
                }
            }

            $degradedDurationMin = ($curNow - $degradedStartedTs) / 60.0;
            $burstCapped = $degradedDurationMin >= $burstCapMin;
            $interval = $burstCapped ? $warningMin : $degradedMin;
            $due = $secondsSince === null || $secondsSince >= ($interval * 60);

            return [
                'state' => 'degraded',
                'interval_minutes' => $interval,
                'due_now' => $due,
                'seconds_since_last' => $secondsSince,
                'burst_capped' => $burstCapped,
                'reason' => $burstCapped
                    ? "Degraded burst cap ({$burstCapMin}m) reached — backed off to {$interval}m to protect router CPU."
                    : "Confirmed degradation — high-frequency {$interval}m incident probing active.",
            ];
        }

        // 2. Warning state
        if ($latestStatus === 'warning') {
            $due = $secondsSince === null || $secondsSince >= ($warningMin * 60);

            return [
                'state' => 'warning',
                'interval_minutes' => $warningMin,
                'due_now' => $due,
                'seconds_since_last' => $secondsSince,
                'burst_capped' => false,
                'reason' => "Warning state — elevated {$warningMin}m monitoring.",
            ];
        }

        // 3. Recovery state: latest is healthy, but < RECOVERY_STABLE_STREAK consecutive healthy runs since an incident
        $healthyStreak = 0;
        $sawRecentIncident = false;
        foreach (array_slice($ordered, 0, self::RECOVERY_STABLE_STREAK + 2) as $snap) {
            $st = strtolower((string) ($snap['status'] ?? 'healthy'));
            if ($st === 'healthy') {
                if (! $sawRecentIncident) {
                    $healthyStreak++;
                }
            } else {
                $sawRecentIncident = true;
                break;
            }
        }

        if ($sawRecentIncident && $healthyStreak < self::RECOVERY_STABLE_STREAK) {
            $due = $secondsSince === null || $secondsSince >= ($recoveryMin * 60);

            return [
                'state' => 'recovery',
                'interval_minutes' => $recoveryMin,
                'due_now' => $due,
                'seconds_since_last' => $secondsSince,
                'burst_capped' => false,
                'reason' => "Recovery monitoring ({$healthyStreak}/".self::RECOVERY_STABLE_STREAK." healthy) — probing every {$recoveryMin}m until stable.",
            ];
        }

        // 4. Stable healthy (Critical WAN vs Non-Critical)
        $interval = $isCriticalWan ? $criticalMin : $healthyMin;
        $due = $secondsSince === null || $secondsSince >= ($interval * 60);

        return [
            'state' => $isCriticalWan ? 'healthy_critical' : 'healthy',
            'interval_minutes' => $interval,
            'due_now' => $due,
            'seconds_since_last' => $secondsSince,
            'burst_capped' => false,
            'reason' => $isCriticalWan
                ? "Healthy (Critical WAN) — standard {$interval}m interval."
                : "Healthy (Non-Critical) — lightweight {$interval}m interval.",
        ];
    }

    /**
     * Incident-capture policy: automatically select optimal packet count, repeat confirmation,
     * and multi-vantage depth based on path condition (lightweight when healthy, rich evidence when degraded).
     *
     * @param array<string, mixed> $defaults
     * @return array{count: int, confirm_repeat: bool, use_all_vantages: bool, profile_label: string}
     */
    public static function selectIncidentCaptureOptions(string $state, array $defaults = []): array
    {
        $baseCount = SettingsStore::clampInt((int) ($defaults['count'] ?? 10), 3, 50);

        return match ($state) {
            'degraded' => [
                'count' => max($baseCount, 20),
                'confirm_repeat' => true,
                'use_all_vantages' => true,
                'profile_label' => 'incident_evidence',
            ],
            'warning', 'recovery' => [
                'count' => max($baseCount, 10),
                'confirm_repeat' => false,
                'use_all_vantages' => false,
                'profile_label' => 'elevated_check',
            ],
            default => [
                'count' => min($baseCount, 5),
                'confirm_repeat' => false,
                'use_all_vantages' => false,
                'profile_label' => 'lightweight_check',
            ],
        };
    }

    /**
     * Resolve device IDs belonging to configured Critical WAN Device Groups.
     *
     * @param array<string, mixed>|null $settings
     * @return array<int, true> Set of critical device IDs
     */
    public static function resolveCriticalDeviceIdSet(?array $settings = null): array
    {
        $cfg = $settings ?? SettingsStore::all();
        $raw = trim((string) ($cfg['adaptive_critical_groups'] ?? ''));
        if ($raw === '') {
            return [];
        }

        $set = [];
        foreach (array_filter(array_map('trim', explode(',', $raw))) as $grp) {
            foreach (SettingsStore::deviceIdsForGroup($grp) as $id) {
                $set[$id] = true;
            }
        }

        return $set;
    }
}

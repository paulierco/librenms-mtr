<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use App\Models\Plugin;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Throwable;

/**
 * Persists MTR plugin settings in LibreNMS's `plugins.settings` JSON column
 * (no custom MySQL migrations needed), encrypts probe/webhook secrets at rest,
 * and falls back to `.env` / `config('mtr_plugin.*')`.
 */
final class SettingsStore
{
    public const PLUGIN_NAME = 'mtr';
    public const CONFIG_KEY = 'mtr_plugin';
    public const PROTOCOLS = ['icmp', 'tcp', 'udp'];
    public const FREQUENCIES = ['hourly', 'every_six_hours', 'daily', 'weekly'];
    public const SCHEDULE_VANTAGE_MODES = ['auto', 'all', 'selected'];
    public const STORAGE_DRIVERS = ['auto', 'sqlite', 'json', 'mysql'];
    public const QUEUE_MODES = ['sync', 'async'];
    public const QUEUE_DRIVERS = ['database', 'redis'];

    /** @var array<string, mixed>|null */
    private static ?array $memo = null;

    /**
     * @return array<string, mixed>
     */
    public static function all(bool $fresh = false): array
    {
        if (! $fresh && self::$memo !== null) {
            return self::$memo;
        }

        $k = self::CONFIG_KEY;
        $defaults = [
            'device_tab' => (bool) self::cfg($k.'.device_tab', true),
            'show_device_overview_topology' => (bool) self::cfg($k.'.show_device_overview_topology', true),
            'mtr_binary' => self::sanitizeBinary((string) self::cfg($k.'.mtr_binary', '/usr/bin/mtr')),
            'default_count' => self::clampInt((int) self::cfg($k.'.default_count', 10), 3, 50),
            'default_protocol' => self::normalizeProtocol((string) self::cfg($k.'.default_protocol', 'icmp')),
            'default_tcp_port' => self::clampInt((int) self::cfg($k.'.default_tcp_port', 443), 1, 65535),
            'max_hops' => self::clampInt((int) self::cfg($k.'.max_hops', 30), 5, 64),
            'timeout' => self::clampInt((int) self::cfg($k.'.timeout', 30), 5, 120),
            'rate_limit_per_minute' => self::clampInt((int) self::cfg($k.'.rate_limit_per_minute', 15), 1, 300),
            'rate_limit_per_probe' => self::clampInt((int) self::cfg($k.'.rate_limit_per_probe', 60), 1, 600),
            'rate_limit_per_target' => self::clampInt((int) self::cfg($k.'.rate_limit_per_target', 20), 1, 300),
            'rate_limit_global' => self::clampInt((int) self::cfg($k.'.rate_limit_global', 120), 1, 2000),
            'allow_custom_targets' => (bool) self::cfg($k.'.allow_custom_targets', false),
            'require_https_probes' => (bool) self::cfg($k.'.require_https_probes', false),
            'require_probe_secret' => (bool) self::cfg($k.'.require_probe_secret', true),
            'enforce_secret_expiry' => (bool) self::cfg($k.'.enforce_secret_expiry', true),
            'target_allow_cidrs' => trim((string) self::cfg($k.'.target_allow_cidrs', '')),
            'target_deny_cidrs' => trim((string) self::cfg($k.'.target_deny_cidrs', '')),
            'offline_mode' => (bool) self::cfg($k.'.offline_mode', false),
            'resolve_dns' => (bool) self::cfg($k.'.resolve_dns', true),
            'enrich_librenms' => (bool) self::cfg($k.'.enrich_librenms', true),
            'enrich_asn' => (bool) self::cfg($k.'.enrich_asn', true),
            'nautobot_url' => trim((string) self::cfg($k.'.nautobot_url', '')),
            'nautobot_token' => trim((string) self::cfg($k.'.nautobot_token', '')),
            'has_db_nautobot_token' => false,
            'nautobot_verify_ssl' => (bool) self::cfg($k.'.nautobot_verify_ssl', true),
            'prefix_classifications' => (array) self::cfg($k.'.prefix_classifications', []),
            'storage_driver' => self::normalizeStorageDriver((string) self::cfg($k.'.storage_driver', 'auto')),
            'snapshot_db' => self::sanitizeDbPath((string) self::cfg($k.'.snapshot_db', '')),
            'snapshot_retention_days' => self::clampInt((int) self::cfg($k.'.snapshot_retention_days', 30), 1, 365),
            'rollup_retention_days' => self::clampInt((int) self::cfg($k.'.rollup_retention_days', 365), 30, 1825),
            'baseline_retention_days' => self::clampInt((int) self::cfg($k.'.baseline_retention_days', 0), 0, 730),
            'storage_quota_mb' => self::clampInt((int) self::cfg($k.'.storage_quota_mb', 0), 0, 10240),
            'snapshot_max_per_device' => self::clampInt((int) self::cfg($k.'.snapshot_max_per_device', 100), 10, 5000),
            'queue_mode' => self::normalizeQueueMode((string) self::cfg($k.'.queue_mode', 'sync')),
            'queue_driver' => self::normalizeQueueDriver((string) self::cfg($k.'.queue_driver', 'database')),
            'max_concurrent_per_probe' => self::clampInt((int) self::cfg($k.'.max_concurrent_per_probe', 4), 1, 32),
            'max_queue_depth' => self::clampInt((int) self::cfg($k.'.max_queue_depth', 200), 10, 5000),
            'outage_storm_limit' => self::clampInt((int) self::cfg($k.'.outage_storm_limit', 3), 1, 20),
            'job_max_retries' => self::clampInt((int) self::cfg($k.'.job_max_retries', 2), 0, 5),
            'webhook_secret' => trim((string) self::cfg($k.'.webhook_secret', '')),
            'has_db_webhook_secret' => false,
            'api_token' => trim((string) self::cfg($k.'.api_token', '')),
            'has_db_api_token' => false,
            'has_db_settings' => false,
            'schedule_enabled' => (bool) self::cfg($k.'.schedule_enabled', false),
            'schedule_frequency' => self::normalizeFrequency((string) self::cfg($k.'.schedule_frequency', 'daily')),
            'schedule_time' => self::sanitizeTime((string) self::cfg($k.'.schedule_time', '06:00')),
            'schedule_groups' => trim((string) self::cfg($k.'.schedule_groups', '')),
            'schedule_devices' => trim((string) self::cfg($k.'.schedule_devices', '')),
            'schedule_as_baseline' => (bool) self::cfg($k.'.schedule_as_baseline', true),
            'schedule_max_devices' => self::clampInt((int) self::cfg($k.'.schedule_max_devices', 25), 1, 200),
            'schedule_vantage_mode' => self::normalizeScheduleVantageMode((string) self::cfg($k.'.schedule_vantage_mode', 'auto')),
            'schedule_vantages' => trim((string) self::cfg($k.'.schedule_vantages', '')),
            'adaptive_probing_enabled' => (bool) self::cfg($k.'.adaptive_probing_enabled', false),
            'adaptive_healthy_interval' => self::clampInt((int) self::cfg($k.'.adaptive_healthy_interval', 60), 5, 1440),
            'adaptive_critical_interval' => self::clampInt((int) self::cfg($k.'.adaptive_critical_interval', 15), 1, 240),
            'adaptive_warning_interval' => self::clampInt((int) self::cfg($k.'.adaptive_warning_interval', 5), 1, 60),
            'adaptive_degraded_interval' => self::clampInt((int) self::cfg($k.'.adaptive_degraded_interval', 1), 1, 15),
            'adaptive_recovery_interval' => self::clampInt((int) self::cfg($k.'.adaptive_recovery_interval', 5), 1, 60),
            'adaptive_degraded_burst_minutes' => self::clampInt((int) self::cfg($k.'.adaptive_degraded_burst_minutes', 15), 3, 60),
            'adaptive_critical_groups' => trim((string) self::cfg($k.'.adaptive_critical_groups', '')),
            'device_vantages' => [],
            'external_targets' => self::sanitizeExternalTargets((array) self::cfg($k.'.external_targets', [])),
            'group_thresholds' => self::sanitizeGroupThresholds((array) self::cfg($k.'.group_thresholds', [])),
            'test_profiles' => self::sanitizeTestProfiles((array) self::cfg($k.'.test_profiles', self::defaultTestProfiles())),
            'vantages' => self::sanitizeVantages((array) self::cfg($k.'.vantages', [])),
        ];

        $stored = self::readRawDbSettings();
        if ($stored === []) {
            return self::$memo = $defaults;
        }
        $defaults['has_db_settings'] = true;

        if (isset($stored['mtr_binary']) && is_string($stored['mtr_binary'])) {
            $defaults['mtr_binary'] = self::sanitizeBinary($stored['mtr_binary']);
        }
        if (isset($stored['storage_driver']) && is_string($stored['storage_driver'])) {
            $defaults['storage_driver'] = self::normalizeStorageDriver($stored['storage_driver']);
        }
        if (isset($stored['snapshot_db']) && is_string($stored['snapshot_db'])) {
            $defaults['snapshot_db'] = self::sanitizeDbPath($stored['snapshot_db']);
        }
        if (isset($stored['rollup_retention_days']) && is_numeric($stored['rollup_retention_days'])) {
            $defaults['rollup_retention_days'] = self::clampInt((int) $stored['rollup_retention_days'], 30, 1825);
        }
        if (isset($stored['baseline_retention_days']) && is_numeric($stored['baseline_retention_days'])) {
            $defaults['baseline_retention_days'] = self::clampInt((int) $stored['baseline_retention_days'], 0, 730);
        }
        if (isset($stored['storage_quota_mb']) && is_numeric($stored['storage_quota_mb'])) {
            $defaults['storage_quota_mb'] = self::clampInt((int) $stored['storage_quota_mb'], 0, 10240);
        }
        if (isset($stored['queue_mode']) && is_string($stored['queue_mode'])) {
            $defaults['queue_mode'] = self::normalizeQueueMode($stored['queue_mode']);
        }
        if (isset($stored['queue_driver']) && is_string($stored['queue_driver'])) {
            $defaults['queue_driver'] = self::normalizeQueueDriver($stored['queue_driver']);
        }
        if (isset($stored['max_concurrent_per_probe']) && is_numeric($stored['max_concurrent_per_probe'])) {
            $defaults['max_concurrent_per_probe'] = self::clampInt((int) $stored['max_concurrent_per_probe'], 1, 32);
        }
        if (isset($stored['max_queue_depth']) && is_numeric($stored['max_queue_depth'])) {
            $defaults['max_queue_depth'] = self::clampInt((int) $stored['max_queue_depth'], 10, 5000);
        }
        if (isset($stored['outage_storm_limit']) && is_numeric($stored['outage_storm_limit'])) {
            $defaults['outage_storm_limit'] = self::clampInt((int) $stored['outage_storm_limit'], 1, 20);
        }
        if (isset($stored['job_max_retries']) && is_numeric($stored['job_max_retries'])) {
            $defaults['job_max_retries'] = self::clampInt((int) $stored['job_max_retries'], 0, 5);
        }
        if (isset($stored['default_count']) && is_numeric($stored['default_count'])) {
            $defaults['default_count'] = self::clampInt((int) $stored['default_count'], 3, 50);
        }
        if (isset($stored['default_protocol']) && is_string($stored['default_protocol'])) {
            $defaults['default_protocol'] = self::normalizeProtocol($stored['default_protocol']);
        }
        if (isset($stored['default_tcp_port']) && is_numeric($stored['default_tcp_port'])) {
            $defaults['default_tcp_port'] = self::clampInt((int) $stored['default_tcp_port'], 1, 65535);
        }
        if (isset($stored['max_hops']) && is_numeric($stored['max_hops'])) {
            $defaults['max_hops'] = self::clampInt((int) $stored['max_hops'], 5, 64);
        }
        if (isset($stored['timeout']) && is_numeric($stored['timeout'])) {
            $defaults['timeout'] = self::clampInt((int) $stored['timeout'], 5, 120);
        }
        if (isset($stored['rate_limit_per_minute']) && is_numeric($stored['rate_limit_per_minute'])) {
            $defaults['rate_limit_per_minute'] = self::clampInt((int) $stored['rate_limit_per_minute'], 1, 300);
        }
        if (isset($stored['rate_limit_per_probe']) && is_numeric($stored['rate_limit_per_probe'])) {
            $defaults['rate_limit_per_probe'] = self::clampInt((int) $stored['rate_limit_per_probe'], 1, 600);
        }
        if (isset($stored['rate_limit_per_target']) && is_numeric($stored['rate_limit_per_target'])) {
            $defaults['rate_limit_per_target'] = self::clampInt((int) $stored['rate_limit_per_target'], 1, 300);
        }
        if (isset($stored['rate_limit_global']) && is_numeric($stored['rate_limit_global'])) {
            $defaults['rate_limit_global'] = self::clampInt((int) $stored['rate_limit_global'], 1, 2000);
        }
        if (isset($stored['target_allow_cidrs']) && is_string($stored['target_allow_cidrs'])) {
            $defaults['target_allow_cidrs'] = trim($stored['target_allow_cidrs']);
        }
        if (isset($stored['target_deny_cidrs']) && is_string($stored['target_deny_cidrs'])) {
            $defaults['target_deny_cidrs'] = trim($stored['target_deny_cidrs']);
        }
        if (isset($stored['snapshot_retention_days']) && is_numeric($stored['snapshot_retention_days'])) {
            $defaults['snapshot_retention_days'] = self::clampInt((int) $stored['snapshot_retention_days'], 1, 365);
        }
        if (isset($stored['snapshot_max_per_device']) && is_numeric($stored['snapshot_max_per_device'])) {
            $defaults['snapshot_max_per_device'] = self::clampInt((int) $stored['snapshot_max_per_device'], 10, 1000);
        }
        foreach (['device_tab', 'allow_custom_targets', 'require_https_probes', 'require_probe_secret', 'enforce_secret_expiry', 'resolve_dns', 'enrich_librenms', 'enrich_asn', 'schedule_enabled', 'schedule_as_baseline', 'adaptive_probing_enabled'] as $boolKey) {
            if (array_key_exists($boolKey, $stored)) {
                $defaults[$boolKey] = (bool) $stored[$boolKey];
            }
        }
        if (isset($stored['schedule_frequency']) && is_string($stored['schedule_frequency'])) {
            $defaults['schedule_frequency'] = self::normalizeFrequency($stored['schedule_frequency']);
        }
        if (isset($stored['schedule_time']) && is_string($stored['schedule_time'])) {
            $defaults['schedule_time'] = self::sanitizeTime($stored['schedule_time']);
        }
        if (isset($stored['schedule_groups']) && is_string($stored['schedule_groups'])) {
            $defaults['schedule_groups'] = trim($stored['schedule_groups']);
        }
        if (isset($stored['schedule_devices']) && is_string($stored['schedule_devices'])) {
            $defaults['schedule_devices'] = trim($stored['schedule_devices']);
        }
        if (isset($stored['schedule_max_devices']) && is_numeric($stored['schedule_max_devices'])) {
            $defaults['schedule_max_devices'] = self::clampInt((int) $stored['schedule_max_devices'], 1, 200);
        }
        if (isset($stored['schedule_vantage_mode']) && is_string($stored['schedule_vantage_mode'])) {
            $defaults['schedule_vantage_mode'] = self::normalizeScheduleVantageMode($stored['schedule_vantage_mode']);
        }
        if (isset($stored['schedule_vantages']) && is_string($stored['schedule_vantages'])) {
            $defaults['schedule_vantages'] = trim($stored['schedule_vantages']);
        }
        if (isset($stored['adaptive_healthy_interval']) && is_numeric($stored['adaptive_healthy_interval'])) {
            $defaults['adaptive_healthy_interval'] = self::clampInt((int) $stored['adaptive_healthy_interval'], 5, 1440);
        }
        if (isset($stored['adaptive_critical_interval']) && is_numeric($stored['adaptive_critical_interval'])) {
            $defaults['adaptive_critical_interval'] = self::clampInt((int) $stored['adaptive_critical_interval'], 1, 240);
        }
        if (isset($stored['adaptive_warning_interval']) && is_numeric($stored['adaptive_warning_interval'])) {
            $defaults['adaptive_warning_interval'] = self::clampInt((int) $stored['adaptive_warning_interval'], 1, 60);
        }
        if (isset($stored['adaptive_degraded_interval']) && is_numeric($stored['adaptive_degraded_interval'])) {
            $defaults['adaptive_degraded_interval'] = self::clampInt((int) $stored['adaptive_degraded_interval'], 1, 15);
        }
        if (isset($stored['adaptive_recovery_interval']) && is_numeric($stored['adaptive_recovery_interval'])) {
            $defaults['adaptive_recovery_interval'] = self::clampInt((int) $stored['adaptive_recovery_interval'], 1, 60);
        }
        if (isset($stored['adaptive_degraded_burst_minutes']) && is_numeric($stored['adaptive_degraded_burst_minutes'])) {
            $defaults['adaptive_degraded_burst_minutes'] = self::clampInt((int) $stored['adaptive_degraded_burst_minutes'], 3, 60);
        }
        if (isset($stored['adaptive_critical_groups']) && is_string($stored['adaptive_critical_groups'])) {
            $defaults['adaptive_critical_groups'] = trim($stored['adaptive_critical_groups']);
        }
        if (isset($stored['device_vantages']) && is_array($stored['device_vantages'])) {
            $defaults['device_vantages'] = $stored['device_vantages'];
        }
        if (isset($stored['external_targets']) && is_array($stored['external_targets'])) {
            $defaults['external_targets'] = self::sanitizeExternalTargets($stored['external_targets']);
        }
        if (isset($stored['group_thresholds']) && is_array($stored['group_thresholds'])) {
            $defaults['group_thresholds'] = self::sanitizeGroupThresholds($stored['group_thresholds']);
        }
        if (isset($stored['test_profiles']) && is_array($stored['test_profiles'])) {
            $defaults['test_profiles'] = self::sanitizeTestProfiles($stored['test_profiles']);
        }
        if (! empty($stored['webhook_secret_encrypted']) && is_string($stored['webhook_secret_encrypted'])) {
            $dec = self::decryptSecret($stored['webhook_secret_encrypted']);
            if ($dec !== '') {
                $defaults['webhook_secret'] = $dec;
                $defaults['has_db_webhook_secret'] = true;
            }
        }
        if (! empty($stored['api_token_encrypted']) && is_string($stored['api_token_encrypted'])) {
            $dec = self::decryptSecret($stored['api_token_encrypted']);
            if ($dec !== '') {
                $defaults['api_token'] = $dec;
                $defaults['has_db_api_token'] = true;
            }
        }
        if (array_key_exists('offline_mode', $stored)) {
            $defaults['offline_mode'] = (bool) $stored['offline_mode'];
        }
        if (array_key_exists('show_device_overview_topology', $stored)) {
            $defaults['show_device_overview_topology'] = (bool) $stored['show_device_overview_topology'];
        }
        if (isset($stored['nautobot_url']) && is_string($stored['nautobot_url'])) {
            $defaults['nautobot_url'] = trim($stored['nautobot_url']);
        }
        if (array_key_exists('nautobot_verify_ssl', $stored)) {
            $defaults['nautobot_verify_ssl'] = (bool) $stored['nautobot_verify_ssl'];
        }
        if (! empty($stored['nautobot_token_encrypted']) && is_string($stored['nautobot_token_encrypted'])) {
            $dec = self::decryptSecret($stored['nautobot_token_encrypted']);
            if ($dec !== '') {
                $defaults['nautobot_token'] = $dec;
                $defaults['has_db_nautobot_token'] = true;
            }
        }
        if (isset($stored['prefix_classifications']) && is_array($stored['prefix_classifications'])) {
            $defaults['prefix_classifications'] = $stored['prefix_classifications'];
        }
        if (isset($stored['vantages']) && is_array($stored['vantages'])) {
            $defaults['vantages'] = self::hydrateVantages($stored['vantages']);
        }

        return self::$memo = $defaults;
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        $all = self::all();

        return $all[$key] ?? $default;
    }

    /**
     * @param array<string, mixed> $input
     */
    public static function save(array $input): bool
    {
        if (! class_exists(Plugin::class)) {
            return false;
        }

        try {
            $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->first();
            if ($plugin === null) {
                return false;
            }

            $existing = is_array($plugin->settings) ? $plugin->settings : [];
            $next = $existing;

            $next['device_tab'] = ! array_key_exists('device_tab', $input) || ! empty($input['device_tab']);
            $next['mtr_binary'] = self::sanitizeBinary((string) ($input['mtr_binary'] ?? '/usr/bin/mtr'));
            $next['storage_driver'] = self::normalizeStorageDriver((string) ($input['storage_driver'] ?? 'auto'));
            $next['snapshot_db'] = self::sanitizeDbPath((string) ($input['snapshot_db'] ?? ''));
            $next['default_count'] = self::clampInt((int) ($input['default_count'] ?? 10), 3, 50);
            $next['default_protocol'] = self::normalizeProtocol((string) ($input['default_protocol'] ?? 'icmp'));
            $next['default_tcp_port'] = self::clampInt((int) ($input['default_tcp_port'] ?? 443), 1, 65535);
            $next['max_hops'] = self::clampInt((int) ($input['max_hops'] ?? 30), 5, 64);
            $next['timeout'] = self::clampInt((int) ($input['timeout'] ?? 30), 5, 120);
            $next['rate_limit_per_minute'] = self::clampInt((int) ($input['rate_limit_per_minute'] ?? 15), 1, 300);
            $next['rate_limit_per_probe'] = self::clampInt((int) ($input['rate_limit_per_probe'] ?? 60), 1, 600);
            $next['rate_limit_per_target'] = self::clampInt((int) ($input['rate_limit_per_target'] ?? 20), 1, 300);
            $next['rate_limit_global'] = self::clampInt((int) ($input['rate_limit_global'] ?? 120), 1, 2000);
            $next['require_https_probes'] = ! empty($input['require_https_probes']);
            $next['require_probe_secret'] = ! array_key_exists('require_probe_secret', $input) || ! empty($input['require_probe_secret']);
            $next['enforce_secret_expiry'] = ! array_key_exists('enforce_secret_expiry', $input) || ! empty($input['enforce_secret_expiry']);
            $next['target_allow_cidrs'] = substr(trim((string) ($input['target_allow_cidrs'] ?? '')), 0, 1000);
            $next['target_deny_cidrs'] = substr(trim((string) ($input['target_deny_cidrs'] ?? '')), 0, 1000);
            $next['snapshot_retention_days'] = self::clampInt((int) ($input['snapshot_retention_days'] ?? 30), 1, 365);
            $next['rollup_retention_days'] = self::clampInt((int) ($input['rollup_retention_days'] ?? 365), 30, 1825);
            $next['baseline_retention_days'] = self::clampInt((int) ($input['baseline_retention_days'] ?? 0), 0, 730);
            $next['storage_quota_mb'] = self::clampInt((int) ($input['storage_quota_mb'] ?? 0), 0, 10240);
            $next['snapshot_max_per_device'] = self::clampInt((int) ($input['snapshot_max_per_device'] ?? 100), 10, 5000);
            $next['queue_mode'] = self::normalizeQueueMode((string) ($input['queue_mode'] ?? 'sync'));
            $next['queue_driver'] = self::normalizeQueueDriver((string) ($input['queue_driver'] ?? 'database'));
            $next['max_concurrent_per_probe'] = self::clampInt((int) ($input['max_concurrent_per_probe'] ?? 4), 1, 32);
            $next['max_queue_depth'] = self::clampInt((int) ($input['max_queue_depth'] ?? 200), 10, 5000);
            $next['outage_storm_limit'] = self::clampInt((int) ($input['outage_storm_limit'] ?? 3), 1, 20);
            $next['job_max_retries'] = self::clampInt((int) ($input['job_max_retries'] ?? 2), 0, 5);
            $next['allow_custom_targets'] = ! empty($input['allow_custom_targets']);
            $next['resolve_dns'] = ! empty($input['resolve_dns']);
            $next['enrich_librenms'] = ! empty($input['enrich_librenms']);
            $next['enrich_asn'] = ! empty($input['enrich_asn']);
            $next['schedule_enabled'] = ! empty($input['schedule_enabled']);
            $next['schedule_frequency'] = self::normalizeFrequency((string) ($input['schedule_frequency'] ?? 'daily'));
            $next['schedule_time'] = self::sanitizeTime((string) ($input['schedule_time'] ?? '06:00'));
            $next['schedule_groups'] = substr(trim((string) ($input['schedule_groups'] ?? '')), 0, 500);
            $next['schedule_devices'] = substr(trim((string) ($input['schedule_devices'] ?? '')), 0, 500);
            $next['schedule_as_baseline'] = ! empty($input['schedule_as_baseline']);
            $next['schedule_max_devices'] = self::clampInt((int) ($input['schedule_max_devices'] ?? 25), 1, 200);
            $next['schedule_vantage_mode'] = self::normalizeScheduleVantageMode((string) ($input['schedule_vantage_mode'] ?? 'auto'));
            $next['schedule_vantages'] = substr(trim((string) ($input['schedule_vantages'] ?? '')), 0, 500);
            $next['adaptive_probing_enabled'] = ! empty($input['adaptive_probing_enabled']);
            $next['adaptive_healthy_interval'] = self::clampInt((int) ($input['adaptive_healthy_interval'] ?? 60), 5, 1440);
            $next['adaptive_critical_interval'] = self::clampInt((int) ($input['adaptive_critical_interval'] ?? 15), 1, 240);
            $next['adaptive_warning_interval'] = self::clampInt((int) ($input['adaptive_warning_interval'] ?? 5), 1, 60);
            $next['adaptive_degraded_interval'] = self::clampInt((int) ($input['adaptive_degraded_interval'] ?? 1), 1, 15);
            $next['adaptive_recovery_interval'] = self::clampInt((int) ($input['adaptive_recovery_interval'] ?? 5), 1, 60);
            $next['adaptive_degraded_burst_minutes'] = self::clampInt((int) ($input['adaptive_degraded_burst_minutes'] ?? 15), 3, 60);
            $next['adaptive_critical_groups'] = substr(trim((string) ($input['adaptive_critical_groups'] ?? '')), 0, 500);

            if (! empty($input['clear_webhook_secret'])) {
                unset($next['webhook_secret_encrypted']);
            } elseif (isset($input['webhook_secret']) && trim((string) $input['webhook_secret']) !== '') {
                $next['webhook_secret_encrypted'] = self::encryptSecret(trim((string) $input['webhook_secret']));
            }

            if (! empty($input['clear_api_token'])) {
                unset($next['api_token_encrypted']);
            } elseif (isset($input['api_token']) && trim((string) $input['api_token']) !== '') {
                $next['api_token_encrypted'] = self::encryptSecret(trim((string) $input['api_token']));
            }

            if (array_key_exists('offline_mode', $input)) {
                $next['offline_mode'] = (bool) $input['offline_mode'];
            }
            if (array_key_exists('show_device_overview_topology', $input)) {
                $next['show_device_overview_topology'] = (bool) $input['show_device_overview_topology'];
            }
            if (array_key_exists('nautobot_url', $input)) {
                $next['nautobot_url'] = substr(trim((string) $input['nautobot_url']), 0, 255);
            }
            if (array_key_exists('nautobot_verify_ssl', $input)) {
                $next['nautobot_verify_ssl'] = (bool) $input['nautobot_verify_ssl'];
            }
            if (! empty($input['clear_nautobot_token'])) {
                unset($next['nautobot_token_encrypted']);
            } elseif (isset($input['nautobot_token']) && trim((string) $input['nautobot_token']) !== '') {
                $next['nautobot_token_encrypted'] = self::encryptSecret(trim((string) $input['nautobot_token']));
            }
            if (array_key_exists('prefix_classifications', $input) && is_array($input['prefix_classifications'])) {
                $next['prefix_classifications'] = array_values($input['prefix_classifications']);
            }

            if (array_key_exists('external_targets', $input) && is_array($input['external_targets'])) {
                $next['external_targets'] = self::sanitizeExternalTargets($input['external_targets']);
            }

            if (array_key_exists('group_thresholds', $input) && is_array($input['group_thresholds'])) {
                $next['group_thresholds'] = self::sanitizeGroupThresholds($input['group_thresholds']);
            }

            if (array_key_exists('test_profiles', $input) && is_array($input['test_profiles'])) {
                $next['test_profiles'] = self::sanitizeTestProfiles($input['test_profiles']);
            }

            if (array_key_exists('vantages', $input) && is_array($input['vantages'])) {
                $existingVantages = is_array($existing['vantages'] ?? null) ? $existing['vantages'] : [];
                $existingById = [];
                foreach ($existingVantages as $ev) {
                    if (is_array($ev) && ! empty($ev['id'])) {
                        $existingById[(string) $ev['id']] = $ev;
                    }
                }
                $next['vantages'] = self::prepareVantagesForStorage($input['vantages'], $existingById);
            }

            $plugin->settings = $next;
            $plugin->save();
            self::$memo = null;

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public static function clearMemo(): void
    {
        self::$memo = null;
    }

    public static function normalizeProtocol(string $proto): string
    {
        $clean = strtolower(trim($proto));

        return in_array($clean, self::PROTOCOLS, true) ? $clean : 'icmp';
    }

    public static function normalizeFrequency(string $freq): string
    {
        $clean = strtolower(trim($freq));

        return in_array($clean, self::FREQUENCIES, true) ? $clean : 'daily';
    }

    public static function normalizeScheduleVantageMode(string $mode): string
    {
        $clean = strtolower(trim($mode));

        return in_array($clean, self::SCHEDULE_VANTAGE_MODES, true) ? $clean : 'auto';
    }

    public static function normalizeStorageDriver(string $driver): string
    {
        $clean = strtolower(trim($driver));

        return in_array($clean, self::STORAGE_DRIVERS, true) ? $clean : 'auto';
    }

    public static function normalizeQueueMode(string $mode): string
    {
        $clean = strtolower(trim($mode));

        return in_array($clean, self::QUEUE_MODES, true) ? $clean : 'sync';
    }

    public static function normalizeQueueDriver(string $driver): string
    {
        $clean = strtolower(trim($driver));

        return in_array($clean, self::QUEUE_DRIVERS, true) ? $clean : 'database';
    }

    /**
     * Get pinned vantage IDs for a specific LibreNMS device (empty array = use auto/default).
     *
     * @return array<int, string>
     */
    public static function getDeviceVantages(int $deviceId): array
    {
        $map = (array) self::get('device_vantages', []);
        $list = $map[(string) $deviceId] ?? $map[$deviceId] ?? [];
        if (! is_array($list)) {
            return [];
        }

        return array_values(array_unique(array_filter(array_map(
            static fn (mixed $v): string => trim((string) $v),
            $list
        ))));
    }

    /**
     * Persist pinned vantage IDs for a specific device in `plugins.settings`.
     *
     * @param array<int, string> $vantageIds
     */
    public static function saveDeviceVantages(int $deviceId, array $vantageIds): bool
    {
        if (! class_exists(Plugin::class)) {
            return false;
        }
        try {
            $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->first();
            if ($plugin === null) {
                return false;
            }
            $settings = is_array($plugin->settings) ? $plugin->settings : [];
            $map = is_array($settings['device_vantages'] ?? null) ? $settings['device_vantages'] : [];

            $clean = array_values(array_unique(array_filter(array_map(
                static fn (mixed $v): string => preg_replace('/[^a-z0-9_-]/i', '', trim((string) $v)) ?: '',
                $vantageIds
            ))));

            if ($clean === []) {
                unset($map[(string) $deviceId]);
            } else {
                $map[(string) $deviceId] = array_slice($clean, 0, 30);
            }

            $settings['device_vantages'] = $map;
            $plugin->settings = $settings;
            $plugin->save();
            self::$memo = null;

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    public static function sanitizeTime(string $time): string
    {
        $clean = trim($time);
        if (preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d$/', $clean)) {
            return $clean;
        }

        return '06:00';
    }

    public static function sanitizeBinary(string $path): string
    {
        $clean = trim($path);
        if ($clean === '' || ! preg_match('#^/[A-Za-z0-9_./-]{1,200}$#', $clean) || str_contains($clean, '..')) {
            return '/usr/bin/mtr';
        }

        return $clean;
    }

    public static function sanitizeDbPath(string $path): string
    {
        $clean = trim($path);
        if ($clean === '' || ! preg_match('#^/[A-Za-z0-9_./-]{1,240}$#', $clean) || str_contains($clean, '..')) {
            return '';
        }

        return $clean;
    }

    /**
     * Sanitize configured External / SaaS / Cloud targets (non-LibreNMS destinations).
     *
     * @param array<int|string, mixed> $raw
     * @return array<int, array{id: string, name: string, target: string, protocol: string, port: int, enabled: bool}>
     */
    public static function sanitizeExternalTargets(array $raw): array
    {
        $clean = [];
        $seen = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? ''));
            $rawTarget = trim((string) ($item['target'] ?? ''));
            if ($rawTarget === '') {
                continue;
            }
            try {
                $target = MtrRunner::validateTarget($rawTarget);
            } catch (Throwable) {
                continue;
            }
            if ($name === '') {
                $name = $target;
            }
            $id = strtolower(preg_replace('/[^a-z0-9_-]/i', '-', trim((string) ($item['id'] ?? $name))) ?: '');
            $id = trim($id, '-');
            if ($id === '' || isset($seen[$id])) {
                $id = 'ext-'.substr(md5($target.'|'.$name), 0, 8);
            }
            if (isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $warnRtt = isset($item['warn_rtt_ms']) && is_numeric($item['warn_rtt_ms']) && (float) $item['warn_rtt_ms'] > 0
                ? round(max(1.0, min(5000.0, (float) $item['warn_rtt_ms'])), 1)
                : null;
            $degLoss = isset($item['degraded_loss_pct']) && is_numeric($item['degraded_loss_pct']) && (float) $item['degraded_loss_pct'] > 0
                ? round(max(0.1, min(100.0, (float) $item['degraded_loss_pct'])), 1)
                : null;
            $clean[] = [
                'id' => substr($id, 0, 48),
                'name' => substr($name, 0, 80),
                'target' => $target,
                'protocol' => self::normalizeProtocol((string) ($item['protocol'] ?? 'icmp')),
                'port' => self::clampInt((int) ($item['port'] ?? 443), 1, 65535),
                'warn_rtt_ms' => $warnRtt,
                'degraded_loss_pct' => $degLoss,
                'enabled' => ! array_key_exists('enabled', $item) || ! empty($item['enabled']),
            ];
            if (count($clean) >= 50) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Built-in reusable enterprise monitoring profiles (Standard WAN, Microsoft 365, SAP, Voice, Video, VPN, OT).
     *
     * @return array<int, array<string, mixed>>
     */
    public static function defaultTestProfiles(): array
    {
        return [
            [
                'id' => 'standard-wan', 'name' => 'Standard WAN', 'purpose' => 'General WAN health',
                'protocol' => 'icmp', 'port' => 443, 'tos' => 0, 'packet_size' => 64, 'count' => 10,
                'schedule' => 'manual', 'vantage' => 'auto', 'targets' => '',
                'warn_rtt_ms' => 120.0, 'degraded_loss_pct' => 5.0, 'retention_days' => 30,
                'exclude_maintenance' => true, 'confirm_repeat' => false, 'max_retries' => 1, 'enabled' => true,
            ],
            [
                'id' => 'microsoft-365', 'name' => 'Microsoft 365', 'purpose' => 'Cloud connectivity',
                'protocol' => 'tcp', 'port' => 443, 'tos' => 0, 'packet_size' => 64, 'count' => 10,
                'schedule' => 'manual', 'vantage' => 'auto', 'targets' => 'outlook.office365.com',
                'warn_rtt_ms' => 100.0, 'degraded_loss_pct' => 3.0, 'retention_days' => 30,
                'exclude_maintenance' => true, 'confirm_repeat' => false, 'max_retries' => 1, 'enabled' => true,
            ],
            [
                'id' => 'sap', 'name' => 'SAP', 'purpose' => 'Business-critical applications',
                'protocol' => 'tcp', 'port' => 3200, 'tos' => 72, 'packet_size' => 64, 'count' => 15,
                'schedule' => 'manual', 'vantage' => 'auto', 'targets' => '',
                'warn_rtt_ms' => 80.0, 'degraded_loss_pct' => 2.0, 'retention_days' => 90,
                'exclude_maintenance' => true, 'confirm_repeat' => true, 'max_retries' => 2, 'enabled' => true,
            ],
            [
                'id' => 'voice', 'name' => 'Voice', 'purpose' => 'Voice path diagnostics',
                'protocol' => 'udp', 'port' => 5060, 'tos' => 184, 'packet_size' => 200, 'count' => 20,
                'schedule' => 'manual', 'vantage' => 'auto', 'targets' => '',
                'warn_rtt_ms' => 60.0, 'degraded_loss_pct' => 1.0, 'retention_days' => 60,
                'exclude_maintenance' => true, 'confirm_repeat' => true, 'max_retries' => 2, 'enabled' => true,
            ],
            [
                'id' => 'video', 'name' => 'Video', 'purpose' => 'Video path diagnostics',
                'protocol' => 'udp', 'port' => 3478, 'tos' => 136, 'packet_size' => 1200, 'count' => 15,
                'schedule' => 'manual', 'vantage' => 'auto', 'targets' => '',
                'warn_rtt_ms' => 90.0, 'degraded_loss_pct' => 2.0, 'retention_days' => 60,
                'exclude_maintenance' => true, 'confirm_repeat' => false, 'max_retries' => 1, 'enabled' => true,
            ],
            [
                'id' => 'vpn', 'name' => 'VPN', 'purpose' => 'MTU troubleshooting',
                'protocol' => 'icmp', 'port' => 443, 'tos' => 0, 'packet_size' => 1400, 'count' => 10,
                'schedule' => 'manual', 'vantage' => 'auto', 'targets' => '',
                'warn_rtt_ms' => 120.0, 'degraded_loss_pct' => 3.0, 'retention_days' => 30,
                'exclude_maintenance' => true, 'confirm_repeat' => false, 'max_retries' => 1, 'enabled' => true,
            ],
            [
                'id' => 'ot', 'name' => 'OT', 'purpose' => 'OT diagnostics',
                'protocol' => 'icmp', 'port' => 502, 'tos' => 128, 'packet_size' => 64, 'count' => 10,
                'schedule' => 'manual', 'vantage' => 'auto', 'targets' => '',
                'warn_rtt_ms' => 25.0, 'degraded_loss_pct' => 1.0, 'retention_days' => 90,
                'exclude_maintenance' => true, 'confirm_repeat' => true, 'max_retries' => 2, 'enabled' => true,
            ],
        ];
    }

    /**
     * Sanitize reusable Named Test Profiles.
     *
     * @param array<int|string, mixed> $raw
     * @return array<int, array<string, mixed>>
     */
    public static function sanitizeTestProfiles(array $raw): array
    {
        $clean = [];
        $seen = [];
        $allowedSchedules = ['manual', 'hourly', 'every_six_hours', 'daily', 'weekly'];

        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $name = substr(trim((string) ($item['name'] ?? '')), 0, 64);
            if ($name === '') {
                continue;
            }
            $id = strtolower(trim((string) preg_replace('/[^a-z0-9_-]/i', '-', (string) ($item['id'] ?? $name)), '-'));
            if ($id === '' || isset($seen[$id])) {
                $id = 'prof-'.substr(md5($name.'|'.count($clean)), 0, 8);
            }
            $seen[$id] = true;

            $sched = strtolower(trim((string) ($item['schedule'] ?? 'manual')));
            if (! in_array($sched, $allowedSchedules, true)) {
                $sched = 'manual';
            }

            $warnRtt = isset($item['warn_rtt_ms']) && is_numeric($item['warn_rtt_ms']) && (float) $item['warn_rtt_ms'] > 0
                ? round(max(1.0, min(5000.0, (float) $item['warn_rtt_ms'])), 1)
                : null;
            $degLoss = isset($item['degraded_loss_pct']) && is_numeric($item['degraded_loss_pct']) && (float) $item['degraded_loss_pct'] > 0
                ? round(max(0.1, min(100.0, (float) $item['degraded_loss_pct'])), 1)
                : null;

            $clean[] = [
                'id' => substr($id, 0, 48),
                'name' => $name,
                'purpose' => substr(trim((string) ($item['purpose'] ?? '')), 0, 120),
                'protocol' => self::normalizeProtocol((string) ($item['protocol'] ?? 'icmp')),
                'port' => self::clampInt((int) ($item['port'] ?? 443), 1, 65535),
                'tos' => self::clampInt((int) ($item['tos'] ?? 0), 0, 255),
                'packet_size' => self::clampInt((int) ($item['packet_size'] ?? 64), 64, 1500),
                'count' => self::clampInt((int) ($item['count'] ?? 10), 3, 50),
                'schedule' => $sched,
                'vantage' => substr(trim((string) ($item['vantage'] ?? 'auto')) ?: 'auto', 0, 48),
                'targets' => substr(trim((string) ($item['targets'] ?? '')), 0, 500),
                'warn_rtt_ms' => $warnRtt,
                'degraded_loss_pct' => $degLoss,
                'retention_days' => self::clampInt((int) ($item['retention_days'] ?? 30), 1, 365),
                'exclude_maintenance' => ! array_key_exists('exclude_maintenance', $item) || ! empty($item['exclude_maintenance']),
                'confirm_repeat' => ! empty($item['confirm_repeat']),
                'max_retries' => self::clampInt((int) ($item['max_retries'] ?? 1), 0, 5),
                'enabled' => ! array_key_exists('enabled', $item) || ! empty($item['enabled']),
            ];
            if (count($clean) >= 40) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Find a configured Named Test Profile by ID or case-insensitive Name.
     *
     * @param array<string, mixed>|null $settings
     * @return array<string, mixed>|null
     */
    public static function findTestProfile(string $nameOrId, ?array $settings = null): ?array
    {
        $needle = strtolower(trim($nameOrId));
        if ($needle === '') {
            return null;
        }
        $cfg = $settings ?? self::all();
        foreach ((array) ($cfg['test_profiles'] ?? []) as $p) {
            if (! is_array($p)) {
                continue;
            }
            if (strtolower((string) ($p['id'] ?? '')) === $needle || strtolower((string) ($p['name'] ?? '')) === $needle) {
                return $p;
            }
        }

        return null;
    }

    /**
     * Sanitize per-Device-Group custom alert thresholds.
     *
     * @param array<int|string, mixed> $raw
     * @return array<int, array{group: string, warn_rtt_ms: float|null, degraded_loss_pct: float|null}>
     */
    public static function sanitizeGroupThresholds(array $raw): array
    {
        $clean = [];
        $seen = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $group = substr(trim((string) ($item['group'] ?? '')), 0, 80);
            if ($group === '') {
                continue;
            }
            $key = strtolower($group);
            if (isset($seen[$key])) {
                continue;
            }
            $warnRtt = isset($item['warn_rtt_ms']) && is_numeric($item['warn_rtt_ms']) && (float) $item['warn_rtt_ms'] > 0
                ? round(max(1.0, min(5000.0, (float) $item['warn_rtt_ms'])), 1)
                : null;
            $degLoss = isset($item['degraded_loss_pct']) && is_numeric($item['degraded_loss_pct']) && (float) $item['degraded_loss_pct'] > 0
                ? round(max(0.1, min(100.0, (float) $item['degraded_loss_pct'])), 1)
                : null;
            if ($warnRtt === null && $degLoss === null) {
                continue;
            }
            $seen[$key] = true;
            $clean[] = [
                'group' => $group,
                'warn_rtt_ms' => $warnRtt,
                'degraded_loss_pct' => $degLoss,
            ];
            if (count($clean) >= 50) {
                break;
            }
        }

        return $clean;
    }

    /**
     * Resolve effective alert thresholds for a device or external target.
     *
     * @param array<string, mixed>|null $settings
     * @return array{warn_rtt_ms: float|null, degraded_loss_pct: float|null}
     */
    public static function resolveThresholds(?int $deviceId, string $target, ?array $settings = null): array
    {
        $cfg = $settings ?? self::all();

        // 1. Check matching External Target override
        $cleanTarget = strtolower(trim($target));
        if ($cleanTarget !== '') {
            foreach ((array) ($cfg['external_targets'] ?? []) as $ext) {
                if (is_array($ext) && strtolower((string) ($ext['target'] ?? '')) === $cleanTarget) {
                    if (! empty($ext['warn_rtt_ms']) || ! empty($ext['degraded_loss_pct'])) {
                        return [
                            'warn_rtt_ms' => isset($ext['warn_rtt_ms']) && is_numeric($ext['warn_rtt_ms']) ? (float) $ext['warn_rtt_ms'] : null,
                            'degraded_loss_pct' => isset($ext['degraded_loss_pct']) && is_numeric($ext['degraded_loss_pct']) ? (float) $ext['degraded_loss_pct'] : null,
                        ];
                    }
                }
            }
        }

        // 2. Check LibreNMS Device Group overrides (strictest matching group wins)
        $groupRules = (array) ($cfg['group_thresholds'] ?? []);
        if ($deviceId !== null && $deviceId > 0 && $groupRules !== [] && class_exists(DB::class)) {
            try {
                $devGroups = DB::table('device_group_device')
                    ->join('device_groups', 'device_groups.id', '=', 'device_group_device.device_group_id')
                    ->where('device_group_device.device_id', $deviceId)
                    ->pluck('device_groups.name')
                    ->all();
                $devGroupSet = array_flip(array_map(static fn ($g): string => strtolower(trim((string) $g)), $devGroups));
                $bestRtt = null;
                $bestLoss = null;
                foreach ($groupRules as $rule) {
                    if (! is_array($rule)) {
                        continue;
                    }
                    if (! isset($devGroupSet[strtolower((string) ($rule['group'] ?? ''))])) {
                        continue;
                    }
                    if (isset($rule['warn_rtt_ms']) && is_numeric($rule['warn_rtt_ms'])) {
                        $v = (float) $rule['warn_rtt_ms'];
                        $bestRtt = $bestRtt === null ? $v : min($bestRtt, $v);
                    }
                    if (isset($rule['degraded_loss_pct']) && is_numeric($rule['degraded_loss_pct'])) {
                        $v = (float) $rule['degraded_loss_pct'];
                        $bestLoss = $bestLoss === null ? $v : min($bestLoss, $v);
                    }
                }
                if ($bestRtt !== null || $bestLoss !== null) {
                    return ['warn_rtt_ms' => $bestRtt, 'degraded_loss_pct' => $bestLoss];
                }
            } catch (Throwable) {
                // Non-fatal
            }
        }

        return ['warn_rtt_ms' => null, 'degraded_loss_pct' => null];
    }

    /**
     * @param array<int|string, mixed> $raw
     * @return array<int, array{id: string, name: string, url: string, secret: string, poller_group: int|null, verify_ssl: bool, enabled: bool}>
     */
    public static function sanitizeVantages(array $raw): array
    {
        $clean = [];
        $seen = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $name = trim((string) ($item['name'] ?? ''));
            $url = rtrim(trim((string) ($item['url'] ?? '')), '/');
            if ($name === '' || $url === '' || ! preg_match('#^https?://#i', $url)) {
                continue;
            }
            $id = strtolower(preg_replace('/[^a-z0-9_-]/i', '-', trim((string) ($item['id'] ?? $name))) ?: '');
            $id = trim($id, '-');
            if ($id === '' || $id === 'local' || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $pgRaw = $item['poller_group'] ?? null;
            $pollerGroup = ($pgRaw !== null && $pgRaw !== '' && is_numeric($pgRaw))
                ? max(0, (int) $pgRaw)
                : null;
            $segment = strtolower(trim((string) ($item['segment'] ?? 'general')));
            if (! array_key_exists($segment, ProbeSecurityPolicy::SEGMENTS)) {
                $segment = 'general';
            }
            $expiresAt = trim((string) ($item['secret_expires_at'] ?? ''));
            if ($expiresAt !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $expiresAt)) {
                $expiresAt = '';
            }
            $rotatedAt = trim((string) ($item['secret_rotated_at'] ?? ''));
            if ($rotatedAt !== '' && ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $rotatedAt)) {
                $rotatedAt = '';
            }
            $clean[] = [
                'id' => substr($id, 0, 48),
                'name' => substr($name, 0, 80),
                'url' => substr($url, 0, 255),
                'secret' => trim((string) ($item['secret'] ?? '')),
                'poller_group' => $pollerGroup,
                'verify_ssl' => ! array_key_exists('verify_ssl', $item) || ! empty($item['verify_ssl']),
                'enabled' => ! array_key_exists('enabled', $item) || ! empty($item['enabled']),
                'segment' => $segment,
                'allowed_roles' => substr(trim((string) ($item['allowed_roles'] ?? '')), 0, 255),
                'allow_cidrs' => substr(trim((string) ($item['allow_cidrs'] ?? '')), 0, 500),
                'deny_cidrs' => substr(trim((string) ($item['deny_cidrs'] ?? '')), 0, 500),
                'secret_expires_at' => $expiresAt,
                'secret_rotated_at' => $rotatedAt,
                'ca_cert_path' => self::sanitizeDbPath((string) ($item['ca_cert_path'] ?? '')),
                'client_cert_path' => self::sanitizeDbPath((string) ($item['client_cert_path'] ?? '')),
                'client_key_path' => self::sanitizeDbPath((string) ($item['client_key_path'] ?? '')),
            ];
            if (count($clean) >= 30) {
                break;
            }
        }

        return $clean;
    }

    /**
     * @param array<int|string, mixed> $stored
     * @return array<int, array{id: string, name: string, url: string, secret: string, verify_ssl: bool, enabled: bool}>
     */
    private static function hydrateVantages(array $stored): array
    {
        $out = [];
        foreach ($stored as $item) {
            if (! is_array($item)) {
                continue;
            }
            $secret = '';
            if (! empty($item['secret_encrypted']) && is_string($item['secret_encrypted'])) {
                $secret = self::decryptSecret($item['secret_encrypted']);
            } elseif (! empty($item['secret']) && is_string($item['secret'])) {
                $secret = trim($item['secret']);
            }
            $item['secret'] = $secret;
            $out[] = $item;
        }

        return self::sanitizeVantages($out);
    }

    /**
     * @param array<int|string, mixed> $raw
     * @param array<string, array<string, mixed>> $existingById
     * @return array<int, array<string, mixed>>
     */
    private static function prepareVantagesForStorage(array $raw, array $existingById): array
    {
        $sanitized = self::sanitizeVantages($raw);
        $stored = [];
        foreach ($sanitized as $v) {
            $enc = '';
            $rotatedAt = (string) ($existingById[$v['id']]['secret_rotated_at'] ?? $v['secret_rotated_at'] ?? '');
            if ($v['secret'] !== '') {
                $enc = self::encryptSecret($v['secret']);
                $rotatedAt = gmdate('Y-m-d');
            } elseif (! empty($existingById[$v['id']]['secret_encrypted'])) {
                $enc = (string) $existingById[$v['id']]['secret_encrypted'];
            }
            $stored[] = [
                'id' => $v['id'],
                'name' => $v['name'],
                'url' => $v['url'],
                'secret_encrypted' => $enc,
                'poller_group' => $v['poller_group'],
                'verify_ssl' => $v['verify_ssl'],
                'enabled' => $v['enabled'],
                'segment' => $v['segment'],
                'allowed_roles' => $v['allowed_roles'],
                'allow_cidrs' => $v['allow_cidrs'],
                'deny_cidrs' => $v['deny_cidrs'],
                'secret_expires_at' => $v['secret_expires_at'],
                'secret_rotated_at' => $rotatedAt,
                'ca_cert_path' => $v['ca_cert_path'],
                'client_cert_path' => $v['client_cert_path'],
                'client_key_path' => $v['client_key_path'],
            ];
        }

        return $stored;
    }

    public static function clampInt(int $value, int $min, int $max): int
    {
        return max($min, min($max, $value));
    }

    /**
     * Safe LibreNMS admin / plugin.admin check compatible with LibreNMS 25.x & 26.x
     * (App\Models\User does not define isAdmin()).
     */
    public static function isAdminUser(?object $user = null): bool
    {
        try {
            if ($user !== null && property_exists($user, 'exists') && $user->exists) {
                if (class_exists(Gate::class) && Gate::forUser($user)->allows('plugin.admin')) {
                    return true;
                }
                if (method_exists($user, 'hasRole') && $user->hasRole('admin')) {
                    return true;
                }
                if (method_exists($user, 'can') && ($user->can('plugin.admin') || $user->can('global-admin'))) {
                    return true;
                }

                return false;
            }

            if (class_exists(Gate::class) && Gate::allows('plugin.admin')) {
                return true;
            }
            if ($user !== null) {
                if (method_exists($user, 'hasRole') && $user->hasRole('admin')) {
                    return true;
                }
                if (method_exists($user, 'can') && ($user->can('plugin.admin') || $user->can('global-admin'))) {
                    return true;
                }
            }
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    /**
     * Fetch LibreNMS device groups for the Settings UI picker.
     *
     * @return array<int, array{id: int, name: string}>
     */
    public static function availableDeviceGroups(): array
    {
        if (! class_exists(DB::class)) {
            return [];
        }
        try {
            $rows = DB::table('device_groups')
                ->orderBy('name')
                ->get(['id', 'name']);

            $out = [];
            foreach ($rows as $r) {
                $out[] = [
                    'id' => (int) $r->id,
                    'name' => (string) $r->name,
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Resolve LibreNMS device IDs belonging to a Device Group (by exact name or numeric ID).
     *
     * @return array<int, int>
     */
    public static function deviceIdsForGroup(string $group): array
    {
        $clean = trim($group);
        if ($clean === '' || ! class_exists(DB::class)) {
            return [];
        }
        try {
            $q = DB::table('device_group_device')
                ->join('device_groups', 'device_groups.id', '=', 'device_group_device.device_group_id');
            if (ctype_digit($clean)) {
                $q->where('device_groups.id', (int) $clean);
            } else {
                $q->where('device_groups.name', $clean);
            }

            return array_values(array_map('intval', $q->pluck('device_group_device.device_id')->all()));
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Check whether a LibreNMS device is currently inside an active Scheduled Maintenance window
     * (via LibreNMS `alert_schedule` + `alert_schedulables` tables).
     */
    public static function isDeviceInMaintenance(?int $deviceId): bool
    {
        if ($deviceId === null || $deviceId <= 0 || ! class_exists(DB::class)) {
            return false;
        }
        try {
            $now = gmdate('Y-m-d H:i:s');
            $activeSchedules = DB::table('alert_schedule')
                ->where('start', '<=', $now)
                ->where('end', '>=', $now)
                ->pluck('schedule_id')
                ->all();

            if ($activeSchedules === []) {
                return false;
            }

            $direct = DB::table('alert_schedulables')
                ->whereIn('schedule_id', $activeSchedules)
                ->where('alert_schedulable_type', 'device')
                ->where('alert_schedulable_id', $deviceId)
                ->exists();
            if ($direct) {
                return true;
            }

            $groupIds = DB::table('device_group_device')
                ->where('device_id', $deviceId)
                ->pluck('device_group_id')
                ->all();

            if ($groupIds !== []) {
                $byGroup = DB::table('alert_schedulables')
                    ->whereIn('schedule_id', $activeSchedules)
                    ->where('alert_schedulable_type', 'device_group')
                    ->whereIn('alert_schedulable_id', $groupIds)
                    ->exists();
                if ($byGroup) {
                    return true;
                }
            }

            return false;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Fetch active LibreNMS devices for the Settings UI picker.
     *
     * @return array<int, array{device_id: int, hostname: string, label: string}>
     */
    public static function availableDevices(int $limit = 1000): array
    {
        if (! class_exists(DB::class)) {
            return [];
        }
        try {
            $rows = DB::table('devices')
                ->where('disabled', 0)
                ->orderBy('hostname')
                ->limit($limit)
                ->get(['device_id', 'hostname', 'display']);

            $out = [];
            foreach ($rows as $r) {
                $host = (string) $r->hostname;
                $disp = trim((string) ($r->display ?? ''));
                $out[] = [
                    'device_id' => (int) $r->device_id,
                    'hostname' => $host,
                    'label' => ($disp !== '' && $disp !== $host) ? "{$disp} ({$host})" : $host,
                ];
            }

            return $out;
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * Build a self-contained, air-gapped install script for remote pollers
     * embedding the exact local `probe/mtr-probe.py` and systemd unit (no GitHub access needed).
     */
    public static function probeInstallScript(): string
    {
        $pkgRoot = dirname(__DIR__, 2);
        $probePy = is_file($pkgRoot.'/probe/mtr-probe.py')
            ? rtrim((string) file_get_contents($pkgRoot.'/probe/mtr-probe.py'))
            : '# probe/mtr-probe.py not found in package';
        $serviceUnit = is_file($pkgRoot.'/deploy/librenms-mtr-probe.service')
            ? rtrim((string) file_get_contents($pkgRoot.'/deploy/librenms-mtr-probe.service'))
            : '# deploy/librenms-mtr-probe.service not found in package';
        $probeSha = hash('sha256', $probePy."\n");
        $svcSha = hash('sha256', $serviceUnit."\n");

        return <<<BASH
# 1. Install mtr-tiny (or: sudo dnf install -y mtr on RHEL/Rocky)
sudo apt-get update && sudo apt-get install -y mtr-tiny

# 2. Create dedicated unprivileged service account (never runs as nobody)
id -u librenms-mtr-probe >/dev/null 2>&1 || sudo useradd --system --no-create-home --shell /usr/sbin/nologin librenms-mtr-probe
sudo mkdir -p /opt/librenms-mtr-probe /var/log/librenms-mtr-probe
sudo chown librenms-mtr-probe:librenms-mtr-probe /var/log/librenms-mtr-probe

# 3. Write version-pinned probe agent & hardened systemd service (offline / air-gapped)
cat <<'MTR_PROBE_EOF' | sudo tee /opt/librenms-mtr-probe/mtr-probe.py > /dev/null
{$probePy}
MTR_PROBE_EOF
echo "{$probeSha}  /opt/librenms-mtr-probe/mtr-probe.py" | sha256sum -c -
sudo chmod 755 /opt/librenms-mtr-probe/mtr-probe.py

cat <<'MTR_SVC_EOF' | sudo tee /etc/systemd/system/librenms-mtr-probe.service > /dev/null
{$serviceUnit}
MTR_SVC_EOF
echo "{$svcSha}  /etc/systemd/system/librenms-mtr-probe.service" | sha256sum -c -

# 4. Generate a unique per-probe HMAC secret (90-day expiry recommended) and start the service
SECRET=$(openssl rand -hex 32)
cat <<EOF | sudo tee /etc/default/librenms-mtr-probe > /dev/null
MTR_PROBE_SECRET=\${SECRET}
MTR_PROBE_REQUIRE_NONCE=1
MTR_PROBE_AUDIT_LOG=/var/log/librenms-mtr-probe/audit.log
# Optional HTTPS + Mutual TLS (recommended for enterprise / OT):
# MTR_PROBE_TLS_CERT=/etc/librenms-mtr-probe/server.crt
# MTR_PROBE_TLS_KEY=/etc/librenms-mtr-probe/server.key
# MTR_PROBE_TLS_CLIENT_CA=/etc/librenms-mtr-probe/client-ca.crt
# Optional target CIDR restrictions on this probe:
# MTR_PROBE_ALLOW_CIDRS=10.0.0.0/8,192.168.0.0/16
# MTR_PROBE_DENY_CIDRS=127.0.0.0/8,169.254.0.0/16,::1/128
# Optional secret rotation / expiration:
# MTR_PROBE_SECRET_PREVIOUS=
# MTR_PROBE_SECRET_EXPIRES_AT=
EOF
sudo chown root:librenms-mtr-probe /etc/default/librenms-mtr-probe
sudo chmod 640 /etc/default/librenms-mtr-probe
sudo systemctl daemon-reload && sudo systemctl enable --now librenms-mtr-probe

# 5. Verify health & print the unique secret to paste into LibreNMS
curl -s http://127.0.0.1:8765/health && echo ""
echo "Unique probe secret to paste in LibreNMS: \${SECRET}"
BASH;
    }

    private static function cfg(string $key, mixed $default): mixed
    {
        if (function_exists('config')) {
            try {
                return config($key, $default);
            } catch (Throwable) {
                return $default;
            }
        }

        return $default;
    }

    /** @return array<string, mixed> */
    private static function readRawDbSettings(): array
    {
        if (! class_exists(Plugin::class)) {
            return [];
        }
        try {
            $plugin = Plugin::query()->where('plugin_name', self::PLUGIN_NAME)->first(['settings']);
            if ($plugin !== null && is_array($plugin->settings)) {
                return $plugin->settings;
            }
        } catch (Throwable) {
            // Fall back to .env/defaults outside Laravel/DB.
        }

        return [];
    }

    private static function encryptSecret(string $plain): string
    {
        if (class_exists(Crypt::class)) {
            try {
                return Crypt::encryptString($plain);
            } catch (Throwable) {
                return '';
            }
        }

        return '';
    }

    private static function decryptSecret(string $cipher): string
    {
        if (class_exists(Crypt::class)) {
            try {
                return Crypt::decryptString($cipher);
            } catch (Throwable) {
                return '';
            }
        }

        return '';
    }
}

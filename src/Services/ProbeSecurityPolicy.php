<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Centralized security policy enforcement for LibreNMS-MTR:
 *  - Global & per-probe CIDR allowlists / denylists (IPv4 & IPv6)
 *  - Per-probe RBAC (authorized LibreNMS roles / usernames) & network segmentation
 *  - Mandatory unique per-probe HMAC secret & credential expiration checks
 *  - Multi-dimensional rate limiting (per-user, per-probe, per-target, global)
 *  - Structured JSONL audit trail (user, target, probe, parameters, outcome)
 */
final class ProbeSecurityPolicy
{
    public const SEGMENTS = [
        'general' => 'General',
        'corporate_it' => 'Corporate IT',
        'wan_backbone' => 'WAN Backbone',
        'datacenter' => 'Datacenter',
        'internal_ot' => 'Internal OT',
        'internet_facing' => 'Internet-Facing',
    ];

    /**
     * Parse a comma/newline-separated list of IPv4/IPv6 CIDR blocks or single IPs.
     *
     * @return array<int, string>
     */
    public static function parseCidrList(string $raw): array
    {
        $parts = preg_split('/[\s,;]+/', trim($raw)) ?: [];
        $clean = [];
        foreach ($parts as $part) {
            $token = trim($part);
            if ($token === '') {
                continue;
            }
            if (self::isValidCidr($token)) {
                $clean[] = $token;
            }
        }

        return array_values(array_unique($clean));
    }

    public static function isValidCidr(string $cidr): bool
    {
        if (filter_var($cidr, FILTER_VALIDATE_IP) !== false) {
            return true;
        }
        $parts = explode('/', $cidr, 2);
        if (count($parts) !== 2 || ! ctype_digit($parts[1])) {
            return false;
        }
        $ip = $parts[0];
        $prefix = (int) $parts[1];
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            return $prefix >= 0 && $prefix <= 32;
        }
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return $prefix >= 0 && $prefix <= 128;
        }

        return false;
    }

    /**
     * Check whether an IPv4 or IPv6 address belongs to a CIDR block (or exact IP).
     */
    public static function ipMatchesCidr(string $ip, string $cidr): bool
    {
        $ipBin = @inet_pton($ip);
        if ($ipBin === false) {
            return false;
        }

        $parts = explode('/', $cidr, 2);
        $netBin = @inet_pton($parts[0]);
        if ($netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        $prefix = count($parts) === 2 && ctype_digit($parts[1]) ? (int) $parts[1] : $maxBits;
        if ($prefix < 0 || $prefix > $maxBits) {
            return false;
        }
        if ($prefix === 0) {
            return true;
        }

        $fullBytes = intdiv($prefix, 8);
        $remBits = $prefix % 8;

        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) {
            return false;
        }
        if ($remBits > 0) {
            $mask = (0xFF << (8 - $remBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($netBin[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }

    /**
     * Enforce global and per-vantage CIDR allowlists and denylists for a target.
     *
     * @param array<string, mixed>|null $vantage
     * @param array<string, mixed>|null $settings
     * @param callable|null $resolver Optional fn(string $host): array<int, string> for testing
     */
    public static function assertTargetAllowed(
        string $target,
        ?array $vantage = null,
        ?array $settings = null,
        ?callable $resolver = null
    ): void {
        $cfg = $settings ?? SettingsStore::all();

        $globalDeny = self::parseCidrList((string) ($cfg['target_deny_cidrs'] ?? ''));
        $globalAllow = self::parseCidrList((string) ($cfg['target_allow_cidrs'] ?? ''));
        $probeDeny = $vantage !== null ? self::parseCidrList((string) ($vantage['deny_cidrs'] ?? '')) : [];
        $probeAllow = $vantage !== null ? self::parseCidrList((string) ($vantage['allow_cidrs'] ?? '')) : [];

        $denyList = array_values(array_unique(array_merge($globalDeny, $probeDeny)));
        if ($denyList === [] && $globalAllow === [] && $probeAllow === []) {
            return;
        }

        $ips = self::resolveTargetIps($target, $resolver);
        if ($ips === []) {
            if ($globalAllow !== [] || $probeAllow !== []) {
                throw new RuntimeException("Target '{$target}' could not be resolved to verify against CIDR allowlist.");
            }

            return;
        }

        foreach ($ips as $ip) {
            foreach ($denyList as $cidr) {
                if (self::ipMatchesCidr($ip, $cidr)) {
                    throw new RuntimeException("Target '{$target}' ({$ip}) is blocked by CIDR denylist ({$cidr}).");
                }
            }
            if ($globalAllow !== []) {
                $okGlobal = false;
                foreach ($globalAllow as $cidr) {
                    if (self::ipMatchesCidr($ip, $cidr)) {
                        $okGlobal = true;
                        break;
                    }
                }
                if (! $okGlobal) {
                    throw new RuntimeException("Target '{$target}' ({$ip}) is outside the permitted global CIDR allowlist.");
                }
            }
            if ($probeAllow !== []) {
                $okProbe = false;
                foreach ($probeAllow as $cidr) {
                    if (self::ipMatchesCidr($ip, $cidr)) {
                        $okProbe = true;
                        break;
                    }
                }
                if (! $okProbe) {
                    $probeLabel = (string) ($vantage['name'] ?? $vantage['id'] ?? 'probe');
                    throw new RuntimeException("Target '{$target}' ({$ip}) is not permitted for probe '{$probeLabel}' CIDR allowlist.");
                }
            }
        }
    }

    /**
     * Check whether a LibreNMS user is authorized to use a specific remote vantage.
     * Admins always have access. Non-admins must match `allowed_roles` if configured.
     *
     * @param array<string, mixed> $vantage
     */
    public static function canUserAccessVantage(?object $user, array $vantage): bool
    {
        $rawRoles = trim((string) ($vantage['allowed_roles'] ?? ''));
        if ($rawRoles === '') {
            return true;
        }

        if ($user === null) {
            return false;
        }

        if (SettingsStore::isAdminUser($user)) {
            return true;
        }

        $allowed = array_values(array_filter(array_map(
            static fn (string $r): string => strtolower(trim($r)),
            preg_split('/[\s,;]+/', $rawRoles) ?: []
        )));
        if ($allowed === []) {
            return true;
        }

        $username = strtolower(trim((string) ($user->username ?? '')));
        if ($username !== '' && in_array($username, $allowed, true)) {
            return true;
        }

        foreach ($allowed as $role) {
            try {
                if (method_exists($user, 'hasRole') && $user->hasRole($role)) {
                    return true;
                }
            } catch (Throwable) {
                // Ignore role lookup errors
            }
        }

        return false;
    }

    /**
     * Detect remote vantages sharing the same HMAC secret (violates mandatory unique secret per probe).
     *
     * @param array<int, array<string, mixed>> $vantages
     * @return array<int, string> Vantage IDs that share a duplicate secret
     */
    public static function findDuplicateSecrets(array $vantages): array
    {
        $byHash = [];
        foreach ($vantages as $v) {
            if (! is_array($v)) {
                continue;
            }
            $secret = trim((string) ($v['secret'] ?? ''));
            $id = (string) ($v['id'] ?? '');
            if ($secret === '' || $id === '') {
                continue;
            }
            $h = hash('sha256', $secret);
            $byHash[$h][] = $id;
        }

        $dups = [];
        foreach ($byHash as $ids) {
            if (count($ids) > 1) {
                foreach ($ids as $id) {
                    $dups[] = $id;
                }
            }
        }

        return array_values(array_unique($dups));
    }

    /**
     * Check whether a probe secret's configured expiration date has passed.
     */
    public static function isSecretExpired(?string $expiresAt, ?int $now = null): bool
    {
        $raw = trim((string) ($expiresAt ?? ''));
        if ($raw === '') {
            return false;
        }
        $cur = $now ?? time();
        if (ctype_digit($raw)) {
            return $cur > (int) $raw;
        }
        $ts = preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)
            ? strtotime($raw.' 23:59:59 UTC')
            : strtotime($raw);
        if ($ts === false) {
            return false;
        }

        return $cur > $ts;
    }

    /**
     * Days remaining until secret expiry (negative if already expired, null if no expiry set).
     */
    public static function daysUntilExpiry(?string $expiresAt, ?int $now = null): ?int
    {
        $raw = trim((string) ($expiresAt ?? ''));
        if ($raw === '') {
            return null;
        }
        $cur = $now ?? time();
        $ts = ctype_digit($raw)
            ? (int) $raw
            : (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw) ? strtotime($raw.' 23:59:59 UTC') : strtotime($raw));
        if ($ts === false) {
            return null;
        }

        return (int) floor(($ts - $cur) / 86400);
    }

    /**
     * Enforce multi-dimensional rate limits: per-user, per-probe, per-target, and global.
     *
     * @param array<string, mixed>|null $settings
     */
    public static function assertRateLimits(
        string $userKey,
        string $vantageId,
        string $target,
        bool $isLiveTick = false,
        ?array $settings = null,
        ?callable $counterFn = null
    ): void {
        $cfg = $settings ?? SettingsStore::all();
        $bucket = gmdate('YmdHi');

        $limits = [
            'user' => [
                'key' => ($isLiveTick ? 'mtr_rl_live_u_' : 'mtr_rl_u_').sha1($userKey).'_'.$bucket,
                'limit' => $isLiveTick ? 120 : SettingsStore::clampInt((int) ($cfg['rate_limit_per_minute'] ?? 15), 1, 300),
                'label' => 'Per-user',
            ],
            'probe' => [
                'key' => ($isLiveTick ? 'mtr_rl_live_p_' : 'mtr_rl_p_').sha1($vantageId).'_'.$bucket,
                'limit' => $isLiveTick ? 240 : SettingsStore::clampInt((int) ($cfg['rate_limit_per_probe'] ?? 60), 1, 600),
                'label' => "Per-probe ({$vantageId})",
            ],
            'target' => [
                'key' => ($isLiveTick ? 'mtr_rl_live_t_' : 'mtr_rl_t_').sha1(strtolower(trim($target))).'_'.$bucket,
                'limit' => $isLiveTick ? 120 : SettingsStore::clampInt((int) ($cfg['rate_limit_per_target'] ?? 20), 1, 300),
                'label' => "Per-target ({$target})",
            ],
            'global' => [
                'key' => ($isLiveTick ? 'mtr_rl_live_g_' : 'mtr_rl_g_').$bucket,
                'limit' => $isLiveTick ? 600 : SettingsStore::clampInt((int) ($cfg['rate_limit_global'] ?? 120), 1, 2000),
                'label' => 'Global',
            ],
        ];

        foreach ($limits as $dim => $spec) {
            if ($dim === 'target' && trim($target) === '') {
                continue;
            }
            $hits = self::incrementCounter($spec['key'], $counterFn);
            if ($hits > $spec['limit']) {
                throw new RuntimeException("{$spec['label']} rate limit exceeded ({$spec['limit']} MTR runs/minute). Please wait a moment.");
            }
        }
    }

    /**
     * Write a structured audit record to the plugin JSONL audit log and Laravel Log.
     *
     * @param array<string, mixed> $entry
     */
    public static function recordAudit(array $entry, ?string $auditLogPath = null): void
    {
        $record = array_merge([
            'timestamp' => gmdate('c'),
            'event' => 'mtr_execution',
            'request_id' => '',
            'user' => 'system',
            'target' => '',
            'vantage_id' => 'local',
            'segment' => 'general',
            'protocol' => 'icmp',
            'count' => 10,
            'outcome' => 'ok',
            'reason' => '',
            'duration_ms' => 0,
        ], $entry);

        $line = json_encode($record, JSON_UNESCAPED_SLASHES);
        if ($line === false) {
            return;
        }

        $path = $auditLogPath ?? self::defaultAuditLogPath();
        if ($path !== '') {
            try {
                $dir = dirname($path);
                if (! is_dir($dir)) {
                    @mkdir($dir, 0750, true);
                }
                @file_put_contents($path, $line."\n", FILE_APPEND | LOCK_EX);
            } catch (Throwable) {
                // Non-fatal
            }
        }

        if (class_exists(Log::class)) {
            try {
                Log::info('librenms-mtr.audit', $record);
            } catch (Throwable) {
                // Non-fatal outside Laravel
            }
        }
    }

    public static function defaultAuditLogPath(): string
    {
        if (function_exists('storage_path')) {
            try {
                return storage_path('app/librenms-mtr/audit.log');
            } catch (Throwable) {
                // Fallback below
            }
        }

        return sys_get_temp_dir().'/librenms-mtr-audit.log';
    }

    /**
     * @param callable|null $resolver
     * @return array<int, string>
     */
    private static function resolveTargetIps(string $target, ?callable $resolver = null): array
    {
        if (filter_var($target, FILTER_VALIDATE_IP) !== false) {
            return [$target];
        }
        if ($resolver !== null) {
            return array_values(array_filter((array) $resolver($target), static fn (mixed $ip): bool => is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) !== false));
        }

        $ips = [];
        $v4 = @gethostbynamel($target);
        if (is_array($v4)) {
            foreach ($v4 as $ip) {
                if (filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                    $ips[] = $ip;
                }
            }
        }
        if (function_exists('dns_get_record')) {
            $aaaa = @dns_get_record($target, DNS_AAAA);
            if (is_array($aaaa)) {
                foreach ($aaaa as $rec) {
                    if (! empty($rec['ipv6']) && filter_var((string) $rec['ipv6'], FILTER_VALIDATE_IP) !== false) {
                        $ips[] = (string) $rec['ipv6'];
                    }
                }
            }
        }

        return array_values(array_unique($ips));
    }

    private static function incrementCounter(string $key, ?callable $counterFn = null): int
    {
        if ($counterFn !== null) {
            return (int) $counterFn($key);
        }
        if (! class_exists(Cache::class)) {
            return 1;
        }
        try {
            $hits = (int) Cache::get($key, 0) + 1;
            Cache::put($key, $hits, 65);

            return $hits;
        } catch (Throwable) {
            return 1;
        }
    }
}

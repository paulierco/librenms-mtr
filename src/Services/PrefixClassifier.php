<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use RuntimeException;

/**
 * Custom IP Prefix Classification & On-Premises Nautobot Prefix Import Engine.
 *
 * Performs longest-prefix-match (LPM) CIDR classification for internal IPv4/IPv6
 * networks (e.g. Datacenter, Corporate LAN, OT infrastructure, WAN transit,
 * Management network) with zero internet dependency.
 */
final class PrefixClassifier
{
    /**
     * Classify an IPv4 or IPv6 address against a list of CIDR rules using longest-prefix match.
     *
     * @param array<int, array<string, mixed>> $rules
     * @return array{prefix: string, classification: string, location: string, source: string}|null
     */
    public static function classify(string $ip, array $rules): ?array
    {
        $cleanIp = trim($ip);
        if ($cleanIp === '' || filter_var($cleanIp, FILTER_VALIDATE_IP) === false || $rules === []) {
            return null;
        }

        $best = null;
        $bestMask = -1;

        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }
            $cidr = trim((string) ($rule['prefix'] ?? ''));
            $label = trim((string) ($rule['classification'] ?? ''));
            if ($cidr === '' || $label === '') {
                continue;
            }
            if (! ProbeSecurityPolicy::ipMatchesCidr($cleanIp, $cidr)) {
                continue;
            }

            $mask = self::cidrMaskLength($cidr);
            if ($mask > $bestMask) {
                $bestMask = $mask;
                $best = [
                    'prefix' => $cidr,
                    'classification' => $label,
                    'location' => trim((string) ($rule['location'] ?? '')),
                    'source' => trim((string) ($rule['source'] ?? 'manual')) ?: 'manual',
                ];
            }
        }

        return $best;
    }

    /**
     * Parse human-editable prefix lines:
     *   10.10.0.0/16 | Datacenter
     *   10.30.0.0/16 | OT infrastructure | Plant 01
     *
     * @return array<int, array{prefix: string, classification: string, location: string, source: string}>
     */
    public static function parseTextRules(string $text, string $source = 'manual'): array
    {
        $out = [];
        $seen = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            $parts = array_map('trim', preg_split('/\s*[\|,=]\s*/', $line, 3) ?: []);
            $cidr = $parts[0] ?? '';
            $label = $parts[1] ?? '';
            $loc = $parts[2] ?? '';
            if ($cidr === '' || $label === '' || ! str_contains($cidr, '/')) {
                continue;
            }
            [$net, $mask] = explode('/', $cidr, 2);
            if (filter_var($net, FILTER_VALIDATE_IP) === false || ! ctype_digit($mask)) {
                continue;
            }
            if (isset($seen[$cidr])) {
                continue;
            }
            $seen[$cidr] = true;
            $out[] = [
                'prefix' => $cidr,
                'classification' => substr($label, 0, 80),
                'location' => substr($loc, 0, 80),
                'source' => $source,
            ];
        }

        return $out;
    }

    /**
     * Format prefix rules back to human-readable lines for the Settings textarea.
     *
     * @param array<int, array<string, mixed>> $rules
     */
    public static function formatRulesToText(array $rules): string
    {
        $lines = [];
        foreach ($rules as $r) {
            if (! is_array($r) || empty($r['prefix']) || empty($r['classification'])) {
                continue;
            }
            $loc = trim((string) ($r['location'] ?? ''));
            $lines[] = $r['prefix'].' | '.$r['classification'].($loc !== '' ? ' | '.$loc : '');
        }

        return implode("\n", $lines);
    }

    /**
     * Convert Nautobot `/api/ipam/prefixes/` JSON payload into normalized prefix classification rules.
     *
     * @param array<string, mixed> $payload Decoded Nautobot API response
     * @return array<int, array{prefix: string, classification: string, location: string, source: string}>
     */
    public static function parseNautobotPayload(array $payload): array
    {
        $results = is_array($payload['results'] ?? null) ? $payload['results'] : [];
        $out = [];
        $seen = [];

        foreach ($results as $row) {
            if (! is_array($row)) {
                continue;
            }
            $cidr = trim((string) ($row['prefix'] ?? ''));
            if ($cidr === '' || ! str_contains($cidr, '/') || isset($seen[$cidr])) {
                continue;
            }
            $roleName = is_array($row['role'] ?? null) ? trim((string) ($row['role']['name'] ?? '')) : '';
            $desc = trim((string) ($row['description'] ?? ''));
            $typeLabel = is_array($row['type'] ?? null) ? trim((string) ($row['type']['label'] ?? '')) : trim((string) ($row['type'] ?? ''));
            $classification = $roleName !== '' ? $roleName : ($desc !== '' ? $desc : $typeLabel);
            if ($classification === '') {
                continue;
            }

            $location = '';
            if (is_array($row['location'] ?? null) && ! empty($row['location']['name'])) {
                $location = trim((string) $row['location']['name']);
            } elseif (is_array($row['locations'] ?? null) && isset($row['locations'][0]['name'])) {
                $location = trim((string) $row['locations'][0]['name']);
            } elseif (is_array($row['site'] ?? null) && ! empty($row['site']['name'])) {
                $location = trim((string) $row['site']['name']);
            }

            $seen[$cidr] = true;
            $out[] = [
                'prefix' => $cidr,
                'classification' => substr($classification, 0, 80),
                'location' => substr($location, 0, 80),
                'source' => 'nautobot',
            ];
        }

        return $out;
    }

    /**
     * Fetch IPAM prefix classifications from an internal on-premises Nautobot instance.
     *
     * @return array<int, array{prefix: string, classification: string, location: string, source: string}>
     */
    public static function importFromNautobot(string $baseUrl, string $apiToken, bool $verifySsl = true, int $limit = 500): array
    {
        $base = rtrim(trim($baseUrl), '/');
        if ($base === '' || ! preg_match('#^https?://#i', $base)) {
            throw new RuntimeException('Nautobot URL must start with http:// or https://.');
        }
        if (trim($apiToken) === '') {
            throw new RuntimeException('Nautobot API token is required.');
        }

        $url = $base.'/api/ipam/prefixes/?limit='.max(10, min(2000, $limit));
        $ch = curl_init($url);
        if ($ch === false) {
            throw new RuntimeException('Failed to initialize HTTP client for Nautobot.');
        }

        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER => [
                'Authorization: Token '.trim($apiToken),
                'Accept: application/json',
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 20,
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_SSL_VERIFYPEER => $verifySsl,
            CURLOPT_SSL_VERIFYHOST => $verifySsl ? 2 : 0,
        ]);

        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err = curl_error($ch);

        if ($resp === false) {
            throw new RuntimeException("Nautobot unreachable: {$err}");
        }
        if ($code < 200 || $code >= 300) {
            throw new RuntimeException("Nautobot returned HTTP {$code}: ".substr((string) $resp, 0, 180));
        }

        $decoded = json_decode((string) $resp, true);
        if (! is_array($decoded)) {
            throw new RuntimeException('Invalid JSON response from Nautobot IPAM API.');
        }

        return self::parseNautobotPayload($decoded);
    }

    private static function cidrMaskLength(string $cidr): int
    {
        $parts = explode('/', $cidr, 2);

        return isset($parts[1]) && ctype_digit($parts[1]) ? (int) $parts[1] : 0;
    }
}

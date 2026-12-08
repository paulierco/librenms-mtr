<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Enriches MTR hop IPs with:
 *  - LibreNMS inventory matches (devices, ipv4_addresses, ipv6_addresses)
 *  - Private/Internal vs ISP/Public classification
 *  - Cached ASN lookup for public IPs (Team Cymru DNS)
 */
final class HopEnricher
{
    /** @var array<string, array{asn: string, org: string}> */
    private static array $asnCache = [];

    /**
     * Enrich an array of parsed hops in place and compute internal/ISP counts.
     *
     * @param array<int, array<string, mixed>> $hops
     * @return array{hops: array<int, array<string, mixed>>, internal_count: int, isp_count: int}
     */
    public function enrich(array $hops, ?bool $enrichLibrenms = null, ?bool $enrichAsn = null, ?array $prefixRules = null, ?bool $offlineMode = null): array
    {
        $isOffline = $offlineMode ?? (bool) SettingsStore::get('offline_mode', false);
        $useLibrenms = $enrichLibrenms ?? (bool) SettingsStore::get('enrich_librenms', true);
        // Offline enterprise mode strictly disables all external ASN / DNS intelligence lookups
        $useAsn = $isOffline ? false : ($enrichAsn ?? (bool) SettingsStore::get('enrich_asn', true));
        $rules = $prefixRules ?? (array) SettingsStore::get('prefix_classifications', []);

        $ips = [];
        foreach ($hops as $h) {
            $ip = trim((string) ($h['ip'] ?? ''));
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
                $ips[$ip] = true;
            }
        }

        $deviceMap = $useLibrenms && $ips !== [] ? $this->lookupLibrenmsDevices(array_keys($ips)) : [];

        $internalCount = 0;
        $ispCount = 0;

        foreach ($hops as &$hop) {
            $ip = trim((string) ($hop['ip'] ?? ''));

            if ($hop['is_timeout'] || $ip === '') {
                $hop['kind'] = 'timeout';
                $hop['owner_label'] = 'No response (ICMP filtered / timeout)';
                $hop['device_id'] = null;
                $hop['device_hostname'] = null;
                $hop['device_status'] = null;
                $hop['asn'] = null;
                continue;
            }

            $prefixMatch = PrefixClassifier::classify($ip, $rules);
            if ($prefixMatch !== null) {
                $hop['prefix_classification'] = $prefixMatch['classification'];
                $hop['prefix_cidr'] = $prefixMatch['prefix'];
                $hop['prefix_location'] = $prefixMatch['location'];
                $hop['prefix_source'] = $prefixMatch['source'];
            }

            if (isset($deviceMap[$ip])) {
                $dev = $deviceMap[$ip];
                $hop['kind'] = 'internal';
                $hop['device_id'] = (int) $dev['device_id'];
                $hop['device_hostname'] = (string) $dev['hostname'];
                $hop['librenms_device_id'] = (int) $dev['device_id'];
                $hop['librenms_hostname'] = (string) $dev['hostname'];
                $hop['port_id'] = $dev['port_id'] ?? null;
                $hop['librenms_interface'] = (string) ($dev['ifName'] ?? '');
                $hop['interface_mapping'] = (string) ($dev['mapping'] ?? 'inferred');
                $hop['device_status'] = (int) $dev['status'];
                $ifSuffix = $hop['librenms_interface'] !== '' ? ' · '.$hop['librenms_interface'] : '';
                $pfxSuffix = $prefixMatch !== null ? ' · '.$prefixMatch['classification'] : '';
                $hop['owner_label'] = 'LibreNMS: '.$dev['hostname'].$ifSuffix.$pfxSuffix;
                $hop['asn'] = null;

                // Automatically correlate LibreNMS interface & device metrics when hop shows degradation
                $hopDegraded = (float) ($hop['loss'] ?? 0.0) >= 1.0
                    || ! empty($hop['latency_spike'])
                    || in_array((string) ($hop['loss_classification'] ?? ''), ['suspected_forwarding_loss_origin', 'loss_origin', 'mixed_forwarding_and_icmp_loss', 'loss_propagated'], true);
                if ($hopDegraded) {
                    $hop['librenms_metrics'] = LibreNmsMetricsCorrelator::correlateForDevice(
                        (int) $dev['device_id'],
                        isset($dev['port_id']) ? (int) $dev['port_id'] : null,
                        $hop
                    );
                }

                $internalCount++;
                continue;
            }

            if (self::isPrivateIp($ip)) {
                $hop['kind'] = 'private';
                $hop['device_id'] = null;
                $hop['device_hostname'] = null;
                $hop['device_status'] = null;
                $hop['owner_label'] = $prefixMatch !== null
                    ? $prefixMatch['classification'].' ('.$prefixMatch['prefix'].')'.($prefixMatch['location'] !== '' ? ' · '.$prefixMatch['location'] : '')
                    : 'Internal / Private IP';
                $hop['asn'] = null;
                $internalCount++;
                continue;
            }

            $hop['kind'] = 'isp';
            $hop['device_id'] = null;
            $hop['device_hostname'] = null;
            $hop['device_status'] = null;
            $asnInfo = $useAsn ? $this->lookupAsn($ip) : null;
            $hop['asn'] = $asnInfo['asn'] ?? null;
            if ($prefixMatch !== null) {
                $hop['owner_label'] = $prefixMatch['classification'].' ('.$prefixMatch['prefix'].')';
            } elseif ($asnInfo !== null && $asnInfo['asn'] !== '') {
                $hop['owner_label'] = 'ISP: '.$asnInfo['asn'].($asnInfo['org'] !== '' ? ' · '.$asnInfo['org'] : '');
            } else {
                $hop['owner_label'] = $isOffline ? 'External / Transit (Offline Mode)' : 'Public / ISP Transit';
            }
            $ispCount++;
        }
        unset($hop);

        return [
            'hops' => $hops,
            'internal_count' => $internalCount,
            'isp_count' => $ispCount,
        ];
    }

    /**
     * Returns true for RFC1918, RFC6598 (CGNAT 100.64.0.0/10), loopback, link-local, and IPv6 ULA.
     */
    public static function isPrivateIp(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                return true;
            }
            // RFC 6598 CGNAT 100.64.0.0/10
            $long = ip2long($ip);
            if ($long !== false && ($long & 0xFFC00000) === 0x64400000) {
                return true;
            }

            return false;
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        return false;
    }

    /**
     * Batch-lookup hop IPs in LibreNMS `devices`, `ipv4_addresses`, and `ipv6_addresses`.
     *
     * @param array<int, string> $ips
     * @return array<string, array{device_id: int, hostname: string, status: int}>
     */
    private function lookupLibrenmsDevices(array $ips): array
    {
        if (! class_exists(DB::class)) {
            return [];
        }

        $found = [];
        try {
            // 1. Match interface IPv4 addresses via ports -> devices first (gives CONFIRMED port mapping)
            if ($v4 !== []) {
                $portRows = DB::table('ipv4_addresses as a')
                    ->join('ports as p', 'p.port_id', '=', 'a.port_id')
                    ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                    ->whereIn('a.ipv4_address', $v4)
                    ->select(['a.ipv4_address', 'd.device_id', 'd.hostname', 'd.status', 'p.port_id', 'p.ifName'])
                    ->get();

                foreach ($portRows as $pr) {
                    $ipStr = (string) $pr->ipv4_address;
                    if (! isset($found[$ipStr])) {
                        $found[$ipStr] = [
                            'device_id' => (int) $pr->device_id,
                            'hostname' => (string) $pr->hostname,
                            'status' => (int) $pr->status,
                            'port_id' => (int) $pr->port_id,
                            'ifName' => (string) ($pr->ifName ?? ''),
                            'mapping' => 'confirmed',
                        ];
                    }
                }
            }

            // 2. Match interface IPv6 addresses (CONFIRMED port mapping)
            if ($v6 !== []) {
                $v6Rows = DB::table('ipv6_addresses as a')
                    ->join('ports as p', 'p.port_id', '=', 'a.port_id')
                    ->join('devices as d', 'd.device_id', '=', 'p.device_id')
                    ->whereIn('a.ipv6_address', $v6)
                    ->select(['a.ipv6_address', 'd.device_id', 'd.hostname', 'd.status', 'p.port_id', 'p.ifName'])
                    ->get();

                foreach ($v6Rows as $vr) {
                    $ipStr = (string) $vr->ipv6_address;
                    if (! isset($found[$ipStr])) {
                        $found[$ipStr] = [
                            'device_id' => (int) $vr->device_id,
                            'hostname' => (string) $vr->hostname,
                            'status' => (int) $vr->status,
                            'port_id' => (int) $vr->port_id,
                            'ifName' => (string) ($vr->ifName ?? ''),
                            'mapping' => 'confirmed',
                        ];
                    }
                }
            }

            // 3. Fallback: match devices.hostname or packed devices.ip (INFERRED port mapping)
            $remainingIps = array_values(array_diff($ips, array_keys($found)));
            if ($remainingIps !== []) {
                $packedIps = [];
                foreach ($remainingIps as $ip) {
                    $bin = @inet_pton($ip);
                    if ($bin !== false) {
                        $packedIps[$bin] = $ip;
                    }
                }

                $rows = DB::table('devices')
                    ->select(['device_id', 'hostname', 'ip', 'status'])
                    ->whereIn('hostname', $remainingIps)
                    ->orWhereIn('ip', array_keys($packedIps))
                    ->get();

                foreach ($rows as $row) {
                    $hostname = (string) $row->hostname;
                    if (in_array($hostname, $remainingIps, true) && ! isset($found[$hostname])) {
                        $found[$hostname] = [
                            'device_id' => (int) $row->device_id,
                            'hostname' => $hostname,
                            'status' => (int) $row->status,
                            'port_id' => null,
                            'ifName' => '',
                            'mapping' => 'inferred',
                        ];
                    }
                    if (! empty($row->ip) && isset($packedIps[$row->ip])) {
                        $ipStr = $packedIps[$row->ip];
                        if (! isset($found[$ipStr])) {
                            $found[$ipStr] = [
                                'device_id' => (int) $row->device_id,
                                'hostname' => $hostname,
                                'status' => (int) $row->status,
                                'port_id' => null,
                                'ifName' => '',
                                'mapping' => 'inferred',
                            ];
                        }
                    }
                }
            }
        } catch (Throwable) {
            // Non-fatal: gracefully degrade outside DB context.
        }

        return $found;
    }

    /**
     * Lightweight cached ASN lookup via Team Cymru DNS (`origin.asn.cymru.com`).
     *
     * @return array{asn: string, org: string}|null
     */
    private function lookupAsn(string $ip): ?array
    {
        if (isset(self::$asnCache[$ip])) {
            return self::$asnCache[$ip];
        }

        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return null;
        }

        $parts = explode('.', $ip);
        if (count($parts) !== 4) {
            return null;
        }
        $query = implode('.', array_reverse($parts)).'.origin.asn.cymru.com';

        $records = @dns_get_record($query, DNS_TXT);
        if (! is_array($records) || $records === []) {
            return null;
        }

        $txt = (string) ($records[0]['txt'] ?? '');
        $cols = array_map('trim', explode('|', $txt));
        $asnNum = trim(explode(' ', (string) ($cols[0] ?? ''))[0]);
        if ($asnNum === '' || ! ctype_digit($asnNum)) {
            return null;
        }

        $org = '';
        $asnRecords = @dns_get_record("AS{$asnNum}.asn.cymru.com", DNS_TXT);
        if (is_array($asnRecords) && $asnRecords !== []) {
            $asnCols = array_map('trim', explode('|', (string) ($asnRecords[0]['txt'] ?? '')));
            $org = (string) ($asnCols[4] ?? '');
            if (strlen($org) > 36) {
                $org = substr($org, 0, 35).'…';
            }
        }

        return self::$asnCache[$ip] = [
            'asn' => 'AS'.$asnNum,
            'org' => $org,
        ];
    }
}

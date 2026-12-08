<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

/**
 * Global Hop Explorer & Layer 3 Dependency Graph engine.
 *
 * Indexes every IP address observed across stored MTR snapshots to provide:
 *  - First seen & last seen timestamps
 *  - All paths & destinations traversing the hop
 *  - Associated LibreNMS device & interface + ASN / ISP enrichment
 *  - Historical performance (RTT & packet loss over time)
 *  - Neighboring upstream (N-1) and downstream (N+1) hops
 *  - Route-change frequency involving the hop
 */
final class HopExplorerService
{
    /**
     * Build the global searchable index of every observed hop IP across snapshots.
     *
     * @param array<int, array<string, mixed>> $snapshots Hydrated snapshots (with payload.hops)
     * @param array<int, string> $deviceLocations Map of device_id => LibreNMS location name
     * @return array{
     *   summary: array<string, mixed>,
     *   hops: array<int, array<string, mixed>>
     * }
     */
    public static function buildIndex(
        array $snapshots,
        array $deviceLocations = [],
        ?string $search = null,
        ?string $kindFilter = null,
        string $sort = 'paths_desc'
    ): array {
        $byIp = [];
        $pathsByKey = [];

        // Order snapshots chronologically (oldest -> newest) for accurate first/last seen & route-change tracking
        $ordered = $snapshots;
        usort($ordered, static fn (array $a, array $b): int => strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? '')));

        foreach ($ordered as $snap) {
            if (! is_array($snap)) {
                continue;
            }
            $hops = self::extractHops($snap);
            if ($hops === []) {
                continue;
            }
            $createdAt = (string) ($snap['created_at'] ?? '');
            $pathKey = self::pathKey($snap);
            $snapStatus = strtolower((string) ($snap['status'] ?? 'healthy'));
            $devId = isset($snap['device_id']) && is_numeric($snap['device_id']) ? (int) $snap['device_id'] : null;
            $site = self::resolveSite($snap, $devId, $deviceLocations);

            $currentIpsInPath = [];
            $hopCount = count($hops);

            foreach ($hops as $i => $h) {
                $ip = self::hopIp($h);
                if ($ip === '') {
                    continue;
                }
                $currentIpsInPath[$ip] = true;

                $prevIp = ($i > 0) ? self::hopIp($hops[$i - 1]) : '';
                $nextIp = ($i + 1 < $hopCount) ? self::hopIp($hops[$i + 1]) : '';

                if (! isset($byIp[$ip])) {
                    $byIp[$ip] = [
                        'ip' => $ip,
                        'host' => self::preferredHost($h, $ip),
                        'kind' => (string) ($h['kind'] ?? 'unknown'),
                        'asn' => self::extractAsn($h),
                        'owner_label' => (string) ($h['owner_label'] ?? ''),
                        'librenms_device_id' => isset($h['librenms_device_id']) && is_numeric($h['librenms_device_id']) ? (int) $h['librenms_device_id'] : null,
                        'librenms_hostname' => (string) ($h['librenms_hostname'] ?? ''),
                        'librenms_interface' => (string) ($h['librenms_interface'] ?? ''),
                        'first_seen' => $createdAt,
                        'last_seen' => $createdAt,
                        'observations' => 0,
                        'paths' => [],
                        'locations' => [],
                        'upstream' => [],
                        'downstream' => [],
                        'rtt_sum' => 0.0,
                        'min_rtt' => null,
                        'max_rtt' => 0.0,
                        'loss_sum' => 0.0,
                        'max_loss' => 0.0,
                        'route_changes' => 0,
                    ];
                }

                $rec = &$byIp[$ip];
                $rec['observations']++;
                if ($createdAt !== '' && ($rec['first_seen'] === '' || $createdAt < $rec['first_seen'])) {
                    $rec['first_seen'] = $createdAt;
                }
                if ($createdAt !== '' && $createdAt > $rec['last_seen']) {
                    $rec['last_seen'] = $createdAt;
                }

                // Upgrade metadata if newer snapshot has richer enrichment
                $candHost = self::preferredHost($h, $ip);
                if ($candHost !== $ip && ($rec['host'] === $ip || $rec['host'] === '')) {
                    $rec['host'] = $candHost;
                }
                if ($rec['owner_label'] === '' && ! empty($h['owner_label'])) {
                    $rec['owner_label'] = (string) $h['owner_label'];
                }
                if ($rec['asn'] === '') {
                    $rec['asn'] = self::extractAsn($h);
                }
                if ($rec['kind'] === 'unknown' && ! empty($h['kind'])) {
                    $rec['kind'] = (string) $h['kind'];
                }
                if ($rec['librenms_device_id'] === null && ! empty($h['librenms_device_id'])) {
                    $rec['librenms_device_id'] = (int) $h['librenms_device_id'];
                    $rec['librenms_hostname'] = (string) ($h['librenms_hostname'] ?? '');
                    $rec['librenms_interface'] = (string) ($h['librenms_interface'] ?? '');
                }

                $avg = (float) ($h['avg'] ?? 0.0);
                $loss = (float) ($h['loss'] ?? 0.0);
                $rec['rtt_sum'] += $avg;
                if ($avg > 0.0 && ($rec['min_rtt'] === null || $avg < $rec['min_rtt'])) {
                    $rec['min_rtt'] = $avg;
                }
                $rec['max_rtt'] = max($rec['max_rtt'], $avg);
                $rec['loss_sum'] += $loss;
                $rec['max_loss'] = max($rec['max_loss'], $loss);

                $isHopDeg = $snapStatus !== 'healthy'
                    || $loss >= 5.0
                    || ! empty($h['latency_spike'])
                    || in_array((string) ($h['loss_classification'] ?? ''), ['suspected_forwarding_loss_origin', 'loss_origin', 'mixed_forwarding_and_icmp_loss'], true);

                // Keep latest state per path
                $rec['paths'][$pathKey] = [
                    'degraded' => $isHopDeg,
                    'status' => $snapStatus,
                    'loss' => $loss,
                    'avg_rtt' => $avg,
                ];
                $rec['locations'][$site] = true;

                if ($prevIp !== '' && $prevIp !== $ip) {
                    $rec['upstream'][$prevIp] = ($rec['upstream'][$prevIp] ?? 0) + 1;
                }
                if ($nextIp !== '' && $nextIp !== $ip) {
                    $rec['downstream'][$nextIp] = ($rec['downstream'][$nextIp] ?? 0) + 1;
                }
                unset($rec);
            }

            // Track route changes: compare current path's hop set with previous snapshot for same pathKey
            if (isset($pathsByKey[$pathKey])) {
                $prevSet = $pathsByKey[$pathKey];
                $added = array_diff_key($currentIpsInPath, $prevSet);
                $removed = array_diff_key($prevSet, $currentIpsInPath);
                foreach (array_keys($added) as $changedIp) {
                    if (isset($byIp[$changedIp])) {
                        $byIp[$changedIp]['route_changes']++;
                    }
                }
                foreach (array_keys($removed) as $changedIp) {
                    if (isset($byIp[$changedIp])) {
                        $byIp[$changedIp]['route_changes']++;
                    }
                }
            }
            $pathsByKey[$pathKey] = $currentIpsInPath;
        }

        // Finalize rows
        $rows = [];
        $degradedHops = 0;
        $librenmsHops = 0;
        $ispHops = 0;

        foreach ($byIp as $rec) {
            $obs = max(1, (int) $rec['observations']);
            $pathsCount = count($rec['paths']);
            $degPaths = 0;
            foreach ($rec['paths'] as $p) {
                if (! empty($p['degraded'])) {
                    $degPaths++;
                }
            }
            $avgRtt = round($rec['rtt_sum'] / $obs, 1);
            $avgLoss = round($rec['loss_sum'] / $obs, 1);

            if ($avgLoss >= 5.0 || ($pathsCount > 0 && ($degPaths / $pathsCount) >= 0.3 && $degPaths >= 1)) {
                $status = 'degraded';
            } elseif ($degPaths > 0 || $avgLoss > 0.0) {
                $status = 'warning';
            } else {
                $status = 'healthy';
            }

            if ($status !== 'healthy') {
                $degradedHops++;
            }
            if ($rec['kind'] === 'librenms' || $rec['librenms_device_id'] !== null) {
                $librenmsHops++;
            }
            if ($rec['kind'] === 'isp' || $rec['asn'] !== '') {
                $ispHops++;
            }

            $rows[] = [
                'ip' => $rec['ip'],
                'host' => $rec['host'],
                'kind' => $rec['kind'],
                'asn' => $rec['asn'],
                'owner_label' => $rec['owner_label'],
                'librenms_device_id' => $rec['librenms_device_id'],
                'librenms_hostname' => $rec['librenms_hostname'],
                'librenms_interface' => $rec['librenms_interface'],
                'first_seen' => $rec['first_seen'],
                'last_seen' => $rec['last_seen'],
                'observations' => $obs,
                'paths_count' => $pathsCount,
                'degraded_paths_count' => $degPaths,
                'affected_locations_count' => count($rec['locations']),
                'avg_rtt' => $avgRtt,
                'min_rtt' => $rec['min_rtt'] !== null ? round((float) $rec['min_rtt'], 1) : 0.0,
                'max_rtt' => round((float) $rec['max_rtt'], 1),
                'avg_loss' => $avgLoss,
                'max_loss' => round((float) $rec['max_loss'], 1),
                'upstream_count' => count($rec['upstream']),
                'downstream_count' => count($rec['downstream']),
                'route_changes_count' => (int) $rec['route_changes'],
                'status' => $status,
            ];
        }

        // Apply filters
        if ($kindFilter !== null && $kindFilter !== '' && $kindFilter !== 'all') {
            $kf = strtolower(trim($kindFilter));
            $rows = array_values(array_filter($rows, static function (array $r) use ($kf): bool {
                if ($kf === 'degraded') {
                    return $r['status'] !== 'healthy';
                }
                if ($kf === 'librenms') {
                    return $r['kind'] === 'librenms' || $r['librenms_device_id'] !== null;
                }
                if ($kf === 'isp') {
                    return $r['kind'] === 'isp' || $r['asn'] !== '';
                }

                return $r['kind'] === $kf;
            }));
        }

        if ($search !== null && trim($search) !== '') {
            $needle = strtolower(trim($search));
            $rows = array_values(array_filter($rows, static function (array $r) use ($needle): bool {
                $haystack = strtolower(implode(' ', [
                    $r['ip'],
                    $r['host'],
                    $r['owner_label'],
                    $r['asn'],
                    $r['librenms_hostname'],
                    $r['librenms_interface'],
                ]));

                return str_contains($haystack, $needle);
            }));
        }

        // Sort
        usort($rows, static function (array $a, array $b) use ($sort): int {
            return match ($sort) {
                'degraded_desc' => ($b['degraded_paths_count'] <=> $a['degraded_paths_count']) ?: ($b['avg_loss'] <=> $a['avg_loss']),
                'loss_desc' => ($b['avg_loss'] <=> $a['avg_loss']) ?: ($b['paths_count'] <=> $a['paths_count']),
                'rtt_desc' => ($b['avg_rtt'] <=> $a['avg_rtt']) ?: ($b['paths_count'] <=> $a['paths_count']),
                'route_changes_desc' => ($b['route_changes_count'] <=> $a['route_changes_count']) ?: ($b['paths_count'] <=> $a['paths_count']),
                'last_seen_desc' => strcmp($b['last_seen'], $a['last_seen']),
                default => ($b['paths_count'] <=> $a['paths_count']) ?: ($b['degraded_paths_count'] <=> $a['degraded_paths_count']),
            };
        });

        return [
            'summary' => [
                'total_unique_hops' => count($byIp),
                'degraded_hops' => $degradedHops,
                'librenms_hops' => $librenmsHops,
                'isp_hops' => $ispHops,
                'snapshots_analyzed' => count($snapshots),
            ],
            'hops' => $rows,
        ];
    }

    /**
     * Build the full dedicated detail payload for a single observed hop IP.
     *
     * @param array<int, array<string, mixed>> $snapshots Hydrated snapshots (with payload.hops)
     * @param array<int, string> $deviceLocations Map of device_id => LibreNMS location name
     * @return array<string, mixed>|null
     */
    public static function inspectHop(string $hopIp, array $snapshots, array $deviceLocations = []): ?array
    {
        $targetIp = strtolower(trim($hopIp));
        if ($targetIp === '') {
            return null;
        }

        $ordered = $snapshots;
        usort($ordered, static fn (array $a, array $b): int => strcmp((string) ($a['created_at'] ?? ''), (string) ($b['created_at'] ?? '')));

        $firstSeen = '';
        $lastSeen = '';
        $host = $targetIp;
        $kind = 'unknown';
        $asn = '';
        $ownerLabel = '';
        $lnmsDeviceId = null;
        $lnmsHostname = '';
        $lnmsInterface = '';

        $observations = 0;
        $rttSum = 0.0;
        $minRtt = null;
        $maxRtt = 0.0;
        $lossSum = 0.0;
        $maxLoss = 0.0;

        $pathsLatest = [];
        $destinations = [];
        $locations = [];
        $upstreamMap = [];
        $downstreamMap = [];
        $history = [];
        $routeChangeEvents = [];
        $prevPathHadHop = [];
        $prevNeighbors = [];

        foreach ($ordered as $snap) {
            if (! is_array($snap)) {
                continue;
            }
            $hops = self::extractHops($snap);
            if ($hops === []) {
                continue;
            }
            $createdAt = (string) ($snap['created_at'] ?? '');
            $pathKey = self::pathKey($snap);
            $devId = isset($snap['device_id']) && is_numeric($snap['device_id']) ? (int) $snap['device_id'] : null;
            $site = self::resolveSite($snap, $devId, $deviceLocations);
            $vname = (string) ($snap['vantage_name'] ?? $snap['vantage_id'] ?? 'local');
            $destHost = (string) ($snap['device_hostname'] ?? $snap['target'] ?? 'unknown');
            $destTarget = (string) ($snap['target'] ?? '');

            $foundIdx = null;
            foreach ($hops as $i => $h) {
                if (self::hopIp($h) === $targetIp) {
                    $foundIdx = $i;
                    break;
                }
            }

            if ($foundIdx === null) {
                // If this path previously traversed this hop and now dropped it, record a route change!
                if (! empty($prevPathHadHop[$pathKey])) {
                    $routeChangeEvents[] = [
                        'timestamp' => $createdAt,
                        'destination' => $destHost,
                        'target' => $destTarget,
                        'probe' => $vname,
                        'change' => 'Hop dropped from path',
                    ];
                }
                $prevPathHadHop[$pathKey] = false;
                continue;
            }

            if (array_key_exists($pathKey, $prevPathHadHop) && $prevPathHadHop[$pathKey] === false) {
                $routeChangeEvents[] = [
                    'timestamp' => $createdAt,
                    'destination' => $destHost,
                    'target' => $destTarget,
                    'probe' => $vname,
                    'change' => 'Hop added to path',
                ];
            }
            $prevPathHadHop[$pathKey] = true;

            $h = $hops[$foundIdx];
            $observations++;
            if ($createdAt !== '' && ($firstSeen === '' || $createdAt < $firstSeen)) {
                $firstSeen = $createdAt;
            }
            if ($createdAt !== '' && $createdAt > $lastSeen) {
                $lastSeen = $createdAt;
            }

            $candHost = self::preferredHost($h, $targetIp);
            if ($candHost !== $targetIp && ($host === $targetIp || $host === '')) {
                $host = $candHost;
            }
            if ($ownerLabel === '' && ! empty($h['owner_label'])) {
                $ownerLabel = (string) $h['owner_label'];
            }
            if ($asn === '') {
                $asn = self::extractAsn($h);
            }
            if ($kind === 'unknown' && ! empty($h['kind'])) {
                $kind = (string) $h['kind'];
            }
            if ($lnmsDeviceId === null && ! empty($h['librenms_device_id'])) {
                $lnmsDeviceId = (int) $h['librenms_device_id'];
                $lnmsHostname = (string) ($h['librenms_hostname'] ?? '');
                $lnmsInterface = (string) ($h['librenms_interface'] ?? '');
            }

            $avg = round((float) ($h['avg'] ?? 0.0), 2);
            $loss = round((float) ($h['loss'] ?? 0.0), 1);
            $rttSum += $avg;
            if ($avg > 0.0 && ($minRtt === null || $avg < $minRtt)) {
                $minRtt = $avg;
            }
            $maxRtt = max($maxRtt, $avg);
            $lossSum += $loss;
            $maxLoss = max($maxLoss, $loss);

            // Upstream & downstream neighbors
            $upIp = ($foundIdx > 0) ? self::hopIp($hops[$foundIdx - 1]) : '';
            $downIp = ($foundIdx + 1 < count($hops)) ? self::hopIp($hops[$foundIdx + 1]) : '';
            if ($upIp !== '' && $upIp !== $targetIp) {
                if (! isset($upstreamMap[$upIp])) {
                    $upstreamMap[$upIp] = [
                        'ip' => $upIp,
                        'host' => self::preferredHost($hops[$foundIdx - 1], $upIp),
                        'owner_label' => (string) ($hops[$foundIdx - 1]['owner_label'] ?? ''),
                        'count' => 0,
                    ];
                }
                $upstreamMap[$upIp]['count']++;
            }
            if ($downIp !== '' && $downIp !== $targetIp) {
                if (! isset($downstreamMap[$downIp])) {
                    $downstreamMap[$downIp] = [
                        'ip' => $downIp,
                        'host' => self::preferredHost($hops[$foundIdx + 1], $downIp),
                        'owner_label' => (string) ($hops[$foundIdx + 1]['owner_label'] ?? ''),
                        'count' => 0,
                    ];
                }
                $downstreamMap[$downIp]['count']++;
            }

            $neighborSig = $upIp.'->'.$downIp;
            if (isset($prevNeighbors[$pathKey]) && $prevNeighbors[$pathKey] !== $neighborSig) {
                $routeChangeEvents[] = [
                    'timestamp' => $createdAt,
                    'destination' => $destHost,
                    'target' => $destTarget,
                    'probe' => $vname,
                    'change' => "Adjacent neighbor shift ({$prevNeighbors[$pathKey]} → {$neighborSig})",
                ];
            }
            $prevNeighbors[$pathKey] = $neighborSig;

            // Classify this path's status at this hop (Loss / Latency / Healthy)
            $snapStatus = strtolower((string) ($snap['status'] ?? 'healthy'));
            $e2eLoss = (float) ($snap['end_to_end_loss'] ?? 0.0);
            if ($loss >= 1.0 || $e2eLoss >= 1.0 || $snapStatus === 'unreachable') {
                $pathBadge = 'Loss';
                $isDeg = true;
            } elseif (! empty($h['latency_spike']) || $snapStatus === 'warning' || $snapStatus === 'degraded') {
                $pathBadge = 'Latency';
                $isDeg = true;
            } else {
                $pathBadge = 'Healthy';
                $isDeg = false;
            }

            $pathsLatest[$pathKey] = [
                'device_id' => $devId,
                'destination' => $destHost,
                'target' => $destTarget,
                'site' => $site,
                'probe' => $vname,
                'vantage_id' => (string) ($snap['vantage_id'] ?? 'local'),
                'hop_index' => (int) ($h['hop'] ?? ($foundIdx + 1)),
                'hop_loss' => $loss,
                'hop_rtt' => $avg,
                'e2e_loss' => round($e2eLoss, 1),
                'e2e_rtt' => round((float) ($snap['avg_rtt'] ?? 0.0), 1),
                'badge' => $pathBadge,
                'degraded' => $isDeg,
                'last_seen' => $createdAt,
            ];

            $destinations[$destHost] = [
                'device_id' => $devId,
                'destination' => $destHost,
                'target' => $destTarget,
                'site' => $site,
                'degraded' => $isDeg,
            ];
            $locations[$site] = true;

            $history[] = [
                'timestamp' => $createdAt,
                'avg_rtt' => $avg,
                'loss' => $loss,
                'destination' => $destHost,
                'probe' => $vname,
            ];
        }

        if ($observations === 0) {
            return null;
        }

        $pathsList = array_values($pathsLatest);
        usort($pathsList, static function (array $a, array $b): int {
            $r = ['Loss' => 3, 'Latency' => 2, 'Healthy' => 1];
            $cmp = ($r[$b['badge']] ?? 0) <=> ($r[$a['badge']] ?? 0);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp($b['last_seen'], $a['last_seen']);
        });

        $degPathsCount = count(array_filter($pathsList, static fn (array $p): bool => ! empty($p['degraded'])));
        $avgRtt = round($rttSum / $observations, 1);
        $avgLoss = round($lossSum / $observations, 1);

        if ($avgLoss >= 5.0 || ($pathsList !== [] && ($degPathsCount / count($pathsList)) >= 0.3 && $degPathsCount >= 1)) {
            $status = 'Degraded';
        } elseif ($degPathsCount > 0 || $avgLoss > 0.0) {
            $status = 'Warning';
        } else {
            $status = 'Healthy';
        }

        $upstream = array_values($upstreamMap);
        usort($upstream, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);
        $downstream = array_values($downstreamMap);
        usort($downstream, static fn (array $a, array $b): int => $b['count'] <=> $a['count']);

        return [
            'ip' => $targetIp,
            'host' => $host,
            'kind' => $kind,
            'asn' => $asn,
            'owner_label' => $ownerLabel,
            'librenms_device_id' => $lnmsDeviceId,
            'librenms_hostname' => $lnmsHostname,
            'librenms_interface' => $lnmsInterface,
            'status' => $status,
            'first_seen' => $firstSeen,
            'last_seen' => $lastSeen,
            'observations' => $observations,
            'paths_count' => count($pathsList),
            'degraded_paths_count' => $degPathsCount,
            'affected_locations' => array_keys($locations),
            'affected_locations_count' => count($locations),
            'avg_rtt' => $avgRtt,
            'min_rtt' => $minRtt !== null ? round($minRtt, 1) : 0.0,
            'max_rtt' => round($maxRtt, 1),
            'avg_loss' => $avgLoss,
            'max_loss' => round($maxLoss, 1),
            'paths' => $pathsList,
            'destinations' => array_values($destinations),
            'upstream_hops' => array_slice($upstream, 0, 8),
            'downstream_hops' => array_slice($downstream, 0, 8),
            'history' => array_slice($history, -60),
            'route_changes_count' => count($routeChangeEvents),
            'route_changes' => array_slice(array_reverse($routeChangeEvents), 0, 25),
        ];
    }

    /**
     * @param array<string, mixed> $snap
     * @return array<int, array<string, mixed>>
     */
    private static function extractHops(array $snap): array
    {
        if (isset($snap['payload']['hops']) && is_array($snap['payload']['hops'])) {
            return $snap['payload']['hops'];
        }
        if (isset($snap['hops']) && is_array($snap['hops'])) {
            return $snap['hops'];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $hop
     */
    private static function hopIp(array $hop): string
    {
        if (! empty($hop['is_timeout'])) {
            return '';
        }
        $ip = strtolower(trim((string) ($hop['ip'] ?? '')));
        if ($ip !== '' && $ip !== '???' && filter_var($ip, FILTER_VALIDATE_IP) !== false) {
            return $ip;
        }
        $host = strtolower(trim((string) ($hop['host'] ?? '')));
        if ($host !== '' && $host !== '???' && filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return $host;
        }

        return '';
    }

    /**
     * @param array<string, mixed> $hop
     */
    private static function preferredHost(array $hop, string $fallbackIp): string
    {
        $h = trim((string) ($hop['host'] ?? ''));

        return ($h !== '' && $h !== '???') ? $h : $fallbackIp;
    }

    /**
     * @param array<string, mixed> $hop
     */
    private static function extractAsn(array $hop): string
    {
        $asn = trim((string) ($hop['asn'] ?? ''));
        if ($asn !== '') {
            return str_starts_with(strtoupper($asn), 'AS') ? strtoupper($asn) : 'AS'.$asn;
        }
        $owner = (string) ($hop['owner_label'] ?? '');
        if (preg_match('/\b(AS\d{2,10})\b/i', $owner, $m)) {
            return strtoupper($m[1]);
        }

        return '';
    }

    /**
     * @param array<string, mixed> $snap
     */
    private static function pathKey(array $snap): string
    {
        $vid = (string) ($snap['vantage_id'] ?? 'local');
        $devId = $snap['device_id'] ?? null;
        $tgt = ($devId !== null && $devId !== '' && (int) $devId > 0)
            ? 'dev:'.(int) $devId
            : 'tgt:'.strtolower(trim((string) ($snap['target'] ?? '')));

        return $vid.'->'.$tgt;
    }

    /**
     * @param array<string, mixed> $snap
     * @param array<int, string> $deviceLocations
     */
    private static function resolveSite(array $snap, ?int $devId, array $deviceLocations): string
    {
        if (! empty($snap['location']) && is_string($snap['location'])) {
            return trim($snap['location']);
        }
        if ($devId !== null && isset($deviceLocations[$devId]) && $deviceLocations[$devId] !== '') {
            return $deviceLocations[$devId];
        }
        $vname = trim((string) ($snap['vantage_name'] ?? ''));

        return $vname !== '' ? $vname : 'Default Site';
    }
}

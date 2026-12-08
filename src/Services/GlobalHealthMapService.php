<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Global Network Health Map engine integrating LibreNMS `locations` (lat, lng) coordinates
 * with live MTR telemetry, inter-region WAN circuits, ISP filtering, regional incidents,
 * site health & availability, and source-to-destination test selection.
 */
final class GlobalHealthMapService
{
    public const MAP_WIDTH = 1000.0;
    public const MAP_HEIGHT = 480.0;

    /**
     * Equirectangular projection from (lat, lng) to SVG (x, y) coordinates.
     *
     * @return array{x: float, y: float}
     */
    public static function project(float $lat, float $lng, float $width = self::MAP_WIDTH, float $height = self::MAP_HEIGHT): array
    {
        $clampedLat = max(-85.0, min(85.0, $lat));
        $clampedLng = max(-180.0, min(180.0, $lng));

        $x = (($clampedLng + 180.0) / 360.0) * $width;
        $y = ((90.0 - $clampedLat) / 180.0) * $height;

        return [
            'x' => round($x, 1),
            'y' => round($y, 1),
        ];
    }

    /**
     * Load LibreNMS `locations` coordinates and `devices` -> `location_id` mapping.
     *
     * @return array{locations: array<int, array{id: int, name: string, lat: float|null, lng: float|null}>, device_locations: array<int, int>}
     */
    public static function loadLibreNmsCoordinates(): array
    {
        if (! class_exists(DB::class)) {
            return ['locations' => [], 'device_locations' => []];
        }

        $locations = [];
        $deviceLocs = [];
        try {
            $locRows = DB::table('locations')->get(['id', 'location', 'lat', 'lng']);
            foreach ($locRows as $r) {
                $id = (int) $r->id;
                $lat = is_numeric($r->lat ?? null) ? (float) $r->lat : null;
                $lng = is_numeric($r->lng ?? null) ? (float) $r->lng : null;
                if ($lat === 0.0 && $lng === 0.0) {
                    $lat = null;
                    $lng = null;
                }
                $locations[$id] = [
                    'id' => $id,
                    'name' => trim((string) ($r->location ?? '')) ?: "Location #{$id}",
                    'lat' => $lat,
                    'lng' => $lng,
                ];
            }

            $devRows = DB::table('devices')
                ->whereNotNull('location_id')
                ->where('location_id', '>', 0)
                ->get(['device_id', 'location_id']);
            foreach ($devRows as $d) {
                $deviceLocs[(int) $d->device_id] = (int) $d->location_id;
            }
        } catch (Throwable) {
            // Non-fatal outside LibreNMS DB
        }

        return ['locations' => $locations, 'device_locations' => $deviceLocs];
    }

    /**
     * Build complete Global Network Health Map payload (nodes, WAN circuit links,
     * available ISPs, regional incidents, and summary stats).
     *
     * @param array<int, array<string, mixed>> $snapshots Hydrated latest snapshots across fleet
     * @param array<int, array{id: int, name: string, lat: float|null, lng: float|null}> $locationsById
     * @param array<int, int> $deviceLocationIds Map of device_id => location_id
     * @param array<int, array<string, mixed>> $vantages Configured vantages
     * @param string|null $ispFilter Optional ASN / ISP filter
     * @return array<string, mixed>
     */
    public static function buildMapData(
        array $snapshots,
        array $locationsById = [],
        array $deviceLocationIds = [],
        array $vantages = [],
        ?string $ispFilter = null
    ): array {
        $locNameMap = [];
        foreach ($deviceLocationIds as $devId => $locId) {
            if (isset($locationsById[$locId])) {
                $locNameMap[$devId] = $locationsById[$locId]['name'];
            }
        }

        // Collect all observed ISPs/ASNs for filter dropdown
        $ispCatalog = [];
        foreach ($snapshots as $snap) {
            foreach (self::extractSnapIsps($snap) as $asn => $label) {
                if (! isset($ispCatalog[$asn])) {
                    $ispCatalog[$asn] = $label;
                }
            }
        }
        asort($ispCatalog);

        // Apply optional ISP filter
        $cleanIsp = trim((string) ($ispFilter ?? ''));
        $filteredSnaps = $snapshots;
        if ($cleanIsp !== '') {
            $needle = strtolower($cleanIsp);
            $filteredSnaps = array_values(array_filter($snapshots, static function (array $snap) use ($needle): bool {
                foreach (self::extractSnapIsps($snap) as $asn => $label) {
                    if (strtolower($asn) === $needle || str_contains(strtolower($label), $needle)) {
                        return true;
                    }
                }

                return false;
            }));
        }

        // Correlate regional incidents across filtered snapshots
        $rca = FleetIncidentCorrelator::correlate($filteredSnaps, $locNameMap);
        $incidentsBySite = [];
        foreach ((array) ($rca['incidents'] ?? []) as $inc) {
            foreach ((array) ($inc['affected_sites'] ?? []) as $sName) {
                $incidentsBySite[$sName][] = [
                    'incident_id' => $inc['incident_id'],
                    'title' => $inc['title'],
                    'severity' => $inc['severity'],
                    'avg_loss_pct' => $inc['avg_loss_pct'],
                ];
            }
        }

        // Build location lookup by lowercase name for probe matching
        $locByLowerName = [];
        foreach ($locationsById as $loc) {
            $locByLowerName[strtolower($loc['name'])] = $loc;
        }

        $nodes = [];
        $links = [];
        $probeCoords = [];

        // Register probe nodes (resolve coordinates from matching LibreNMS location name if available)
        foreach ($vantages as $v) {
            if (! is_array($v)) {
                continue;
            }
            $vid = (string) ($v['id'] ?? 'local');
            $vname = (string) ($v['name'] ?? $vid);
            $matchedLoc = self::matchLocationForProbe($vname, $locByLowerName);
            $lat = $matchedLoc['lat'] ?? null;
            $lng = $matchedLoc['lng'] ?? null;
            $proj = ($lat !== null && $lng !== null) ? self::project($lat, $lng) : null;

            $nodeKey = 'probe:'.$vid;
            $probeCoords[$vid] = ['node_key' => $nodeKey, 'name' => $vname, 'lat' => $lat, 'lng' => $lng, 'x' => $proj['x'] ?? null, 'y' => $proj['y'] ?? null];
            $nodes[$nodeKey] = [
                'id' => $nodeKey,
                'vantage_id' => $vid,
                'name' => $vname,
                'kind' => 'probe',
                'lat' => $lat,
                'lng' => $lng,
                'x' => $proj['x'] ?? null,
                'y' => $proj['y'] ?? null,
                'has_coords' => $proj !== null,
                'status' => 'healthy',
                'availability_pct' => 100.0,
                'avg_rtt_ms' => 0.0,
                'avg_loss_pct' => 0.0,
                'devices_count' => 0,
                'degraded_count' => 0,
                'isps' => [],
                'active_incidents' => $incidentsBySite[$vname] ?? [],
                'recent_paths' => [],
                'sample_target' => '',
            ];
        }

        // Aggregate monitored branches & inter-region WAN circuits
        $branchStats = [];
        $circuitStats = [];

        foreach ($filteredSnaps as $snap) {
            $devId = isset($snap['device_id']) && is_numeric($snap['device_id']) ? (int) $snap['device_id'] : null;
            $locId = ($devId !== null && isset($deviceLocationIds[$devId])) ? $deviceLocationIds[$devId] : null;
            $loc = ($locId !== null && isset($locationsById[$locId])) ? $locationsById[$locId] : null;

            $siteName = $loc !== null ? $loc['name'] : (string) ($snap['device_hostname'] ?? $snap['target'] ?? 'Unknown Site');
            $nodeKey = $loc !== null ? 'loc:'.$loc['id'] : 'site:'.strtolower($siteName);

            $vid = (string) ($snap['vantage_id'] ?? 'local');
            $vname = (string) ($snap['vantage_name'] ?? $vid);
            $status = strtolower((string) ($snap['status'] ?? 'healthy'));
            $loss = (float) ($snap['end_to_end_loss'] ?? 0.0);
            $rtt = (float) ($snap['avg_rtt'] ?? 0.0);
            $snapIsps = self::extractSnapIsps($snap);

            if (! isset($branchStats[$nodeKey])) {
                $lat = $loc['lat'] ?? null;
                $lng = $loc['lng'] ?? null;
                $proj = ($lat !== null && $lng !== null) ? self::project($lat, $lng) : null;
                $branchStats[$nodeKey] = [
                    'id' => $nodeKey,
                    'name' => $siteName,
                    'kind' => 'branch',
                    'lat' => $lat,
                    'lng' => $lng,
                    'x' => $proj['x'] ?? null,
                    'y' => $proj['y'] ?? null,
                    'has_coords' => $proj !== null,
                    'total' => 0,
                    'healthy' => 0,
                    'degraded' => 0,
                    'has_critical' => false,
                    'has_warning' => false,
                    'rtt_sum' => 0.0,
                    'loss_sum' => 0.0,
                    'devices' => [],
                    'isps' => [],
                    'paths' => [],
                    'sample_target' => (string) ($snap['target'] ?? ''),
                ];
            }

            $b = &$branchStats[$nodeKey];
            $b['total']++;
            if ($status === 'healthy') {
                $b['healthy']++;
            } else {
                $b['degraded']++;
                if ($status === 'unreachable' || $loss >= 10.0) {
                    $b['has_critical'] = true;
                } elseif ($status === 'degraded' || $status === 'warning') {
                    $b['has_warning'] = true;
                }
            }
            $b['rtt_sum'] += $rtt;
            $b['loss_sum'] += $loss;
            $b['devices'][(string) ($devId ?? $snap['target'] ?? $b['total'])] = true;
            foreach ($snapIsps as $asn => $lbl) {
                $b['isps'][$asn] = $lbl;
            }
            $b['paths'][] = [
                'device_id' => $devId,
                'hostname' => (string) ($snap['device_hostname'] ?? $snap['target'] ?? ''),
                'target' => (string) ($snap['target'] ?? ''),
                'probe' => $vname,
                'vantage_id' => $vid,
                'status' => $status,
                'avg_rtt' => round($rtt, 1),
                'loss' => round($loss, 1),
                'created_at' => (string) ($snap['created_at'] ?? ''),
            ];
            unset($b);

            // Build inter-region WAN circuit link (Probe -> Branch)
            $linkKey = $vid.'->'.$nodeKey;
            if (! isset($circuitStats[$linkKey])) {
                $circuitStats[$linkKey] = [
                    'id' => $linkKey,
                    'source_id' => 'probe:'.$vid,
                    'source_vantage' => $vid,
                    'source_name' => $vname,
                    'target_id' => $nodeKey,
                    'target_name' => $siteName,
                    'count' => 0,
                    'degraded' => 0,
                    'has_critical' => false,
                    'rtt_sum' => 0.0,
                    'loss_sum' => 0.0,
                    'isps' => [],
                ];
            }
            $c = &$circuitStats[$linkKey];
            $c['count']++;
            if ($status !== 'healthy') {
                $c['degraded']++;
            }
            if ($status === 'unreachable' || $loss >= 10.0) {
                $c['has_critical'] = true;
            }
            $c['rtt_sum'] += $rtt;
            $c['loss_sum'] += $loss;
            foreach ($snapIsps as $asn => $lbl) {
                $c['isps'][$asn] = $lbl;
            }
            unset($c);
        }

        // Finalize branch nodes
        foreach ($branchStats as $nk => $b) {
            $tot = max(1, $b['total']);
            $avail = round(($b['healthy'] / $tot) * 100.0, 1);
            $st = $b['has_critical'] ? 'critical' : ($b['degraded'] > 0 ? 'degraded' : 'healthy');
            $nodes[$nk] = [
                'id' => $nk,
                'name' => $b['name'],
                'kind' => 'branch',
                'lat' => $b['lat'],
                'lng' => $b['lng'],
                'x' => $b['x'],
                'y' => $b['y'],
                'has_coords' => $b['has_coords'],
                'status' => $st,
                'availability_pct' => $avail,
                'avg_rtt_ms' => round($b['rtt_sum'] / $tot, 1),
                'avg_loss_pct' => round($b['loss_sum'] / $tot, 1),
                'devices_count' => count($b['devices']),
                'degraded_count' => $b['degraded'],
                'isps' => array_values($b['isps']),
                'active_incidents' => $incidentsBySite[$b['name']] ?? [],
                'recent_paths' => array_slice($b['paths'], 0, 20),
                'sample_target' => $b['sample_target'],
            ];
        }

        // Finalize WAN circuit links (only drawable on SVG when both endpoints have coordinates)
        foreach ($circuitStats as $c) {
            $srcNode = $nodes[$c['source_id']] ?? null;
            $dstNode = $nodes[$c['target_id']] ?? null;
            $cnt = max(1, $c['count']);
            $st = $c['has_critical'] ? 'critical' : ($c['degraded'] > 0 ? 'degraded' : 'healthy');
            $links[] = [
                'id' => $c['id'],
                'source_id' => $c['source_id'],
                'source_name' => $c['source_name'],
                'target_id' => $c['target_id'],
                'target_name' => $c['target_name'],
                'x1' => $srcNode['x'] ?? null,
                'y1' => $srcNode['y'] ?? null,
                'x2' => $dstNode['x'] ?? null,
                'y2' => $dstNode['y'] ?? null,
                'drawable' => ($srcNode !== null && $dstNode !== null && $srcNode['has_coords'] && $dstNode['has_coords'] && $srcNode['id'] !== $dstNode['id']),
                'status' => $st,
                'avg_rtt_ms' => round($c['rtt_sum'] / $cnt, 1),
                'avg_loss_pct' => round($c['loss_sum'] / $cnt, 1),
                'paths_count' => $c['count'],
                'degraded_count' => $c['degraded'],
                'isps' => array_values($c['isps']),
            ];
        }

        $nodeList = array_values($nodes);
        $mappedCount = count(array_filter($nodeList, static fn (array $n): bool => ! empty($n['has_coords'])));
        $degradedSites = count(array_filter($nodeList, static fn (array $n): bool => $n['kind'] === 'branch' && $n['status'] !== 'healthy'));
        $affectedCircuits = count(array_filter($links, static fn (array $l): bool => $l['status'] !== 'healthy'));

        return [
            'summary' => [
                'total_sites' => count($nodeList),
                'mapped_sites' => $mappedCount,
                'degraded_sites' => $degradedSites,
                'total_circuits' => count($links),
                'affected_circuits' => $affectedCircuits,
                'active_incidents' => (int) ($rca['summary']['active_incidents'] ?? 0),
            ],
            'nodes' => $nodeList,
            'links' => $links,
            'incidents' => $rca['incidents'] ?? [],
            'available_isps' => $ispCatalog,
            'isp_filter' => $cleanIsp,
        ];
    }

    /**
     * @param array<string, mixed> $snap
     * @return array<string, string> Map of ASN => provider label
     */
    private static function extractSnapIsps(array $snap): array
    {
        $hops = is_array($snap['payload']['hops'] ?? null) ? $snap['payload']['hops'] : (is_array($snap['hops'] ?? null) ? $snap['hops'] : []);
        $out = [];
        foreach ($hops as $h) {
            if (! is_array($h) || ! empty($h['is_timeout'])) {
                continue;
            }
            $asn = trim((string) ($h['asn'] ?? ''));
            $owner = trim((string) ($h['owner_label'] ?? ''));
            if ($asn === '' && preg_match('/\b(AS\d{2,10})\b/i', $owner, $m)) {
                $asn = strtoupper($m[1]);
            }
            if ($asn !== '') {
                $key = str_starts_with(strtoupper($asn), 'AS') ? strtoupper($asn) : 'AS'.$asn;
                $out[$key] = $owner !== '' ? $owner : $key;
            }
        }

        return $out;
    }

    /**
     * @param array<string, array{id: int, name: string, lat: float|null, lng: float|null}> $locByLowerName
     * @return array{id: int, name: string, lat: float|null, lng: float|null}|null
     */
    private static function matchLocationForProbe(string $probeName, array $locByLowerName): ?array
    {
        $needle = strtolower(trim($probeName));
        if (isset($locByLowerName[$needle])) {
            return $locByLowerName[$needle];
        }
        foreach ($locByLowerName as $lname => $loc) {
            if ($lname !== '' && (str_contains($needle, $lname) || str_contains($lname, $needle))) {
                return $loc;
            }
        }

        return null;
    }
}

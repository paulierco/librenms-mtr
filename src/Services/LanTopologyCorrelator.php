<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use Illuminate\Support\Facades\DB;
use LibreNMS\Plugins\Mtr\Contracts\LossClassification;
use Throwable;

/**
 * Combined Layer 2 / Layer 3 LAN Topology Correlator.
 *
 * Enriches Layer 3 MTR paths with LibreNMS Layer 2 topology intelligence:
 *  - ARP table (`ipv4_mac`) to map target IP -> MAC & gateway
 *  - FDB / MAC table (`ports_fdb`) + VLANs (`vlans`) to locate the access switch port & VLAN
 *  - LLDP / CDP neighbor links (`links`) to trace inferred L2 uplinks (Access -> Distribution -> Core)
 *  - LACP / LAG membership (`ports_stack` + `ieee8023adLag`) & interface error/discard deltas (`ports`)
 *  - Active LibreNMS alerts (`alerts`)
 *
 * Every Layer 2 node is explicitly marked as `inferred` because LLDP/FDB data
 * cannot guarantee the exact forwarding link in LACP, STP, or redundant L2 topologies.
 */
final class LanTopologyCorrelator
{
    public const L2_INFERENCE_NOTE = 'Layer 2 segments are inferred from LibreNMS LLDP/CDP, FDB, ARP, and LACP tables; exact forwarding paths may vary under LACP hashing, STP, or redundant topologies.';

    /**
     * Correlate a live MTR trace against LibreNMS's database.
     * Safe no-op (returns L3-only path with `l2_available: false`) if DB is unavailable or empty.
     *
     * @param array<string, mixed> $trace
     * @return array<string, mixed>
     */
    public static function correlateTrace(array $trace): array
    {
        $target = trim((string) ($trace['target'] ?? ''));
        $hops = is_array($trace['hops'] ?? null) ? $trace['hops'] : [];

        if (! class_exists(DB::class) || ($target === '' && $hops === [])) {
            return self::buildCombinedPath($trace, []);
        }

        $targetIp = filter_var($target, FILTER_VALIDATE_IP) !== false ? $target : '';
        if ($targetIp === '' && $hops !== []) {
            $last = $hops[count($hops) - 1];
            $candidate = trim((string) ($last['ip'] ?? ''));
            if (filter_var($candidate, FILTER_VALIDATE_IP) !== false) {
                $targetIp = $candidate;
            }
        }

        $context = [
            'arp' => [],
            'fdb' => [],
            'links' => [],
            'ports' => [],
            'lacp' => [],
            'vlans' => [],
            'devices' => [],
            'active_alerts' => [],
        ];

        try {
            // 1. Resolve target IP -> MAC via ARP (`ipv4_mac`)
            $macs = [];
            $seedDeviceIds = [];
            if ($targetIp !== '') {
                $arpRows = DB::table('ipv4_mac')
                    ->where('ipv4_address', $targetIp)
                    ->limit(10)
                    ->get(['device_id', 'port_id', 'mac_address', 'ipv4_address', 'context_name']);
                foreach ($arpRows as $r) {
                    $mac = self::normalizeMac((string) ($r->mac_address ?? ''));
                    if ($mac === '') {
                        continue;
                    }
                    $macs[$mac] = true;
                    $did = (int) ($r->device_id ?? 0);
                    if ($did > 0) {
                        $seedDeviceIds[$did] = true;
                    }
                    $context['arp'][] = [
                        'device_id' => $did,
                        'port_id' => (int) ($r->port_id ?? 0),
                        'mac_address' => $mac,
                        'ipv4_address' => (string) ($r->ipv4_address ?? $targetIp),
                    ];
                }
            }

            // Collect L3 LibreNMS device IDs already enriched on the MTR hops + the target device itself
            $targetDeviceId = isset($trace['device_id']) && is_numeric($trace['device_id']) ? (int) $trace['device_id'] : 0;
            if ($targetDeviceId > 0) {
                $seedDeviceIds[$targetDeviceId] = true;
            }
            foreach ($hops as $h) {
                $did = isset($h['librenms_device_id']) && is_numeric($h['librenms_device_id']) ? (int) $h['librenms_device_id'] : 0;
                if ($did > 0) {
                    $seedDeviceIds[$did] = true;
                }
            }

            // 2. Query FDB (`ports_fdb`) for discovered MAC(s)
            if ($macs !== []) {
                $rawMacVariants = [];
                foreach (array_keys($macs) as $m) {
                    $rawMacVariants[] = $m;
                    $rawMacVariants[] = str_replace(':', '', $m);
                }
                $fdbRows = DB::table('ports_fdb')
                    ->whereIn('mac_address', array_values(array_unique($rawMacVariants)))
                    ->limit(40)
                    ->get(['device_id', 'port_id', 'mac_address', 'vlan_id']);
                foreach ($fdbRows as $r) {
                    $did = (int) ($r->device_id ?? 0);
                    if ($did > 0) {
                        $seedDeviceIds[$did] = true;
                    }
                    $context['fdb'][] = [
                        'device_id' => $did,
                        'port_id' => (int) ($r->port_id ?? 0),
                        'mac_address' => self::normalizeMac((string) ($r->mac_address ?? '')),
                        'vlan_id' => (int) ($r->vlan_id ?? 0),
                    ];
                }
            }

            // 3. Expand LLDP / CDP neighbor graph up to 3 hops around seed devices
            $frontier = array_keys($seedDeviceIds);
            $visited = $seedDeviceIds;
            for ($depth = 0; $depth < 3 && $frontier !== []; $depth++) {
                $linkRows = DB::table('links')
                    ->where(static function ($q) use ($frontier): void {
                        $q->whereIn('local_device_id', $frontier)
                            ->orWhereIn('remote_device_id', $frontier);
                    })
                    ->limit(250)
                    ->get(['local_device_id', 'local_port_id', 'remote_device_id', 'remote_port_id', 'remote_hostname', 'remote_port', 'protocol', 'active']);

                $nextFrontier = [];
                foreach ($linkRows as $l) {
                    if (isset($l->active) && (int) $l->active === 0) {
                        continue;
                    }
                    $ld = (int) ($l->local_device_id ?? 0);
                    $rd = (int) ($l->remote_device_id ?? 0);
                    $context['links'][] = [
                        'local_device_id' => $ld,
                        'local_port_id' => (int) ($l->local_port_id ?? 0),
                        'remote_device_id' => $rd,
                        'remote_port_id' => (int) ($l->remote_port_id ?? 0),
                        'remote_hostname' => (string) ($l->remote_hostname ?? ''),
                        'remote_port' => (string) ($l->remote_port ?? ''),
                        'protocol' => strtolower((string) ($l->protocol ?? 'lldp')),
                    ];
                    if ($ld > 0 && ! isset($visited[$ld])) {
                        $visited[$ld] = true;
                        $nextFrontier[] = $ld;
                    }
                    if ($rd > 0 && ! isset($visited[$rd])) {
                        $visited[$rd] = true;
                        $nextFrontier[] = $rd;
                    }
                }
                $frontier = $nextFrontier;
            }

            $allDeviceIds = array_keys($visited);
            if ($allDeviceIds !== []) {
                // 4. Devices metadata
                $devRows = DB::table('devices')
                    ->whereIn('device_id', $allDeviceIds)
                    ->get(['device_id', 'hostname', 'sysName', 'os', 'hardware', 'type']);
                foreach ($devRows as $d) {
                    $context['devices'][(int) $d->device_id] = [
                        'device_id' => (int) $d->device_id,
                        'hostname' => (string) ($d->hostname ?? ''),
                        'sysName' => (string) ($d->sysName ?? ''),
                        'os' => (string) ($d->os ?? ''),
                        'hardware' => (string) ($d->hardware ?? ''),
                        'type' => (string) ($d->type ?? 'network'),
                    ];
                }

                // 5. Relevant ports (FDB + ARP + LLDP/CDP endpoints)
                $portIds = [];
                foreach ($context['arp'] as $a) {
                    if ($a['port_id'] > 0) {
                        $portIds[$a['port_id']] = true;
                    }
                }
                foreach ($context['fdb'] as $f) {
                    if ($f['port_id'] > 0) {
                        $portIds[$f['port_id']] = true;
                    }
                }
                foreach ($context['links'] as $l) {
                    if ($l['local_port_id'] > 0) {
                        $portIds[$l['local_port_id']] = true;
                    }
                    if ($l['remote_port_id'] > 0) {
                        $portIds[$l['remote_port_id']] = true;
                    }
                }

                // 6. LACP / LAG stack (`ports_stack`)
                if ($portIds !== []) {
                    try {
                        $stackRows = DB::table('ports_stack')
                            ->whereIn('device_id', $allDeviceIds)
                            ->where('ifStackStatus', 'active')
                            ->limit(300)
                            ->get(['device_id', 'port_id_high', 'port_id_low']);
                        foreach ($stackRows as $s) {
                            $hi = (int) ($s->port_id_high ?? 0);
                            $lo = (int) ($s->port_id_low ?? 0);
                            if ($hi > 0 && $lo > 0) {
                                $portIds[$hi] = true;
                                $portIds[$lo] = true;
                                $context['lacp'][] = [
                                    'device_id' => (int) ($s->device_id ?? 0),
                                    'lag_port_id' => $hi,
                                    'member_port_id' => $lo,
                                ];
                            }
                        }
                    } catch (Throwable) {
                        // ports_stack optional
                    }

                    $portRows = DB::table('ports')
                        ->whereIn('port_id', array_keys($portIds))
                        ->get([
                            'port_id', 'device_id', 'ifName', 'ifDescr', 'ifAlias', 'ifSpeed', 'ifOperStatus', 'ifType',
                            'ifInErrors', 'ifOutErrors', 'ifInDiscards', 'ifOutDiscards',
                            'ifInErrors_delta', 'ifOutErrors_delta', 'ifInDiscards_delta', 'ifOutDiscards_delta',
                        ]);
                    foreach ($portRows as $p) {
                        $context['ports'][(int) $p->port_id] = [
                            'port_id' => (int) $p->port_id,
                            'device_id' => (int) ($p->device_id ?? 0),
                            'ifName' => (string) ($p->ifName ?: ($p->ifDescr ?? '')),
                            'ifAlias' => (string) ($p->ifAlias ?? ''),
                            'ifSpeed' => (int) ($p->ifSpeed ?? 0),
                            'ifOperStatus' => (string) ($p->ifOperStatus ?? 'up'),
                            'ifType' => (string) ($p->ifType ?? ''),
                            'in_errors_delta' => (int) ($p->ifInErrors_delta ?? 0),
                            'out_errors_delta' => (int) ($p->ifOutErrors_delta ?? 0),
                            'in_discards_delta' => (int) ($p->ifInDiscards_delta ?? 0),
                            'out_discards_delta' => (int) ($p->ifOutDiscards_delta ?? 0),
                        ];
                    }
                }

                // 7. VLANs
                $vlanIds = array_values(array_unique(array_filter(array_map(
                    static fn (array $f): int => (int) ($f['vlan_id'] ?? 0),
                    $context['fdb']
                ))));
                if ($vlanIds !== []) {
                    try {
                        $vlanRows = DB::table('vlans')
                            ->whereIn('vlan_id', $vlanIds)
                            ->get(['vlan_id', 'vlan_vlan', 'vlan_name']);
                        foreach ($vlanRows as $v) {
                            $context['vlans'][(int) $v->vlan_id] = [
                                'vlan_id' => (int) $v->vlan_id,
                                'vlan_vlan' => (int) ($v->vlan_vlan ?? 0),
                                'vlan_name' => (string) ($v->vlan_name ?? ''),
                            ];
                        }
                    } catch (Throwable) {
                        // vlans optional
                    }
                }

                // 8. Active alerts per device
                try {
                    $alertRows = DB::table('alerts')
                        ->whereIn('device_id', $allDeviceIds)
                        ->where('state', 1)
                        ->selectRaw('device_id, COUNT(*) as cnt')
                        ->groupBy('device_id')
                        ->get();
                    foreach ($alertRows as $a) {
                        $context['active_alerts'][(int) $a->device_id] = (int) $a->cnt;
                    }
                } catch (Throwable) {
                    // alerts optional
                }
            }
        } catch (Throwable) {
            // Return best-effort L3 path if DB query fails
        }

        $combined = self::buildCombinedPath($trace, $context);

        // Automatically attach LibreNMS interface & device health card for the highest-priority
        // degraded or primary associated LAN switch / L3 LibreNMS hop.
        $focusNode = null;
        foreach ((array) ($combined['nodes'] ?? []) as $n) {
            if (empty($n['device_id']) || ($n['layer'] ?? '') === 'endpoint') {
                continue;
            }
            if (($n['status'] ?? 'healthy') === 'degraded') {
                $focusNode = $n;
                break;
            }
            if ($focusNode === null && ($n['layer'] ?? '') === 'L2') {
                $focusNode = $n;
            }
        }
        if ($focusNode === null) {
            foreach ((array) ($combined['nodes'] ?? []) as $n) {
                if (! empty($n['device_id']) && ($n['layer'] ?? '') === 'L3') {
                    $focusNode = $n;
                    break;
                }
            }
        }
        if ($focusNode !== null && ! empty($focusNode['device_id'])) {
            $health = LibreNmsMetricsCorrelator::correlateForDevice((int) $focusNode['device_id'], null, $focusNode);
            if ($health !== null) {
                $combined['device_health_card'] = $health;
            }
        }

        // Attach deterministic LAN vs Firewall vs WAN responsibility & escalation summary
        $customRules = [];
        try {
            $storedRules = SettingsStore::get('responsibility_rules', []);
            if (is_array($storedRules)) {
                $customRules = $storedRules;
            }
        } catch (Throwable) {
            // Use defaults
        }
        $combined['responsibility_summary'] = ResponsibilityDetector::evaluate($trace, $combined, $customRules);

        return $combined;
    }

    /**
     * Deterministically assemble a combined Layer 2 + Layer 3 path from an MTR trace
     * and L2 topology context (unit-testable without a database).
     *
     * @param array<string, mixed> $trace
     * @param array<string, mixed> $context
     * @return array<string, mixed>
     */
    public static function buildCombinedPath(array $trace, array $context): array
    {
        $target = trim((string) ($trace['target'] ?? ''));
        $hops = is_array($trace['hops'] ?? null) ? $trace['hops'] : [];

        $arp = (array) ($context['arp'] ?? []);
        $fdb = (array) ($context['fdb'] ?? []);
        $links = (array) ($context['links'] ?? []);
        $ports = (array) ($context['ports'] ?? []);
        $lacp = (array) ($context['lacp'] ?? []);
        $vlans = (array) ($context['vlans'] ?? []);
        $devices = (array) ($context['devices'] ?? []);
        $activeAlerts = (array) ($context['active_alerts'] ?? []);

        // Index LACP member_port_id <=> lag_port_id (bidirectional so uplink detection covers logical & physical LAGs)
        $memberToLag = [];
        $lagToMembers = [];
        foreach ($lacp as $rel) {
            $m = (int) ($rel['member_port_id'] ?? 0);
            $lag = (int) ($rel['lag_port_id'] ?? 0);
            if ($m > 0 && $lag > 0) {
                $memberToLag[$m] = $lag;
                $lagToMembers[$lag][] = $m;
            }
        }

        // Index ports that have LLDP/CDP switch neighbors (uplink ports) and propagate across LACP LAGs
        $uplinkPortIds = [];
        $adj = []; // device_id => list of neighbor link records
        foreach ($links as $l) {
            $ld = (int) ($l['local_device_id'] ?? 0);
            $rd = (int) ($l['remote_device_id'] ?? 0);
            $lp = (int) ($l['local_port_id'] ?? 0);
            $rp = (int) ($l['remote_port_id'] ?? 0);
            foreach ([$lp, $rp] as $linkPid) {
                if ($linkPid <= 0) {
                    continue;
                }
                $uplinkPortIds[$linkPid] = true;
                if (isset($memberToLag[$linkPid])) {
                    $uplinkPortIds[$memberToLag[$linkPid]] = true;
                }
                if (isset($lagToMembers[$linkPid])) {
                    foreach ($lagToMembers[$linkPid] as $memPid) {
                        $uplinkPortIds[$memPid] = true;
                    }
                }
            }
            if ($ld > 0 && $rd > 0 && $ld !== $rd) {
                $adj[$ld][] = [
                    'neighbor_id' => $rd,
                    'local_port_id' => $lp,
                    'remote_port_id' => $rp,
                    'protocol' => (string) ($l['protocol'] ?? 'lldp'),
                ];
                $adj[$rd][] = [
                    'neighbor_id' => $ld,
                    'local_port_id' => $rp,
                    'remote_port_id' => $lp,
                    'protocol' => (string) ($l['protocol'] ?? 'lldp'),
                ];
            }
        }

        // Identify L3 gateway / first LibreNMS-managed L3 device in the MTR trace
        $l3DeviceIds = [];
        foreach ($hops as $h) {
            $did = isset($h['librenms_device_id']) && is_numeric($h['librenms_device_id']) ? (int) $h['librenms_device_id'] : 0;
            if ($did > 0) {
                $l3DeviceIds[$did] = true;
            }
        }

        // Resolve endpoint MAC, gateway device & optional ARP VRF/context (prefer ARP entry on a device in the observed L3 trace)
        $selectedArp = null;
        foreach ($arp as $a) {
            $m = self::normalizeMac((string) ($a['mac_address'] ?? ''));
            if ($m === '') {
                continue;
            }
            $aDevId = (int) ($a['device_id'] ?? 0);
            $onTrace = $aDevId > 0 && isset($l3DeviceIds[$aDevId]);
            if ($selectedArp === null || ($onTrace && empty($selectedArp['_on_trace']))) {
                $selectedArp = $a;
                $selectedArp['mac_address'] = $m;
                $selectedArp['_on_trace'] = $onTrace;
            }
        }
        $endpointMac = $selectedArp !== null ? (string) $selectedArp['mac_address'] : '';
        $arpGatewayDeviceId = $selectedArp !== null ? (int) ($selectedArp['device_id'] ?? 0) : 0;
        $arpVlanHint = $selectedArp !== null && isset($selectedArp['vlan_id']) ? (int) $selectedArp['vlan_id'] : 0;

        // Locate access switch from FDB strictly bound to the selected endpoint MAC (never cross-contaminate MACs)
        // Prefer: (1) non-uplink port (physical & LACP-aware), (2) non-LAG physical access port, (3) matching ARP VLAN hint
        $accessEntry = null;
        $bestFdbScore = -1;
        foreach ($fdb as $f) {
            $fMac = self::normalizeMac((string) ($f['mac_address'] ?? ''));
            if ($endpointMac !== '' && $fMac !== '' && $fMac !== $endpointMac) {
                continue;
            }
            $pid = (int) ($f['port_id'] ?? 0);
            $isUplink = $pid > 0 && isset($uplinkPortIds[$pid]);
            $isLag = $pid > 0 && (isset($lagToMembers[$pid]) || str_contains(strtolower((string) ($ports[$pid]['ifType'] ?? '')), 'lag'));
            $fVlan = (int) ($f['vlan_id'] ?? 0);

            $score = 0;
            if (! $isUplink) {
                $score += 100;
            }
            if (! $isLag) {
                $score += 20;
            }
            if ($arpVlanHint > 0 && $fVlan === $arpVlanHint) {
                $score += 15;
            }
            if ($score > $bestFdbScore) {
                $bestFdbScore = $score;
                $accessEntry = $f;
                $accessEntry['_is_uplink'] = $isUplink;
            }
        }

        $vlanNumber = null;
        $vlanName = '';
        if ($accessEntry !== null) {
            $vid = (int) ($accessEntry['vlan_id'] ?? 0);
            if ($vid > 0 && isset($vlans[$vid])) {
                $vlanNumber = (int) ($vlans[$vid]['vlan_vlan'] ?? $vid);
                $vlanName = (string) ($vlans[$vid]['vlan_name'] ?? '');
            } elseif ($vid > 0) {
                $vlanNumber = $vid;
            }
        }

        $nodes = [];
        $l2NodesCount = 0;
        $l2Issues = [];

        // 1. Endpoint node
        $endpointDetail = array_filter([
            $target !== '' ? $target : null,
            $vlanNumber !== null ? 'VLAN '.$vlanNumber.($vlanName !== '' ? " ({$vlanName})" : '') : null,
            $endpointMac !== '' ? $endpointMac : null,
        ]);
        $nodes[] = [
            'layer' => 'endpoint',
            'role' => 'endpoint',
            'title' => (string) ($trace['device_hostname'] ?? ($target !== '' ? $target : 'Target endpoint')),
            'subtitle' => implode(' · ', $endpointDetail),
            'status' => 'healthy',
            'badge' => null,
            'mapping_confidence' => 'observed',
            'device_id' => isset($trace['device_id']) ? (int) $trace['device_id'] : null,
        ];

        // 2. Walk inferred Layer 2 path (Access Switch -> Distribution -> LAN Core / Gateway)
        $goalDeviceIds = $l3DeviceIds;
        if ($arpGatewayDeviceId > 0) {
            $goalDeviceIds[$arpGatewayDeviceId] = true;
        }

        $l2Chain = [];
        $targetDevId = isset($trace['device_id']) && is_numeric($trace['device_id']) ? (int) $trace['device_id'] : 0;
        if ($accessEntry !== null) {
            $accessDevId = (int) ($accessEntry['device_id'] ?? 0);
            if ($accessDevId > 0) {
                $l2Chain = self::bfsPath($accessDevId, array_keys($goalDeviceIds), $adj, 5);
                if ($l2Chain === []) {
                    $l2Chain = [['device_id' => $accessDevId, 'via_port_id' => (int) ($accessEntry['port_id'] ?? 0), 'protocol' => 'fdb']];
                } else {
                    // Attach the FDB access port to the first node
                    $l2Chain[0]['access_port_id'] = (int) ($accessEntry['port_id'] ?? 0);
                }
            }
        } elseif ($targetDevId > 0 && isset($adj[$targetDevId])) {
            // When the MTR target itself is a managed switch (e.g. switch0-7), trace its LLDP/CDP uplinks directly
            $otherGoals = array_values(array_filter(array_keys($goalDeviceIds), static fn (int $id): bool => $id !== $targetDevId));
            $l2Chain = self::bfsPath($targetDevId, $otherGoals, $adj, 5);
            if ($l2Chain === []) {
                $firstEdge = $adj[$targetDevId][0];
                $l2Chain = [
                    ['device_id' => $targetDevId, 'via_port_id' => (int) ($firstEdge['local_port_id'] ?? 0), 'protocol' => (string) ($firstEdge['protocol'] ?? 'lldp')],
                    ['device_id' => (int) $firstEdge['neighbor_id'], 'via_port_id' => (int) ($firstEdge['remote_port_id'] ?? 0), 'protocol' => (string) ($firstEdge['protocol'] ?? 'lldp')],
                ];
            }
        }

        $chainLen = count($l2Chain);
        $l2VisitedDeviceIds = [];
        foreach ($l2Chain as $idx => $step) {
            $did = (int) $step['device_id'];
            $l2VisitedDeviceIds[$did] = true;
            $dev = $devices[$did] ?? ['device_id' => $did, 'hostname' => "Device #{$did}", 'hardware' => '', 'os' => '', 'type' => 'network'];
            $devTitle = (string) (($dev['sysName'] ?? '') ?: (($dev['hostname'] ?? '') ?: "Device #{$did}"));
            $hw = trim((string) ($dev['hardware'] ?? ''));

            // Determine role label
            $role = 'distribution';
            $roleLabel = 'Distribution switch';
            if ($idx === 0) {
                $role = 'access';
                $roleLabel = 'Access switch';
            } elseif ($idx === $chainLen - 1 && isset($goalDeviceIds[$did])) {
                $role = 'core';
                $roleLabel = 'LAN core switch';
            }

            $portId = ((int) ($step['via_port_id'] ?? 0)) ?: ((int) ($step['access_port_id'] ?? 0));
            $portInfo = $portId > 0 && isset($ports[$portId]) ? $ports[$portId] : null;
            $lagInfo = ($portId > 0 && isset($memberToLag[$portId]) && isset($ports[$memberToLag[$portId]]))
                ? $ports[$memberToLag[$portId]]
                : null;

            $evalPort = $lagInfo ?? $portInfo;
            $errDelta = $evalPort ? ((int) ($evalPort['in_errors_delta'] ?? 0) + (int) ($evalPort['out_errors_delta'] ?? 0)) : 0;
            $discDelta = $evalPort ? ((int) ($evalPort['in_discards_delta'] ?? 0) + (int) ($evalPort['out_discards_delta'] ?? 0)) : 0;
            $portDown = $evalPort && strtolower((string) ($evalPort['ifOperStatus'] ?? 'up')) !== 'up';
            $alertsCnt = (int) ($activeAlerts[$did] ?? 0);

            $details = [];
            if ($lagInfo !== null) {
                $details[] = $lagInfo['ifName'].($portInfo ? ' ('.$portInfo['ifName'].')' : '');
            } elseif ($portInfo !== null) {
                $details[] = $portInfo['ifName'];
            }
            if ($evalPort && (int) ($evalPort['ifSpeed'] ?? 0) > 0) {
                $details[] = self::formatSpeed((int) $evalPort['ifSpeed']);
            }
            if ($role === 'core' && $vlanNumber !== null) {
                $details[] = "VLAN {$vlanNumber} gateway";
            }

            $nodeStatus = 'healthy';
            $badge = null;
            if ($portDown) {
                $nodeStatus = 'degraded';
                $badge = 'Link down';
                $details[] = 'Interface down';
                $l2Issues[] = "{$roleLabel} ({$devTitle}) interface ".($evalPort['ifName'] ?? '').' is down';
            } elseif ($errDelta > 0 || $discDelta > 0) {
                $nodeStatus = 'degraded';
                $badge = 'Errors detected';
                if ($discDelta > 0) {
                    $details[] = "Increasing discards (+{$discDelta})";
                }
                if ($errDelta > 0) {
                    $details[] = "Interface errors (+{$errDelta})";
                }
                $ifaceName = $evalPort['ifName'] ?? 'uplink';
                $l2Issues[] = "{$roleLabel} uplink ({$devTitle} · {$ifaceName})";
            } elseif ($alertsCnt > 0) {
                $nodeStatus = 'warning';
                $badge = "{$alertsCnt} active alert".($alertsCnt > 1 ? 's' : '');
                $l2Issues[] = "{$roleLabel} ({$devTitle}) has {$alertsCnt} active LibreNMS alert(s)";
            } else {
                $details[] = 'No errors';
            }

            $nodes[] = [
                'layer' => 'L2',
                'role' => $role,
                'title' => $roleLabel.' — '.$devTitle.($hw !== '' ? " ({$hw})" : ''),
                'subtitle' => implode(' · ', array_filter($details)),
                'status' => $nodeStatus,
                'badge' => $badge,
                'mapping_confidence' => 'inferred',
                'discovery_protocol' => strtoupper((string) ($step['protocol'] ?? 'LLDP')),
                'device_id' => $did,
                'interface' => $evalPort['ifName'] ?? null,
                'is_lacp' => $lagInfo !== null,
                'errors_delta' => $errDelta,
                'discards_delta' => $discDelta,
            ];
            $l2NodesCount++;
        }

        // 3. Append observed Layer 3 MTR hops
        $l3Issue = null;
        foreach ($hops as $h) {
            if (! empty($h['is_timeout'])) {
                continue;
            }
            $did = isset($h['librenms_device_id']) && is_numeric($h['librenms_device_id']) ? (int) $h['librenms_device_id'] : null;
            // Avoid duplicating the LAN core switch if it was already rendered as the L2->L3 boundary
            if ($did !== null && isset($l2VisitedDeviceIds[$did])) {
                continue;
            }
            $host = (string) ($h['librenms_hostname'] ?? ($h['host'] ?? ($h['ip'] ?? 'unknown')));
            $ip = (string) ($h['ip'] ?? '');
            $loss = (float) ($h['loss'] ?? 0.0);
            $avg = (float) ($h['avg'] ?? 0.0);
            $kind = (string) ($h['kind'] ?? 'unknown');
            $owner = (string) ($h['owner_label'] ?? '');
            $alertsCnt = ($did !== null) ? (int) ($activeAlerts[$did] ?? 0) : 0;

            $role = 'router';
            if (stripos($host.' '.$owner, 'forti') !== false || stripos($host.' '.$owner, 'fw') !== false || stripos($host, 'firewall') !== false) {
                $role = 'firewall';
            } elseif ($kind === 'isp' || stripos($host.' '.$owner, 'velo') !== false || stripos($host.' '.$owner, 'wan') !== false) {
                $role = 'wan';
            }

            $nodeStatus = 'healthy';
            $badge = null;
            if (LossClassification::isForwardingLoss($h, 5.0)) {
                $nodeStatus = 'degraded';
                $effLoss = array_key_exists('forwarding_loss_pct', $h) && is_numeric($h['forwarding_loss_pct'])
                    ? (float) $h['forwarding_loss_pct']
                    : $loss;
                $badge = sprintf('%.1f%% loss', $effLoss);
                if ($l3Issue === null) {
                    $l3Issue = "Layer 3 hop {$host} ({$ip}) showing {$effLoss}% forwarding packet loss";
                }
            } elseif (! empty($h['latency_spike'])) {
                $nodeStatus = 'warning';
                $badge = sprintf('%.1f ms', $avg);
                if ($l3Issue === null) {
                    $l3Issue = "Layer 3 latency spike at {$host} ({$avg} ms)";
                }
            } elseif ($alertsCnt > 0) {
                $nodeStatus = 'warning';
                $badge = "{$alertsCnt} active alert".($alertsCnt > 1 ? 's' : '');
            }

            $subParts = [
                $ip !== '' && $ip !== $host ? $ip : null,
                sprintf('%.1f ms', $avg),
                $loss > 0.0 ? sprintf('%.1f%% loss', $loss) : 'Reachable',
                $alertsCnt === 0 && $did !== null ? 'No active alerts' : null,
                $owner !== '' ? $owner : null,
            ];

            $nodes[] = [
                'layer' => 'L3',
                'role' => $role,
                'title' => $host,
                'subtitle' => implode(' · ', array_filter($subParts)),
                'status' => $nodeStatus,
                'badge' => $badge,
                'mapping_confidence' => 'observed',
                'hop' => (int) ($h['hop'] ?? 0),
                'ip' => $ip,
                'device_id' => $did,
            ];
        }

        // 4. Deterministic Suspected Problem Verdict
        $suspectedProblem = 'No Layer 2 or Layer 3 infrastructure faults detected along this path.';
        $faultLayer = 'none';
        if ($l2Issues !== []) {
            $faultLayer = 'L2';
            $suspectedProblem = 'Suspected problem: '.$l2Issues[0];
        } elseif ($l3Issue !== null) {
            $faultLayer = 'L3';
            $suspectedProblem = 'Suspected problem: '.$l3Issue;
        }

        return [
            'l2_available' => $l2NodesCount > 0,
            'l2_nodes_count' => $l2NodesCount,
            'vlan' => $vlanNumber,
            'vlan_name' => $vlanName,
            'endpoint_mac' => $endpointMac,
            'fault_layer' => $faultLayer,
            'suspected_problem' => $suspectedProblem,
            'inference_note' => self::L2_INFERENCE_NOTE,
            'nodes' => $nodes,
        ];
    }

    /**
     * Shortest LLDP/CDP path from start device to any goal device (BFS, max depth).
     *
     * @param array<int, int> $goalIds
     * @param array<int, array<int, array<string, mixed>>> $adj
     * @return array<int, array<string, mixed>>
     */
    private static function bfsPath(int $startId, array $goalIds, array $adj, int $maxDepth = 5): array
    {
        $goalSet = array_fill_keys($goalIds, true);
        if (isset($goalSet[$startId])) {
            return [['device_id' => $startId, 'via_port_id' => 0, 'protocol' => 'fdb']];
        }

        $queue = [[['device_id' => $startId, 'via_port_id' => 0, 'protocol' => 'fdb']]];
        $visited = [$startId => true];
        $bestFallback = null;

        while ($queue !== []) {
            $path = array_shift($queue);
            $last = $path[count($path) - 1];
            $currId = (int) $last['device_id'];

            if (count($path) >= $maxDepth) {
                continue;
            }

            foreach ((array) ($adj[$currId] ?? []) as $edge) {
                $nextId = (int) $edge['neighbor_id'];
                if (isset($visited[$nextId])) {
                    continue;
                }
                $visited[$nextId] = true;
                $nextPath = $path;
                $nextPath[] = [
                    'device_id' => $nextId,
                    'via_port_id' => (int) ($edge['remote_port_id'] ?: $edge['local_port_id']),
                    'protocol' => (string) ($edge['protocol'] ?? 'lldp'),
                ];
                if (isset($goalSet[$nextId])) {
                    return $nextPath;
                }
                if ($bestFallback === null) {
                    $bestFallback = $nextPath;
                }
                $queue[] = $nextPath;
            }
        }

        return $bestFallback ?? [];
    }

    public static function normalizeMac(string $mac): string
    {
        $hex = strtolower((string) preg_replace('/[^0-9a-fA-F]/', '', $mac));
        if (strlen($hex) !== 12) {
            return '';
        }

        return implode(':', str_split($hex, 2));
    }

    private static function formatSpeed(int $bps): string
    {
        if ($bps >= 100_000_000_000) {
            return round($bps / 1_000_000_000).' Gbps';
        }
        if ($bps >= 1_000_000_000) {
            return round($bps / 1_000_000_000, 1).' Gbps';
        }
        if ($bps >= 1_000_000) {
            return round($bps / 1_000_000).' Mbps';
        }

        return $bps.' bps';
    }
}

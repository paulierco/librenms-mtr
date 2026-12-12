<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Services;

use LibreNMS\Plugins\Mtr\Contracts\LossClassification;

/**
 * Deterministic LAN vs. Firewall vs. WAN Responsibility Detection Engine.
 *
 * Evaluates combined Layer 2 (LLDP/CDP/FDB/LACP/interface telemetry) and
 * Layer 3 (MTR hop loss/latency) evidence across 6 organizational stages:
 *   1. Local access network
 *   2. LAN distribution
 *   3. LAN core
 *   4. Site firewall
 *   5. WAN edge reachability
 *   6. Remote destination
 *
 * Produces a grounded team escalation recommendation (LAN team, Security /
 * Firewall team, WAN team, or Application / Endpoint team) configurable by
 * hostname conventions, IP CIDRs, device groups, device roles, and handoff
 * interfaces.
 */
final class ResponsibilityDetector
{
    /**
     * Default organizational boundary classification rules.
     *
     * @return array<string, mixed>
     */
    public static function defaultRules(): array
    {
        return [
            'lan_team_name' => 'LAN team',
            'firewall_team_name' => 'Security / Firewall team',
            'wan_team_name' => 'WAN team',
            'lan_host_patterns' => ['sw-', 'acc', 'dist', 'core', 'ale', 'os6860', 'os6900', 'os9900', 'switch'],
            'firewall_host_patterns' => ['forti', 'fg-', 'fw-', 'firewall', 'palo', 'pa-', 'asa', 'checkpoint'],
            'wan_host_patterns' => ['velo', 'vce', 'wan', 'sdwan', 'mpls', 'isp', 'edge', 'pe-', 'carrier'],
            'lan_cidrs' => [],
            'wan_cidrs' => [],
            'lan_groups' => [],
            'firewall_groups' => [],
            'wan_groups' => [],
            'device_ownership' => [],
            'wan_handoff_interfaces' => [],
        ];
    }

    /**
     * Evaluate combined L2/L3 path + MTR trace and produce the 6-stage Network Diagnostics Summary
     * and recommended escalation team.
     *
     * @param array<string, mixed> $trace
     * @param array<string, mixed> $combinedL2L3
     * @param array<string, mixed> $rules
     * @return array{
     *   stages: array<int, array{key: string, label: string, status: string, detail: string, team: string}>,
     *   recommended_team: string,
     *   escalation_required: bool,
     *   severity: string,
     *   summary: string
     * }
     */
    public static function evaluate(array $trace, array $combinedL2L3 = [], array $rules = []): array
    {
        $cfg = array_merge(self::defaultRules(), $rules);
        $lanTeam = trim((string) ($cfg['lan_team_name'] ?? 'LAN team')) ?: 'LAN team';
        $fwTeam = trim((string) ($cfg['firewall_team_name'] ?? 'Security / Firewall team')) ?: 'Security / Firewall team';
        $wanTeam = trim((string) ($cfg['wan_team_name'] ?? 'WAN team')) ?: 'WAN team';

        $nodes = is_array($combinedL2L3['nodes'] ?? null) ? $combinedL2L3['nodes'] : [];
        $hops = is_array($trace['hops'] ?? null) ? $trace['hops'] : [];
        $summary = is_array($trace['summary'] ?? null) ? $trace['summary'] : [];

        // Initialize 6 canonical stages using explicit `unknown` (never defaulting missing telemetry to `healthy`)
        $stages = [
            'access' => ['key' => 'access', 'label' => 'Local access network', 'status' => 'unknown', 'detail' => 'Not observed', 'team' => $lanTeam, 'evidence_sources' => []],
            'distribution' => ['key' => 'distribution', 'label' => 'LAN distribution', 'status' => 'unknown', 'detail' => 'Not observed', 'team' => $lanTeam, 'evidence_sources' => []],
            'core' => ['key' => 'core', 'label' => 'LAN core', 'status' => 'unknown', 'detail' => 'Not observed', 'team' => $lanTeam, 'evidence_sources' => []],
            'firewall' => ['key' => 'firewall', 'label' => 'Site firewall', 'status' => 'unknown', 'detail' => 'Not observed', 'team' => $fwTeam, 'evidence_sources' => []],
            'wan_edge' => ['key' => 'wan_edge', 'label' => 'WAN edge reachability', 'status' => 'unknown', 'detail' => 'Not observed', 'team' => $wanTeam, 'evidence_sources' => []],
            'remote' => ['key' => 'remote', 'label' => 'Remote destination', 'status' => 'unknown', 'detail' => 'Not observed', 'team' => $wanTeam, 'evidence_sources' => []],
        ];

        $lastHop = $hops !== [] && is_array($hops[count($hops) - 1]) ? $hops[count($hops) - 1] : null;
        $lastHopConfirmed = $lastHop !== null && self::isLastHopConfirmedDestination($trace, $summary, $lastHop);

        // 1. Evaluate L2/L3 nodes from LanTopologyCorrelator
        foreach ($nodes as $n) {
            if (! is_array($n) || ($n['layer'] ?? '') === 'endpoint') {
                continue;
            }
            $prov = self::classifyNodeStageWithProvenance($n, $cfg);
            $stageKey = $prov['stage'];
            if ($stageKey === null || ! isset($stages[$stageKey])) {
                continue;
            }
            // 2.4: Missing node status must default to `unknown`, never `healthy`
            $nStatus = strtolower(trim((string) ($n['status'] ?? 'unknown'))) ?: 'unknown';
            $detail = self::formatStageDetail($n, $nStatus);
            $evSrc = strtolower((string) ($n['layer'] ?? '')) === 'l2' ? 'l2_topology' : 'l3_node';
            $stages[$stageKey] = self::mergeStage($stages[$stageKey], $nStatus, $detail, $prov['source'], $prov['confidence'], $evSrc);
        }

        // 2. Always evaluate raw MTR hops (even when partial L2/L3 nodes exist) and merge per stage with provenance
        if ($hops !== []) {
            $hopCount = count($hops);
            foreach ($hops as $idx => $h) {
                if (! is_array($h) || ! empty($h['is_timeout'])) {
                    continue;
                }
                if ($idx === $hopCount - 1 && $lastHopConfirmed) {
                    continue; // Confirmed destination hop is handled in Remote destination
                }
                $prov = self::classifyHopStageWithProvenance($h, $cfg);
                $stageKey = $prov['stage'];
                if ($stageKey === null || ! isset($stages[$stageKey])) {
                    continue;
                }
                $hStatus = LossClassification::isForwardingLoss($h, 5.0)
                    ? 'degraded'
                    : (! empty($h['latency_spike']) ? 'warning' : 'healthy');
                $effLoss = array_key_exists('forwarding_loss_pct', $h) && is_numeric($h['forwarding_loss_pct'])
                    ? (float) $h['forwarding_loss_pct']
                    : (float) ($h['loss'] ?? 0.0);
                $detail = $hStatus === 'degraded'
                    ? sprintf('%.0f%% packet loss', $effLoss)
                    : ($hStatus === 'warning' ? sprintf('%.1f ms latency', (float) ($h['avg'] ?? 0.0)) : 'Healthy');
                $stages[$stageKey] = self::mergeStage($stages[$stageKey], $hStatus, $detail, $prov['source'], $prov['confidence'], 'mtr_hop');
            }
        }

        // 3. Evaluate Remote destination ONLY when telemetry is actually present (never default missing telemetry to healthy)
        $hasRemoteTelemetry = array_key_exists('status', $summary)
            || array_key_exists('end_to_end_loss', $summary)
            || array_key_exists('destination_reached', $summary)
            || array_key_exists('path_completion', $summary)
            || $lastHopConfirmed;

        if ($hasRemoteTelemetry) {
            $e2eLoss = array_key_exists('end_to_end_loss', $summary) && is_numeric($summary['end_to_end_loss'])
                ? (float) $summary['end_to_end_loss']
                : null;
            $traceStatus = isset($summary['status']) ? strtolower(trim((string) $summary['status'])) : '';
            $pathCompletion = isset($summary['path_completion']) ? strtolower(trim((string) $summary['path_completion'])) : '';
            $destReached = array_key_exists('destination_reached', $summary) ? (bool) $summary['destination_reached'] : null;
            $avgRtt = array_key_exists('avg_rtt', $summary) && is_numeric($summary['avg_rtt']) ? (float) $summary['avg_rtt'] : 0.0;

            // Only fall back to last-hop metrics when the last hop's identity is confirmed as the destination
            if ($lastHopConfirmed && $lastHop !== null) {
                if ($e2eLoss === null && isset($lastHop['loss']) && is_numeric($lastHop['loss'])) {
                    $e2eLoss = (float) $lastHop['loss'];
                }
                if ($avgRtt <= 0.0 && isset($lastHop['avg']) && is_numeric($lastHop['avg'])) {
                    $avgRtt = (float) $lastHop['avg'];
                }
            }

            if ($pathCompletion === 'destination_filtered') {
                $stages['remote']['status'] = 'warning';
                $stages['remote']['detail'] = 'Destination filtered (no probe reply; penultimate hop responded)';
                $stages['remote']['path_completion'] = 'destination_filtered';
                $stages['remote']['classification_source'] = 'mtr_destination_filtered';
                $stages['remote']['classification_confidence'] = 'medium';
                $stages['remote']['evidence_sources'][] = 'mtr_summary';
            } elseif ($pathCompletion === 'incomplete_max_ttl') {
                $stages['remote']['status'] = 'degraded';
                $stages['remote']['detail'] = 'Incomplete path (max TTL reached; destination not confirmed)';
                $stages['remote']['path_completion'] = 'incomplete_max_ttl';
                $stages['remote']['classification_source'] = 'mtr_incomplete_max_ttl';
                $stages['remote']['classification_confidence'] = 'medium';
                $stages['remote']['evidence_sources'][] = 'mtr_summary';
            } elseif ($traceStatus === 'unreachable' || $pathCompletion === 'unreachable' || ($e2eLoss !== null && $e2eLoss >= 100.0)) {
                $stages['remote']['status'] = 'degraded';
                $stages['remote']['detail'] = ($destReached === false && $e2eLoss !== null && $e2eLoss < 100.0)
                    ? 'Destination not reached (trace terminated before target)'
                    : 'Unreachable (100% loss)';
                $stages['remote']['path_completion'] = $pathCompletion !== '' ? $pathCompletion : 'unreachable';
                $stages['remote']['classification_source'] = 'mtr_unreachable';
                $stages['remote']['classification_confidence'] = 'high';
                $stages['remote']['evidence_sources'][] = 'mtr_summary';
            } elseif ($destReached === false) {
                // Unconfirmed destination without explicit 100% loss / unreachable classification:
                // preserve differentiated state instead of asserting 100% packet loss
                $stages['remote']['status'] = $traceStatus === 'degraded' ? 'degraded' : 'warning';
                $stages['remote']['detail'] = 'Destination not confirmed (unresponsive to probe or filtered)';
                $stages['remote']['path_completion'] = $pathCompletion !== '' ? $pathCompletion : 'unconfirmed';
                $stages['remote']['classification_source'] = 'mtr_destination_unconfirmed';
                $stages['remote']['classification_confidence'] = 'low';
                $stages['remote']['evidence_sources'][] = 'mtr_summary';
            } elseif (($e2eLoss !== null && $e2eLoss >= 5.0) || $traceStatus === 'degraded') {
                $stages['remote']['status'] = 'degraded';
                $stages['remote']['detail'] = ($e2eLoss !== null && $e2eLoss >= 1.0)
                    ? sprintf('%s%% packet loss', rtrim(rtrim(number_format($e2eLoss, 1), '0'), '.'))
                    : ($avgRtt > 0.0 ? sprintf('Degraded (%.1f ms)', $avgRtt) : 'Degraded');
                $stages['remote']['evidence_sources'][] = 'mtr_summary';
            } elseif ($traceStatus === 'warning' || ($e2eLoss !== null && $e2eLoss >= 1.0)) {
                $stages['remote']['status'] = 'warning';
                $stages['remote']['detail'] = ($e2eLoss !== null && $e2eLoss >= 1.0)
                    ? sprintf('%.1f%% packet loss', $e2eLoss)
                    : ($avgRtt > 0.0 ? sprintf('Elevated latency (%.1f ms)', $avgRtt) : 'Warning');
                $stages['remote']['evidence_sources'][] = 'mtr_summary';
            } elseif ($traceStatus === 'healthy' || ($e2eLoss !== null && $destReached !== false)) {
                $stages['remote']['status'] = 'healthy';
                $stages['remote']['detail'] = 'Healthy';
                $stages['remote']['evidence_sources'][] = 'mtr_summary';
            }
        }

        // 4. Calculate coverage & LAN assessment BEFORE every final classification
        $firstFaultStage = null;
        $observedStagesCount = 0;
        foreach (['access', 'distribution', 'core', 'firewall', 'wan_edge', 'remote'] as $k) {
            if (! in_array($stages[$k]['status'], ['unknown', 'not_applicable'], true)) {
                $observedStagesCount++;
            }
            if ($firstFaultStage === null && in_array($stages[$k]['status'], ['degraded', 'warning'], true)) {
                $firstFaultStage = $stages[$k];
            }
        }

        $lanStages = [$stages['access']['status'], $stages['distribution']['status'], $stages['core']['status']];
        $lanObservedCount = count(array_filter($lanStages, static fn (string $s): bool => ! in_array($s, ['unknown', 'not_applicable'], true)));
        $lanDegradedCount = count(array_filter($lanStages, static fn (string $s): bool => in_array($s, ['degraded', 'warning'], true)));
        $lanUnknownCount = count(array_filter($lanStages, static fn (string $s): bool => $s === 'unknown'));
        $boundaryHealthy = ($stages['firewall']['status'] === 'healthy' || $stages['wan_edge']['status'] === 'healthy');
        $remoteHealthy = ($stages['remote']['status'] === 'healthy');
        $isPartialL2 = ! empty($combinedL2L3['partial_topology']);

        // Explicit 5-state LAN assessment (verified_healthy, partially_healthy, degraded, unknown, not_applicable)
        // A single healthy LAN core with unknown access/distribution/firewall/WAN-edge is `partially_healthy`, NOT `verified_healthy`.
        if ($lanDegradedCount > 0) {
            $lanAssessment = 'degraded';
        } elseif ($lanObservedCount === 0) {
            $lanAssessment = count(array_filter($lanStages, static fn (string $s): bool => $s === 'not_applicable')) === 3
                ? 'not_applicable'
                : 'unknown';
        } elseif (! $isPartialL2 && ($lanUnknownCount === 0 || ($lanObservedCount >= 1 && $boundaryHealthy))) {
            $lanAssessment = 'verified_healthy';
        } else {
            $lanAssessment = 'partially_healthy';
        }

        if ($observedStagesCount === 0) {
            return [
                'stages' => array_values($stages),
                'lan_assessment' => $lanAssessment,
                'recommended_team' => 'Insufficient evidence',
                'escalation_required' => false,
                'evidence_sufficient' => false,
                'severity' => 'unknown',
                'summary' => 'No LAN or MTR telemetry was observed for this path. Run an MTR trace and verify LibreNMS topology polling before escalating.',
            ];
        }

        if ($firstFaultStage === null) {
            $endToEndVerified = $remoteHealthy
                && ! $isPartialL2
                && in_array($lanAssessment, ['verified_healthy', 'not_applicable'], true);

            if ($endToEndVerified) {
                return [
                    'stages' => array_values($stages),
                    'lan_assessment' => $lanAssessment,
                    'recommended_team' => 'No escalation required',
                    'escalation_required' => false,
                    'evidence_sufficient' => true,
                    'severity' => 'healthy',
                    'summary' => 'Observed LAN, firewall, WAN edge, and destination telemetry all appear healthy.',
                ];
            }

            $observedNames = [];
            foreach (['access', 'distribution', 'core', 'firewall', 'wan_edge', 'remote'] as $k) {
                if ($stages[$k]['status'] === 'healthy') {
                    $observedNames[] = strtolower($stages[$k]['label']);
                }
            }
            $missingParts = [];
            if ($stages['access']['status'] === 'unknown') {
                $missingParts[] = 'access';
            }
            if ($stages['distribution']['status'] === 'unknown') {
                $missingParts[] = 'distribution';
            }
            if ($stages['core']['status'] === 'unknown') {
                $missingParts[] = 'core';
            }
            if ($stages['firewall']['status'] === 'unknown' && $stages['wan_edge']['status'] === 'unknown') {
                $missingParts[] = 'site boundary';
            } else {
                if ($stages['firewall']['status'] === 'unknown') {
                    $missingParts[] = 'site firewall';
                }
                if ($stages['wan_edge']['status'] === 'unknown') {
                    $missingParts[] = 'WAN edge';
                }
            }
            $observedText = $observedNames !== [] ? implode(', ', $observedNames) : 'observed components';
            $missingText = $missingParts !== [] ? ucfirst(implode(', ', $missingParts)).' visibility is incomplete.' : 'Some topology stages were not observed.';
            $e2eNote = $remoteHealthy
                ? 'Remote destination responded cleanly, but full LAN/boundary coverage remains partially verified.'
                : 'End-to-end health remains unverified.';

            return [
                'stages' => array_values($stages),
                'lan_assessment' => $lanAssessment,
                'recommended_team' => 'Partial assessment — no escalation',
                'escalation_required' => false,
                'evidence_sufficient' => false,
                'severity' => 'partial',
                'summary' => sprintf('The observed %s appears healthy. %s %s', $observedText, $missingText, $e2eNote),
            ];
        }

        $recTeam = $firstFaultStage['team'];
        $sev = $firstFaultStage['status'];

        if (in_array($firstFaultStage['key'], ['access', 'distribution', 'core'], true)) {
            $evidenceSufficient = true;
            $narrative = sprintf(
                'Fault detected in %s (%s). Investigate local LAN switching/uplinks before escalating to WAN.',
                strtolower($firstFaultStage['label']),
                $firstFaultStage['detail']
            );
        } elseif ($firstFaultStage['key'] === 'firewall') {
            $evidenceSufficient = ($lanAssessment === 'verified_healthy' || ($lanAssessment === 'partially_healthy' && $lanObservedCount >= 2));
            $narrative = $evidenceSufficient
                ? sprintf('Observed LAN stages appear healthy; degradation begins at %s (%s). Security / firewall investigation is recommended.', strtolower($firstFaultStage['label']), $firstFaultStage['detail'])
                : sprintf('Degradation observed at %s (%s), but local LAN coverage is incomplete (%s). Verify LAN uplink health alongside firewall investigation.', strtolower($firstFaultStage['label']), $firstFaultStage['detail'], str_replace('_', ' ', $lanAssessment));
        } elseif ($lanAssessment !== 'verified_healthy' && ! $boundaryHealthy) {
            // Destination is unreachable/degraded, but LAN + site egress boundary are not verified healthy -> Insufficient evidence!
            $recTeam = 'Insufficient evidence';
            $evidenceSufficient = false;
            $narrative = $lanAssessment === 'partially_healthy'
                ? sprintf(
                    'Destination shows %s, but only partial LAN telemetry was observed (other LAN and site boundary stages are unknown). Collect full LAN/boundary telemetry before escalating to %s.',
                    strtolower($firstFaultStage['detail']),
                    $wanTeam
                )
                : sprintf(
                    'Destination shows %s, but local LAN and site boundary stages were not observed. Collect LAN/switch telemetry before escalating to %s.',
                    strtolower($firstFaultStage['detail']),
                    $wanTeam
                );
        } else {
            $evidenceSufficient = true;
            $narrative = 'Available LAN telemetry does not show an obvious fault. Further WAN investigation is recommended.';
        }

        return [
            'stages' => array_values($stages),
            'lan_assessment' => $lanAssessment,
            'recommended_team' => $recTeam,
            'classification_source' => $firstFaultStage['classification_source'] ?? 'mtr_destination',
            'classification_confidence' => $firstFaultStage['classification_confidence'] ?? ($evidenceSufficient ? 'high' : 'low'),
            'escalation_required' => $evidenceSufficient,
            'evidence_sufficient' => $evidenceSufficient,
            'severity' => $sev,
            'summary' => $narrative,
        ];
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $cfg
     * @return array{stage: ?string, source: string, confidence: string}
     */
    private static function classifyNodeStageWithProvenance(array $node, array $cfg): array
    {
        $validStages = ['access', 'distribution', 'core', 'firewall', 'wan_edge'];

        // 1. Explicit administrator-defined device ownership
        $ownership = is_array($cfg['device_ownership'] ?? null) ? $cfg['device_ownership'] : [];
        $devId = isset($node['device_id']) && is_numeric($node['device_id']) ? (string) $node['device_id'] : '';
        $titleRaw = trim((string) ($node['title'] ?? ''));
        if ($devId !== '' && isset($ownership[$devId]) && in_array($ownership[$devId], $validStages, true)) {
            return ['stage' => (string) $ownership[$devId], 'source' => 'explicit_device_ownership', 'confidence' => 'high'];
        }
        if ($titleRaw !== '' && isset($ownership[$titleRaw]) && in_array($ownership[$titleRaw], $validStages, true)) {
            return ['stage' => (string) $ownership[$titleRaw], 'source' => 'explicit_device_ownership', 'confidence' => 'high'];
        }

        // 2. LibreNMS device group membership
        $devGroups = array_map(static fn ($g): string => strtolower(trim((string) $g)), (array) ($node['device_groups'] ?? []));
        if ($devGroups !== []) {
            if (self::intersectsGroups($devGroups, (array) ($cfg['firewall_groups'] ?? []))) {
                return ['stage' => 'firewall', 'source' => 'librenms_device_group', 'confidence' => 'high'];
            }
            if (self::intersectsGroups($devGroups, (array) ($cfg['wan_groups'] ?? []))) {
                return ['stage' => 'wan_edge', 'source' => 'librenms_device_group', 'confidence' => 'high'];
            }
            if (self::intersectsGroups($devGroups, (array) ($cfg['lan_groups'] ?? []))) {
                $role = strtolower((string) ($node['role'] ?? ''));

                return [
                    'stage' => in_array($role, ['access', 'distribution', 'core'], true) ? $role : 'core',
                    'source' => 'librenms_device_group',
                    'confidence' => 'high',
                ];
            }
        }

        // 3. Nautobot / device role
        $role = strtolower((string) ($node['nautobot_role'] ?? ($node['role'] ?? '')));
        if (in_array($role, ['access', 'distribution', 'core'], true)) {
            return ['stage' => $role, 'source' => ! empty($node['nautobot_role']) ? 'nautobot_role' : 'device_role', 'confidence' => 'high'];
        }
        if ($role === 'firewall') {
            return ['stage' => 'firewall', 'source' => ! empty($node['nautobot_role']) ? 'nautobot_role' : 'device_role', 'confidence' => 'high'];
        }
        if ($role === 'wan' || $role === 'wan_edge') {
            return ['stage' => 'wan_edge', 'source' => ! empty($node['nautobot_role']) ? 'nautobot_role' : 'device_role', 'confidence' => 'high'];
        }

        // 4. Configured handoff interface ownership
        $iface = strtolower((string) ($node['uplink_interface'] ?? ($node['interface'] ?? '')));
        if ($iface !== '' && self::matchesAnyPattern($iface, (array) ($cfg['wan_handoff_interfaces'] ?? []))) {
            return ['stage' => 'wan_edge', 'source' => 'handoff_interface', 'confidence' => 'medium'];
        }

        // 5. IP prefix classification (Nautobot/custom prefix_classification or configured CIDRs)
        $pfxLabel = strtolower(trim((string) ($node['prefix_classification'] ?? '')));
        $ip = (string) ($node['ip'] ?? '');
        if ($pfxLabel !== '') {
            if (str_contains($pfxLabel, 'wan') || str_contains($pfxLabel, 'transit')) {
                return ['stage' => 'wan_edge', 'source' => 'ip_prefix_classification', 'confidence' => 'medium'];
            }
            if (str_contains($pfxLabel, 'lan') || str_contains($pfxLabel, 'ot') || str_contains($pfxLabel, 'datacenter') || str_contains($pfxLabel, 'management')) {
                return ['stage' => 'core', 'source' => 'ip_prefix_classification', 'confidence' => 'medium'];
            }
        }
        if (self::ipInCidrs($ip, (array) ($cfg['wan_cidrs'] ?? []))) {
            return ['stage' => 'wan_edge', 'source' => 'ip_prefix_classification', 'confidence' => 'medium'];
        }
        if (self::ipInCidrs($ip, (array) ($cfg['lan_cidrs'] ?? []))) {
            return ['stage' => 'core', 'source' => 'ip_prefix_classification', 'confidence' => 'medium'];
        }

        // 6. Hostname pattern (fallback only)
        $text = strtolower($titleRaw.' '.(string) ($node['subtitle'] ?? ''));
        if (self::matchesAnyPattern($text, (array) ($cfg['firewall_host_patterns'] ?? []))) {
            return ['stage' => 'firewall', 'source' => 'hostname_pattern', 'confidence' => 'low'];
        }
        if (self::matchesAnyPattern($text, (array) ($cfg['wan_host_patterns'] ?? []))) {
            return ['stage' => 'wan_edge', 'source' => 'hostname_pattern', 'confidence' => 'low'];
        }
        if (self::matchesAnyPattern($text, (array) ($cfg['lan_host_patterns'] ?? []))) {
            return ['stage' => 'core', 'source' => 'hostname_pattern', 'confidence' => 'low'];
        }

        // 7. Unknown
        return ['stage' => null, 'source' => 'unknown', 'confidence' => 'none'];
    }

    /**
     * Confirm whether the last observed MTR hop actually represents the requested destination.
     *
     * @param array<string, mixed> $trace
     * @param array<string, mixed> $summary
     * @param array<string, mixed> $lastHop
     */
    private static function isLastHopConfirmedDestination(array $trace, array $summary, array $lastHop): bool
    {
        if (! empty($lastHop['is_timeout'])) {
            return false;
        }
        if (array_key_exists('destination_reached', $summary)) {
            return (bool) $summary['destination_reached'];
        }

        $hopIp = trim((string) ($lastHop['ip'] ?? ''));
        $hopHost = strtolower(trim((string) ($lastHop['host'] ?? '')));
        $candidates = array_filter([
            trim((string) ($summary['resolved_target'] ?? '')),
            trim((string) ($summary['requested_target'] ?? '')),
            trim((string) ($trace['resolved_target'] ?? '')),
            trim((string) ($trace['target'] ?? '')),
        ], static fn (string $v): bool => $v !== '');

        if ($candidates === []) {
            return false;
        }

        $hopBin = $hopIp !== '' && filter_var($hopIp, FILTER_VALIDATE_IP) !== false ? @inet_pton($hopIp) : false;
        foreach ($candidates as $cand) {
            if ($hopBin !== false && filter_var($cand, FILTER_VALIDATE_IP) !== false) {
                $candBin = @inet_pton($cand);
                if ($candBin !== false && $hopBin === $candBin) {
                    return true;
                }
            }
            $candLower = strtolower($cand);
            if (($hopIp !== '' && strtolower($hopIp) === $candLower) || ($hopHost !== '' && $hopHost === $candLower)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $hop
     * @param array<string, mixed> $cfg
     * @return array{stage: ?string, source: string, confidence: string}
     */
    private static function classifyHopStageWithProvenance(array $hop, array $cfg): array
    {
        return self::classifyNodeStageWithProvenance([
            'device_id' => $hop['librenms_device_id'] ?? null,
            'title' => (string) ($hop['librenms_hostname'] ?? ($hop['host'] ?? '')),
            'subtitle' => (string) ($hop['owner_label'] ?? ''),
            'ip' => (string) ($hop['ip'] ?? ''),
            'interface' => (string) ($hop['librenms_interface'] ?? ''),
            'device_groups' => (array) ($hop['device_groups'] ?? []),
            'nautobot_role' => (string) ($hop['nautobot_role'] ?? ''),
            'prefix_classification' => (string) ($hop['prefix_classification'] ?? ''),
            'role' => strtolower((string) ($hop['kind'] ?? '')) === 'isp' ? 'wan' : '',
        ], $cfg);
    }

    /**
     * @param array<int, string> $deviceGroupsLower
     * @param array<int, mixed> $configuredGroups
     */
    private static function intersectsGroups(array $deviceGroupsLower, array $configuredGroups): bool
    {
        foreach ($configuredGroups as $cg) {
            $needle = strtolower(trim((string) $cg));
            if ($needle !== '' && in_array($needle, $deviceGroupsLower, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $node
     */
    private static function formatStageDetail(array $node, string $status): string
    {
        if ($status === 'healthy') {
            return 'Healthy';
        }
        if (! empty($node['badge'])) {
            return (string) $node['badge'];
        }
        if (! empty($node['subtitle'])) {
            return (string) $node['subtitle'];
        }

        return ucfirst($status);
    }

    /**
     * @param array<string, mixed> $current
     * @return array<string, mixed>
     */
    private static function mergeStage(
        array $current,
        string $newStatus,
        string $newDetail,
        ?string $source = null,
        ?string $confidence = null,
        ?string $evidenceSource = null
    ): array {
        if ($evidenceSource !== null && $evidenceSource !== '') {
            $existingSources = is_array($current['evidence_sources'] ?? null) ? $current['evidence_sources'] : [];
            if (! in_array($evidenceSource, $existingSources, true)) {
                $existingSources[] = $evidenceSource;
            }
            $current['evidence_sources'] = $existingSources;
        }

        $rank = ['unknown' => 0, 'not_observed' => 0, 'not_applicable' => 0, 'healthy' => 1, 'warning' => 2, 'degraded' => 3];
        $confRank = ['none' => 0, 'low' => 1, 'medium' => 2, 'high' => 3];
        $curRank = $rank[$current['status']] ?? 0;
        $newRank = $rank[$newStatus] ?? 0;

        if ($newRank > $curRank) {
            $current['status'] = $newStatus;
            $current['detail'] = $newDetail;
            if ($source !== null) {
                $current['classification_source'] = $source;
            }
            if ($confidence !== null) {
                $current['classification_confidence'] = $confidence;
            }
        } elseif ($newRank === $curRank && $newRank > 0) {
            $curConf = $confRank[(string) ($current['classification_confidence'] ?? 'none')] ?? 0;
            $newConf = $confRank[(string) ($confidence ?? 'none')] ?? 0;
            if ($newConf > $curConf) {
                if ($source !== null) {
                    $current['classification_source'] = $source;
                }
                if ($confidence !== null) {
                    $current['classification_confidence'] = $confidence;
                }
            }
        }

        return $current;
    }

    /**
     * @param array<int, mixed> $patterns
     */
    private static function matchesAnyPattern(string $haystack, array $patterns): bool
    {
        foreach ($patterns as $p) {
            $needle = strtolower(trim((string) $p));
            if ($needle !== '' && str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int, mixed> $cidrs
     */
    private static function ipInCidrs(string $ip, array $cidrs): bool
    {
        if ($ip === '' || $cidrs === []) {
            return false;
        }
        foreach ($cidrs as $c) {
            $cidr = trim((string) $c);
            if ($cidr !== '' && ProbeSecurityPolicy::ipMatchesCidr($ip, $cidr)) {
                return true;
            }
        }

        return false;
    }
}

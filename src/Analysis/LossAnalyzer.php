<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Analysis;

use LibreNMS\Plugins\Mtr\Contracts\LossClassification;
use LibreNMS\Plugins\Mtr\Services\MtrRunner;

/**
 * Canonical packet-loss and reachability analyzer facade.
 *
 * Delegates directly to `MtrRunner::analyzeHops()` and `LossClassification`
 * so every consumer (Device MTR tab, REST API, MCP server, Fleet dashboard,
 * Site Workspace, Responsibility Detector, and Incident Correlator) shares
 * identical destination-verification and loss-classification semantics.
 */
final class LossAnalyzer
{
    /**
     * Analyze packet loss, destination reachability, max-TTL exhaustion, and routing loops.
     *
     * @param array<int, array<string, mixed>> $hops
     * @return array{
     *   end_to_end_loss: float,
     *   reachable: bool,
     *   destination_reached: bool,
     *   path_completion: string,
     *   status: string,
     *   max_ttl_exceeded: bool,
     *   rate_limited_hops: array<int, int>,
     *   persistent_loss_start_hop: ?int,
     *   routing_loop_detected: bool,
     *   loop_ips: array<int, string>
     * }
     */
    public static function analyze(array $hops, string $target = '', int $maxHops = 30): array
    {
        $canonical = MtrRunner::analyzeHops($hops, null, null, $target !== '' ? $target : null, $maxHops);
        $analyzedHops = $canonical['hops'];
        $summary = $canonical['summary'];

        $rateLimitedHops = [];
        $persistentLossStartHop = null;
        $seenIps = [];
        $loopIps = [];

        foreach ($analyzedHops as $i => $h) {
            $hopNum = (int) ($h['hop'] ?? ($i + 1));
            $ip = (string) ($h['ip'] ?? '');

            if ($ip !== '' && empty($h['is_timeout'])) {
                if (isset($seenIps[$ip]) || ! empty($h['is_routing_loop'])) {
                    $loopIps[$ip] = true;
                }
                $seenIps[$ip] = $hopNum;
            }

            if (LossClassification::isBenignRateLimit($h)) {
                $rateLimitedHops[] = $hopNum;
            } elseif ($persistentLossStartHop === null && LossClassification::isForwardingLoss($h, 1.0)) {
                $persistentLossStartHop = $hopNum;
            }
        }

        $destReached = ! empty($summary['destination_reached']);
        $pathCompletion = (string) ($summary['path_completion'] ?? ($destReached ? 'reached' : 'unreachable'));

        return [
            'end_to_end_loss' => round((float) ($summary['end_to_end_loss'] ?? 100.0), 1),
            'reachable' => $destReached,
            'destination_reached' => $destReached,
            'path_completion' => $pathCompletion,
            'status' => (string) ($summary['status'] ?? 'unreachable'),
            'max_ttl_exceeded' => $pathCompletion === 'incomplete_max_ttl',
            'rate_limited_hops' => $rateLimitedHops,
            'persistent_loss_start_hop' => $persistentLossStartHop,
            'routing_loop_detected' => $loopIps !== [],
            'loop_ips' => array_values(array_keys($loopIps)),
        ];
    }
}

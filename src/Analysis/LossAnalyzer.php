<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Analysis;

/**
 * Deterministic packet-loss and reachability analyzer.
 *
 * Separates control-plane ICMP rate limiting (loss at hop N that disappears at
 * subsequent hops) from true forwarding-plane packet loss, unreachable destinations,
 * and max-TTL exhaustion without reaching the target.
 */
final class LossAnalyzer
{
    /**
     * Analyze packet loss, reachability, and max-TTL exhaustion across parsed hops.
     *
     * @param array<int, array<string, mixed>> $hops
     * @return array{
     *   end_to_end_loss: float,
     *   reachable: bool,
     *   max_ttl_exceeded: bool,
     *   rate_limited_hops: array<int, int>,
     *   persistent_loss_start_hop: ?int,
     *   routing_loop_detected: bool,
     *   loop_ips: array<int, string>
     * }
     */
    public static function analyze(array $hops, string $target = '', int $maxHops = 30): array
    {
        $n = count($hops);
        if ($n === 0) {
            return [
                'end_to_end_loss' => 100.0,
                'reachable' => false,
                'max_ttl_exceeded' => false,
                'rate_limited_hops' => [],
                'persistent_loss_start_hop' => null,
                'routing_loop_detected' => false,
                'loop_ips' => [],
            ];
        }

        $lastHop = $hops[$n - 1];
        $lastLoss = (float) ($lastHop['loss'] ?? 100.0);
        $lastTimeout = ! empty($lastHop['is_timeout']);
        $lastIp = (string) ($lastHop['ip'] ?? '');
        $lastHost = (string) ($lastHop['host'] ?? '');

        $reachedTarget = false;
        if (! $lastTimeout && $lastLoss < 100.0) {
            if ($target === '') {
                $reachedTarget = true;
            } else {
                $normTarget = strtolower(trim($target));
                $reachedTarget = (
                    ($lastIp !== '' && strtolower($lastIp) === $normTarget)
                    || ($lastHost !== '' && strtolower($lastHost) === $normTarget)
                    || ($n < $maxHops)
                );
            }
        }

        $maxTtlExceeded = ($n >= $maxHops && ! $reachedTarget);
        $reachable = ! $lastTimeout && $lastLoss < 100.0 && ! $maxTtlExceeded;
        $endToEndLoss = $reachable ? $lastLoss : 100.0;

        $rateLimitedHops = [];
        $persistentLossStartHop = null;
        $seenIps = [];
        $loopIps = [];

        foreach ($hops as $i => $h) {
            $hopNum = (int) ($h['hop'] ?? ($i + 1));
            $loss = (float) ($h['loss'] ?? 0.0);
            $ip = (string) ($h['ip'] ?? '');

            if ($ip !== '' && empty($h['is_timeout'])) {
                if (isset($seenIps[$ip]) || ! empty($h['is_routing_loop'])) {
                    $loopIps[$ip] = true;
                }
                $seenIps[$ip] = $hopNum;
            }

            if ($loss < 5.0 || ! empty($h['is_timeout'])) {
                continue;
            }

            // Check if subsequent responding hops have significantly lower loss (< 2%)
            $recoversLater = false;
            for ($j = $i + 1; $j < $n; $j++) {
                if (! empty($hops[$j]['is_timeout'])) {
                    continue;
                }
                if ((float) ($hops[$j]['loss'] ?? 100.0) < 2.0) {
                    $recoversLater = true;
                    break;
                }
            }

            if ($recoversLater) {
                $rateLimitedHops[] = $hopNum;
            } elseif ($persistentLossStartHop === null) {
                $persistentLossStartHop = $hopNum;
            }
        }

        return [
            'end_to_end_loss' => round($endToEndLoss, 1),
            'reachable' => $reachable,
            'max_ttl_exceeded' => $maxTtlExceeded,
            'rate_limited_hops' => $rateLimitedHops,
            'persistent_loss_start_hop' => $persistentLossStartHop,
            'routing_loop_detected' => $loopIps !== [],
            'loop_ips' => array_values(array_keys($loopIps)),
        ];
    }
}

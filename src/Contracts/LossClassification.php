<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Contracts;

/**
 * Canonical hop packet-loss classification shared across MtrRunner,
 * LossAnalyzer, HopEnricher, LanTopologyCorrelator, ResponsibilityDetector,
 * and FleetIncidentCorrelator.
 */
enum LossClassification: string
{
    case NONE = 'none';
    case RATE_LIMITED = 'rate_limited';
    case LOSS_ORIGIN = 'loss_origin';
    case LOSS_PROPAGATED = 'loss_propagated';
    case TARGET_UNREACHABLE = 'target_unreachable';
    case DESTINATION_FILTERED = 'destination_filtered';
    case INCOMPLETE_PATH = 'incomplete_path';
    case TIMEOUT = 'timeout';

    /**
     * Returns true when a hop's loss is benign control-plane ICMP rate limiting
     * (downstream hops and destination see no propagating forwarding loss).
     *
     * @param array<string, mixed> $hop
     */
    public static function isBenignRateLimit(array $hop): bool
    {
        $cls = strtolower(trim((string) ($hop['loss_classification'] ?? '')));
        $type = strtolower(trim((string) ($hop['loss_type'] ?? '')));

        if (in_array($cls, [self::RATE_LIMITED->value, 'icmp_rate_limit'], true) || $type === 'icmp_response_loss') {
            return true;
        }

        // If forwarding_loss_pct was explicitly computed as 0.0 while raw loss > 0, it is ICMP-only loss
        if (array_key_exists('forwarding_loss_pct', $hop) && is_numeric($hop['forwarding_loss_pct'])) {
            $fwdLoss = (float) $hop['forwarding_loss_pct'];
            $rawLoss = (float) ($hop['loss'] ?? 0.0);
            if ($rawLoss >= 1.0 && $fwdLoss < 1.0 && $cls !== self::TARGET_UNREACHABLE->value) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns true when a hop exhibits true forwarding-plane packet loss
     * (excluding benign control-plane ICMP rate limiting).
     *
     * @param array<string, mixed> $hop
     */
    public static function isForwardingLoss(array $hop, float $thresholdPct = 5.0): bool
    {
        if (! empty($hop['is_timeout']) || self::isBenignRateLimit($hop)) {
            return false;
        }

        $cls = strtolower(trim((string) ($hop['loss_classification'] ?? '')));
        if (in_array($cls, [self::LOSS_ORIGIN->value, self::LOSS_PROPAGATED->value, self::TARGET_UNREACHABLE->value], true)) {
            $effectiveLoss = array_key_exists('forwarding_loss_pct', $hop) && is_numeric($hop['forwarding_loss_pct'])
                ? (float) $hop['forwarding_loss_pct']
                : (float) ($hop['loss'] ?? 0.0);

            return $effectiveLoss >= $thresholdPct || $cls === self::TARGET_UNREACHABLE->value;
        }

        // Unclassified hop fallback: use forwarding_loss_pct when present, else raw loss
        if (array_key_exists('forwarding_loss_pct', $hop) && is_numeric($hop['forwarding_loss_pct'])) {
            return (float) $hop['forwarding_loss_pct'] >= $thresholdPct;
        }

        return (float) ($hop['loss'] ?? 0.0) >= $thresholdPct;
    }
}

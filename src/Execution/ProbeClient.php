<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Execution;

use LibreNMS\Plugins\Mtr\Contracts\ErrorCode;
use LibreNMS\Plugins\Mtr\Contracts\MtrException;

/**
 * Shared HTTP probe execution helpers:
 *  - Enforces maximum HTTP response body size (prevents OOM from misbehaving probes)
 *  - Builds signed HMAC + Nonce headers (mandatory when require_probe_secret is enabled)
 *  - Extracts actual per-probe duration from cURL transfer metadata
 */
final class ProbeClient
{
    public const MAX_HTTP_RESPONSE_BYTES = 4194304; // 4 MiB

    /**
     * Build signed HTTP headers for a remote `mtr-probe.py` request.
     *
     * @param array<string, mixed> $vantage
     * @param array<string, mixed> $settings
     * @return array<int, string>
     */
    public static function buildSignedHeaders(
        string $body,
        array $vantage,
        array $settings,
        string $requestUser = 'system'
    ): array {
        $secret = (string) ($vantage['secret'] ?? '');
        $requireSecret = array_key_exists('require_probe_secret', $settings)
            ? (bool) $settings['require_probe_secret']
            : true;

        if ($requireSecret && $secret === '') {
            $name = (string) ($vantage['name'] ?? $vantage['id'] ?? 'probe');
            throw new MtrException(
                ErrorCode::AUTH_REQUIRED,
                "Remote probe '{$name}' requires an HMAC secret in production mode."
            );
        }

        $ts = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $headers = [
            'Content-Type: application/json',
            'Accept: application/json',
            'X-Mtr-Timestamp: '.$ts,
            'X-Mtr-Nonce: '.$nonce,
            'X-Mtr-User: '.($requestUser !== '' ? $requestUser : 'system'),
        ];

        if ($secret !== '') {
            $sig = hash_hmac('sha256', $ts.'.'.$nonce.'.'.$body, $secret);
            $headers[] = 'X-Mtr-Signature: '.$sig;
        }

        return $headers;
    }

    /**
     * Guard a raw HTTP response string against maximum allowed byte size.
     */
    public static function assertResponseSize(string $response, int $maxBytes = self::MAX_HTTP_RESPONSE_BYTES): string
    {
        if (strlen($response) > $maxBytes) {
            throw new MtrException(
                ErrorCode::RESPONSE_TOO_LARGE,
                "Remote probe response exceeded maximum size ({$maxBytes} bytes)."
            );
        }

        return $response;
    }

    /**
     * Compute actual per-handle request duration in milliseconds from cURL metadata.
     */
    public static function handleDurationMs(mixed $ch, float $fallbackStartedAt): int
    {
        $totalSec = (float) curl_getinfo($ch, CURLINFO_TOTAL_TIME);
        if ($totalSec > 0.0) {
            return (int) round($totalSec * 1000.0);
        }

        return (int) round((microtime(true) - $fallbackStartedAt) * 1000.0);
    }
}

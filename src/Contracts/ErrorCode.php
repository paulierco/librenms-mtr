<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Contracts;

/**
 * Structured error codes for deterministic API, MCP, and probe error handling.
 */
enum ErrorCode: string
{
    case INVALID_TARGET = 'MTR_INVALID_TARGET';
    case INVALID_PARAMETER = 'MTR_INVALID_PARAMETER';
    case AUTH_REQUIRED = 'MTR_AUTH_REQUIRED';
    case AUTH_INVALID = 'MTR_AUTH_INVALID';
    case POLICY_DENIED = 'MTR_POLICY_DENIED';
    case RATE_LIMITED = 'MTR_RATE_LIMITED';
    case PROBE_NOT_FOUND = 'MTR_PROBE_NOT_FOUND';
    case PROBE_UNREACHABLE = 'MTR_PROBE_UNREACHABLE';
    case PROBE_TIMEOUT = 'MTR_PROBE_TIMEOUT';
    case BINARY_UNAVAILABLE = 'MTR_BINARY_UNAVAILABLE';
    case PROCESS_FAILED = 'MTR_PROCESS_FAILED';
    case OUTPUT_TRUNCATED = 'MTR_OUTPUT_TRUNCATED';
    case RESPONSE_TOO_LARGE = 'MTR_RESPONSE_TOO_LARGE';
    case PARSE_FAILED = 'MTR_PARSE_FAILED';
    case NOT_FOUND = 'MTR_NOT_FOUND';

    public function httpStatus(): int
    {
        return match ($this) {
            self::INVALID_TARGET, self::INVALID_PARAMETER => 422,
            self::AUTH_REQUIRED, self::AUTH_INVALID => 401,
            self::POLICY_DENIED => 403,
            self::RATE_LIMITED => 429,
            self::PROBE_NOT_FOUND, self::NOT_FOUND => 404,
            self::PROBE_TIMEOUT => 504,
            self::PROBE_UNREACHABLE, self::BINARY_UNAVAILABLE => 502,
            self::PROCESS_FAILED, self::OUTPUT_TRUNCATED, self::RESPONSE_TOO_LARGE, self::PARSE_FAILED => 500,
        };
    }
}

<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Contracts;

use RuntimeException;
use Throwable;

/**
 * Domain exception carrying a structured ErrorCode while remaining a RuntimeException
 * for full backward compatibility with existing catch blocks.
 */
final class MtrException extends RuntimeException
{
    public function __construct(
        private readonly ErrorCode $errorCode,
        string $message,
        ?Throwable $previous = null
    ) {
        parent::__construct($message, $errorCode->httpStatus(), $previous);
    }

    public function errorCode(): ErrorCode
    {
        return $this->errorCode;
    }

    public function httpStatus(): int
    {
        return $this->errorCode->httpStatus();
    }
}

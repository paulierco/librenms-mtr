<?php

declare(strict_types=1);

namespace LibreNMS\Plugins\Mtr\Contracts;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tracks partial telemetry collection failures instead of swallowing DB/schema
 * exceptions silently. Logs detailed underlying exceptions internally and emits
 * structured `telemetry_complete`, `unavailable_sources`, and `warnings` metadata.
 */
final class TelemetryStatus
{
    /** @var array<string, bool> */
    private array $unavailable = [];

    /** @var array<int, string> */
    private array $warnings = [];

    public function recordFailure(string $source, string $warning, Throwable $exception): void
    {
        $cleanSource = trim($source);
        if ($cleanSource !== '') {
            $this->unavailable[$cleanSource] = true;
        }
        $cleanWarn = trim($warning);
        if ($cleanWarn !== '' && ! in_array($cleanWarn, $this->warnings, true)) {
            $this->warnings[] = $cleanWarn;
        }

        if (class_exists(Log::class)) {
            try {
                Log::warning('[librenms-mtr] Telemetry source unavailable', [
                    'source' => $cleanSource,
                    'warning' => $cleanWarn,
                    'exception' => $exception::class,
                    'message' => $exception->getMessage(),
                ]);
            } catch (Throwable) {
                // Logging facade unavailable in standalone test context
            }
        }
    }

    public function isComplete(): bool
    {
        return $this->unavailable === [];
    }

    /**
     * @return array{telemetry_complete: bool, unavailable_sources: array<int, string>, warnings: array<int, string>}
     */
    public function toArray(): array
    {
        return [
            'telemetry_complete' => $this->isComplete(),
            'unavailable_sources' => array_values(array_keys($this->unavailable)),
            'warnings' => $this->warnings,
        ];
    }
}

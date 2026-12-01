<?php

namespace App\Domain\AI\Support;

/**
 * Helps keep synchronous AI HTTP work inside PHP's request execution limit.
 *
 * When max_execution_time is active, Guzzle timeouts must fire before PHP's
 * FatalError so callers can return a user-safe failure instead of crashing.
 */
final class AiRequestTimeBudget
{
    /**
     * Remaining seconds before PHP max_execution_time, or null when unlimited/unknown.
     */
    public static function remainingExecutionSeconds(): ?float
    {
        $maxExecution = (int) ini_get('max_execution_time');
        if ($maxExecution <= 0) {
            return null;
        }

        $started = $_SERVER['REQUEST_TIME_FLOAT'] ?? null;
        if (! is_numeric($started)) {
            return (float) $maxExecution;
        }

        $elapsed = microtime(true) - (float) $started;

        return max(0.0, (float) $maxExecution - $elapsed);
    }

    /**
     * Cap an HTTP timeout so the client can throw before PHP fatalizes the request.
     *
     * @param  int  $bufferSeconds  Reserved for response handling after HTTP returns/fails
     */
    public static function capTimeoutSeconds(int $configuredTimeout, int $bufferSeconds = 2): int
    {
        $configuredTimeout = max(1, $configuredTimeout);
        $remaining = self::remainingExecutionSeconds();

        if ($remaining === null) {
            return $configuredTimeout;
        }

        $usable = (int) floor($remaining - max(0, $bufferSeconds));

        if ($usable < 1) {
            return 1;
        }

        return min($configuredTimeout, $usable);
    }

    /**
     * Whether a follow-up synchronous AI call can still run safely.
     */
    public static function hasTimeForSeconds(int $neededSeconds, int $bufferSeconds = 2): bool
    {
        $remaining = self::remainingExecutionSeconds();
        if ($remaining === null) {
            return true;
        }

        return $remaining >= ($neededSeconds + max(0, $bufferSeconds));
    }
}

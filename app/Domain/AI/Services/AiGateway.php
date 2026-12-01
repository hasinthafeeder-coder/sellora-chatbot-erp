<?php

namespace App\Domain\AI\Services;

use App\Domain\AI\Contracts\AiGatewayInterface;
use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiGatewayRequest;
use App\Domain\AI\Data\AiGatewayResult;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shared AI gateway: centralizes provider calls, bounded retries, and telemetry.
 *
 * Does not persist messages or record tenant billing.
 */
class AiGateway implements AiGatewayInterface
{
    public function __construct(
        private readonly AIProviderInterface $provider,
        private readonly AiRequestTelemetry $telemetry,
    ) {}

    public function generate(AiGatewayRequest $request): AiGatewayResult
    {
        $requestId = $request->correlationId !== null && $request->correlationId !== ''
            ? $request->correlationId
            : (string) Str::uuid();

        $maxAttempts = $this->maxAttempts($request);
        $startedAt = hrtime(true);
        $attempt = 0;
        $lastException = null;
        $model = $request->model ?? (string) config('ai.gemini.model');

        while ($attempt < $maxAttempts) {
            $attempt++;

            if ($attempt > 1 && ! $this->hasBudgetForAnotherAttempt($startedAt)) {
                break;
            }

            try {
                $response = $this->provider->complete(
                    $request->systemPrompt,
                    $request->userMessage,
                    $request->providerOptions(),
                );

                $durationMs = $this->elapsedMs($startedAt);
                $resolvedModel = $response->model ?? $model;

                $result = new AiGatewayResult(
                    text: $response->text,
                    provider: $response->provider !== '' ? $response->provider : $this->provider->name(),
                    model: $resolvedModel,
                    usage: $response->usage,
                    outcome: AiRequestOutcome::Success,
                    requestId: $requestId,
                    attemptCount: $attempt,
                    durationMs: $durationMs,
                    providerRequestId: $response->providerRequestId,
                );

                $this->telemetry->recordSuccess($request, $result);

                return $result;
            } catch (AiGatewayException $e) {
                $lastException = $e;
                $model = $e->model ?? $model;

                if (! $e->isRetryable() || $attempt >= $maxAttempts) {
                    break;
                }

                if (! $this->hasBudgetForAnotherAttempt($startedAt)) {
                    break;
                }

                $this->sleepBeforeRetry($e, $attempt, $startedAt);
            } catch (Throwable $e) {
                $lastException = new AiGatewayException(
                    message: 'AI provider request failed: '.$this->redact($e->getMessage()),
                    outcome: AiRequestOutcome::Unknown,
                    retryable: false,
                    provider: $this->provider->name(),
                    model: $model,
                    previous: $e,
                );
                break;
            }
        }

        $durationMs = $this->elapsedMs($startedAt);
        $exception = $lastException ?? new AiGatewayException(
            message: 'AI provider request failed with no exception detail.',
            outcome: AiRequestOutcome::Unknown,
            retryable: false,
            provider: $this->provider->name(),
            model: $model,
        );

        $this->telemetry->recordFailure(
            request: $request,
            outcome: $exception->outcome,
            provider: $exception->provider !== '' ? $exception->provider : $this->provider->name(),
            model: $exception->model ?? $model,
            requestId: $requestId,
            attemptCount: max(1, $attempt),
            durationMs: $durationMs,
            exception: $exception,
        );

        throw $exception;
    }

    private function maxAttempts(AiGatewayRequest $request): int
    {
        $configured = $request->options['max_retries'] ?? config('ai.gateway.max_retries', 1);
        $retries = max(0, min(5, (int) $configured));

        return $retries + 1;
    }

    private function totalBudgetMs(): int
    {
        // Floor of 1ms keeps tests able to force an exhausted budget; production
        // defaults are clamped in config/ai.php (typically ≥ 1000).
        return max(1, (int) config('ai.gateway.total_budget_ms', 25000));
    }

    private function hasBudgetForAnotherAttempt(int $startedAtHrtime): bool
    {
        $budgetMs = $this->totalBudgetMs();
        $elapsedMs = $this->elapsedMs($startedAtHrtime);

        // Tiny budgets (used in tests) expire as soon as any time has elapsed.
        if ($budgetMs <= 250) {
            return $elapsedMs < $budgetMs;
        }

        // Require a small remainder so a retry cannot start with a zero-budget clock.
        return $elapsedMs < ($budgetMs - 250);
    }

    private function sleepBeforeRetry(AiGatewayException $e, int $attempt, int $startedAtHrtime): void
    {
        $remainingMs = max(0, $this->totalBudgetMs() - $this->elapsedMs($startedAtHrtime));
        if ($remainingMs < 250) {
            return;
        }

        $retryAfter = $e->retryAfterSeconds;
        if ($retryAfter !== null && $retryAfter > 0) {
            $seconds = min($retryAfter, (int) config('ai.gateway.max_retry_after_seconds', 5));
            $delayMs = min($remainingMs, $seconds * 1000);
            $this->pause($delayMs * 1000);

            return;
        }

        $baseMs = max(0, (int) config('ai.gateway.retry_backoff_ms', 200));
        $delayMs = min(
            (int) config('ai.gateway.max_backoff_ms', 2000),
            $baseMs * (2 ** max(0, $attempt - 1)),
        );
        $delayMs = min($remainingMs, $delayMs);

        $this->pause($delayMs * 1000);
    }

    private function pause(int $microseconds): void
    {
        if ($microseconds <= 0) {
            return;
        }

        // Keep unit tests fast when backoff is configured to zero.
        if ((bool) config('ai.gateway.sleep_enabled', true) === false) {
            return;
        }

        usleep($microseconds);
    }

    private function elapsedMs(int $startedAtHrtime): int
    {
        return (int) max(0, (hrtime(true) - $startedAtHrtime) / 1_000_000);
    }

    private function redact(string $value): string
    {
        $value = preg_replace('/([?&]key=)[^&\s]+/i', '$1[REDACTED]', $value) ?? $value;
        $value = preg_replace('/\b(key=)[^\s,"\']+/i', '$1[REDACTED]', $value) ?? $value;
        $value = preg_replace('/(x-goog-api-key["\']?\s*[:=]\s*)[^\s,"\']+/i', '$1[REDACTED]', $value) ?? $value;
        $value = preg_replace('/(AIza[0-9A-Za-z_-]{10,})/', '[REDACTED]', $value) ?? $value;
        $value = preg_replace('/(AQ\.[0-9A-Za-z_-]{10,})/', '[REDACTED]', $value) ?? $value;

        return mb_substr($value, 0, 300);
    }
}

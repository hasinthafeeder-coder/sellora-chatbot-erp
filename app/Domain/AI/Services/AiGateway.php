<?php

namespace App\Domain\AI\Services;

use App\Domain\AI\Contracts\AiGatewayInterface;
use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiGatewayRequest;
use App\Domain\AI\Data\AiGatewayResult;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\Billing\Enums\AiUsageModality;
use App\Domain\Billing\Models\BillingCreditReservation;
use App\Domain\Billing\Services\AiCreditMeteringService;
use App\Domain\Businesses\Models\Business;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Shared AI gateway: centralizes provider calls, bounded retries, telemetry,
 * and optional V1.1 credit metering (reserve → call → settle/release).
 *
 * Does not persist conversation messages. Hybrid successful_ai_reply unit
 * billing remains on ConversationManager after assistant persistence.
 */
class AiGateway implements AiGatewayInterface
{
    public function __construct(
        private readonly AIProviderInterface $provider,
        private readonly AiRequestTelemetry $telemetry,
        private readonly AiCreditMeteringService $creditMetering,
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
        $providerName = $this->provider->name();
        $modality = $this->resolveModality($request);
        $reservation = null;
        $business = $this->resolveBusiness($request);

        // Before metering and the provider: a deactivated tenant must not cost anything,
        // even when it was deactivated between two AI calls of the same job.
        if ($this->tenantIsDeactivated($request)) {
            throw new AiGatewayException(
                message: 'AI request blocked: the business is deactivated.',
                outcome: AiRequestOutcome::Configuration,
                retryable: false,
                provider: $providerName,
                model: $model,
            );
        }

        if ($business !== null && $this->creditMetering->meteringEnabled()) {
            $begin = $this->creditMetering->beginAttempt(
                business: $business,
                idempotencyKey: $requestId,
                provider: $providerName,
                model: $model,
                modality: $modality,
                options: [
                    'image_units' => $this->countImageUnits($request),
                    'audio_units' => $this->countAudioUnits($request),
                ],
            );

            if (! $begin['allowed']) {
                throw new AiGatewayException(
                    message: $begin['reason'] ?? 'AI credit metering blocked this request.',
                    outcome: AiRequestOutcome::Configuration,
                    retryable: false,
                    provider: $providerName,
                    model: $model,
                    billingBlockCode: $begin['code'],
                );
            }

            $reservation = $begin['reservation'];
        }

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
                    provider: $response->provider !== '' ? $response->provider : $providerName,
                    model: $resolvedModel,
                    usage: $response->usage,
                    outcome: AiRequestOutcome::Success,
                    requestId: $requestId,
                    attemptCount: $attempt,
                    durationMs: $durationMs,
                    providerRequestId: $response->providerRequestId,
                );

                $this->telemetry->recordSuccess($request, $result);
                $this->recordMeteringSuccess($business, $requestId, $result, $reservation, $modality, $request);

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

                // Report the original failure, but never pay for another attempt.
                if ($this->tenantIsDeactivated($request)) {
                    break;
                }
            } catch (Throwable $e) {
                $lastException = new AiGatewayException(
                    message: 'AI provider request failed: '.$this->redact($e->getMessage()),
                    outcome: AiRequestOutcome::Unknown,
                    retryable: false,
                    provider: $providerName,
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
            provider: $providerName,
            model: $model,
        );

        $this->telemetry->recordFailure(
            request: $request,
            outcome: $exception->outcome,
            provider: $exception->provider !== '' ? $exception->provider : $providerName,
            model: $exception->model ?? $model,
            requestId: $requestId,
            attemptCount: max(1, $attempt),
            durationMs: $durationMs,
            exception: $exception,
        );

        $this->recordMeteringFailure(
            $business,
            $requestId,
            $exception,
            $reservation,
            $modality,
            $request,
            max(1, $attempt),
        );

        throw $exception;
    }

    private function resolveBusiness(AiGatewayRequest $request): ?Business
    {
        if ($request->businessId === null) {
            return null;
        }

        return Business::query()->find($request->businessId);
    }

    /**
     * Always reads the current value. Chatbot pause is not checked here because staff
     * may use the internal test chat before activation.
     */
    private function tenantIsDeactivated(AiGatewayRequest $request): bool
    {
        return $request->businessId !== null
            && Business::query()->whereKey($request->businessId)->where('is_active', false)->exists();
    }

    private function resolveModality(AiGatewayRequest $request): AiUsageModality
    {
        $images = $this->countImageUnits($request);
        $audio = $this->countAudioUnits($request);

        if ($images > 0 && $audio > 0) {
            return AiUsageModality::Multimodal;
        }
        if ($images > 0) {
            return AiUsageModality::Image;
        }
        if ($audio > 0) {
            return AiUsageModality::Audio;
        }

        return AiUsageModality::Text;
    }

    private function countImageUnits(AiGatewayRequest $request): int
    {
        $attachments = $request->options['attachments'] ?? [];
        if (! is_array($attachments)) {
            return 0;
        }

        $count = 0;
        foreach ($attachments as $attachment) {
            if (is_array($attachment) && ($attachment['type'] ?? null) === 'image') {
                $count++;
            }
        }

        return $count;
    }

    private function countAudioUnits(AiGatewayRequest $request): int
    {
        $attachments = $request->options['attachments'] ?? [];
        if (! is_array($attachments)) {
            return 0;
        }

        $count = 0;
        foreach ($attachments as $attachment) {
            if (is_array($attachment) && ($attachment['type'] ?? null) === 'audio') {
                $count++;
            }
        }

        return $count;
    }

    private function recordMeteringSuccess(
        ?Business $business,
        string $requestId,
        AiGatewayResult $result,
        ?BillingCreditReservation $reservation,
        AiUsageModality $modality,
        AiGatewayRequest $request,
    ): void {
        if ($business === null || ! $this->creditMetering->meteringEnabled()) {
            return;
        }

        try {
            $this->creditMetering->completeSuccessfulAttempt(
                business: $business,
                idempotencyKey: 'attempt:'.$requestId,
                result: $result,
                reservation: $reservation,
                modality: $modality,
                context: [
                    'conversation_id' => $request->conversationId,
                    'gateway_request_id' => $requestId,
                    'image_units' => $this->countImageUnits($request) ?: null,
                    'audio_units' => $this->countAudioUnits($request) ?: null,
                ],
            );
        } catch (Throwable $e) {
            Log::warning('billing.credit_metering.success_record_failed', [
                'business_id' => $business->id,
                'request_id' => $requestId,
                'error_class' => class_basename($e),
            ]);
        }
    }

    private function recordMeteringFailure(
        ?Business $business,
        string $requestId,
        AiGatewayException $exception,
        ?BillingCreditReservation $reservation,
        AiUsageModality $modality,
        AiGatewayRequest $request,
        int $attemptCount,
    ): void {
        if ($business === null || ! $this->creditMetering->meteringEnabled()) {
            return;
        }

        try {
            $this->creditMetering->completeFailedAttempt(
                business: $business,
                idempotencyKey: 'attempt:'.$requestId,
                provider: $exception->provider !== '' ? $exception->provider : $this->provider->name(),
                model: $exception->model,
                outcome: $exception->outcome->value,
                usage: null,
                reservation: $reservation,
                modality: $modality,
                attemptCount: $attemptCount,
                context: [
                    'conversation_id' => $request->conversationId,
                    'gateway_request_id' => $requestId,
                    'image_units' => $this->countImageUnits($request) ?: null,
                    'audio_units' => $this->countAudioUnits($request) ?: null,
                ],
            );
        } catch (Throwable $e) {
            Log::warning('billing.credit_metering.failure_record_failed', [
                'business_id' => $business->id,
                'request_id' => $requestId,
                'error_class' => class_basename($e),
            ]);
        }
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

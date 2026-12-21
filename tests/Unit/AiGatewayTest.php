<?php

namespace Tests\Unit;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiGatewayRequest;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Enums\AiTokenUsageSource;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Models\AiRequestEvent;
use App\Domain\AI\Services\AiGateway;
use App\Domain\AI\Services\AiRequestTelemetry;
use App\Domain\Billing\Services\AiCreditMeteringService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

class AiGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'ai.gateway.max_retries' => 2,
            'ai.gateway.sleep_enabled' => false,
            'ai.gateway.retry_backoff_ms' => 0,
            'ai.gateway.max_backoff_ms' => 0,
            'sellora.billing.credit_metering_enabled' => false,
        ]);
    }

    private function gateway(AIProviderInterface $provider): AiGateway
    {
        $metering = Mockery::mock(AiCreditMeteringService::class);
        $metering->shouldReceive('meteringEnabled')->andReturn(false);

        return new AiGateway($provider, new AiRequestTelemetry, $metering);
    }

    public function test_successful_response_through_gateway(): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andReturn(new AiProviderResponse(
                text: 'Hello from gateway',
                provider: 'gemini',
                model: 'gemini-3.6-flash',
                usage: AiTokenUsage::providerReported([
                    'input' => 12,
                    'output' => 8,
                    'total' => 20,
                ]),
                providerRequestId: 'int_abc',
            ));

        $gateway = $this->gateway($provider);

        $result = $gateway->generate(new AiGatewayRequest(
            systemPrompt: 'system',
            userMessage: 'hi',
            correlationId: 'corr-1',
            businessId: 7,
            conversationId: 9,
        ));

        $this->assertSame('Hello from gateway', $result->text);
        $this->assertSame(AiRequestOutcome::Success, $result->outcome);
        $this->assertSame('gemini', $result->provider);
        $this->assertSame('gemini-3.6-flash', $result->model);
        $this->assertSame(1, $result->attemptCount);
        $this->assertSame('corr-1', $result->requestId);
        $this->assertSame('int_abc', $result->providerRequestId);
        $this->assertTrue($result->usage->isProviderReported());
        $this->assertSame(12, $result->usage->inputTokens);
        $this->assertSame(8, $result->usage->outputTokens);
        $this->assertSame(20, $result->usage->totalTokens);

        $event = AiRequestEvent::query()->where('request_id', 'corr-1')->first();
        $this->assertNotNull($event);
        $this->assertSame(AiRequestOutcome::Success->value, $event->outcome);
        $this->assertSame(7, $event->business_id);
        $this->assertSame(9, $event->conversation_id);
        $this->assertSame(20, $event->total_tokens);
        $this->assertSame(AiTokenUsageSource::ProviderReported->value, $event->token_usage_source);
    }

    public function test_token_usage_marked_unavailable_when_provider_omits_it(): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andReturn(new AiProviderResponse(
                text: 'No usage fields',
                provider: 'gemini',
                usage: AiTokenUsage::unavailable(),
            ));

        $gateway = $this->gateway($provider);
        $result = $gateway->generate(new AiGatewayRequest('sys', 'user'));

        $this->assertSame(AiTokenUsageSource::Unavailable, $result->usage->source);
        $this->assertNull($result->usage->inputTokens);
        $this->assertNull($result->usage->outputTokens);
        $this->assertNull($result->usage->totalTokens);
        $this->assertSame('unavailable', $result->attribution()['provider_usage']['source']);
    }

    public function test_timeout_is_retryable_within_bounds(): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->times(3)
            ->andThrow(new AiGatewayException(
                message: 'Gemini API network/timeout error: timed out',
                outcome: AiRequestOutcome::Timeout,
                retryable: true,
                provider: 'gemini',
            ));

        $gateway = $this->gateway($provider);

        try {
            $gateway->generate(new AiGatewayRequest('sys', 'user'));
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::Timeout, $e->outcome);
            $this->assertTrue($e->isRetryable());
        }
    }

    public function test_total_budget_prevents_duplicate_retry_attempts(): void
    {
        config([
            'ai.gateway.max_retries' => 5,
            // 1ms budget with a generous sleep — Windows usleep can return early
            // under load, which previously let a second attempt slip through.
            'ai.gateway.total_budget_ms' => 1,
            'ai.gateway.sleep_enabled' => false,
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andReturnUsing(function () {
                // Exceed the tiny gateway budget so retries are skipped.
                usleep(50_000);

                throw new AiGatewayException(
                    message: 'Gemini API network/timeout error: timed out',
                    outcome: AiRequestOutcome::Timeout,
                    retryable: true,
                    provider: 'gemini',
                );
            });

        $gateway = $this->gateway($provider);

        try {
            $gateway->generate(new AiGatewayRequest('sys', 'user'));
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::Timeout, $e->outcome);
        }
    }

    public function test_request_option_max_retries_overrides_config(): void
    {
        config([
            'ai.gateway.max_retries' => 5,
            'ai.gateway.sleep_enabled' => false,
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini API network/timeout error: timed out',
                outcome: AiRequestOutcome::Timeout,
                retryable: true,
                provider: 'gemini',
            ));

        $gateway = $this->gateway($provider);

        try {
            $gateway->generate(new AiGatewayRequest(
                systemPrompt: 'sys',
                userMessage: 'user',
                options: ['max_retries' => 0],
            ));
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::Timeout, $e->outcome);
        }
    }

    public function test_rate_limit_retries_then_succeeds(): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini API rate limit exceeded (HTTP 429).',
                outcome: AiRequestOutcome::RateLimited,
                retryable: true,
                httpStatus: 429,
                retryAfterSeconds: 1,
                provider: 'gemini',
            ));
        $provider->shouldReceive('complete')
            ->once()
            ->andReturn(new AiProviderResponse(
                text: 'Recovered',
                provider: 'gemini',
            ));

        $gateway = $this->gateway($provider);
        $result = $gateway->generate(new AiGatewayRequest('sys', 'user'));

        $this->assertSame('Recovered', $result->text);
        $this->assertSame(2, $result->attemptCount);
        $this->assertSame(AiRequestOutcome::Success, $result->outcome);
    }

    public function test_non_retryable_auth_errors_are_not_retried(): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini API authentication/authorization failed (HTTP 401).',
                outcome: AiRequestOutcome::Authentication,
                retryable: false,
                httpStatus: 401,
                provider: 'gemini',
            ));

        $gateway = $this->gateway($provider);

        $this->expectException(AiGatewayException::class);
        $this->expectExceptionMessage('HTTP 401');

        $gateway->generate(new AiGatewayRequest('sys', 'user'));
    }

    public function test_malformed_response_is_not_retried(): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Gemini Interactions API returned a malformed response (missing steps array).',
                outcome: AiRequestOutcome::InvalidResponse,
                retryable: false,
                provider: 'gemini',
            ));

        $gateway = $this->gateway($provider);

        try {
            $gateway->generate(new AiGatewayRequest('sys', 'user'));
            $this->fail('Expected AiGatewayException');
        } catch (AiGatewayException $e) {
            $this->assertSame(AiRequestOutcome::InvalidResponse, $e->outcome);
            $this->assertFalse($e->isRetryable());
        }
    }

    public function test_gateway_failure_does_not_look_like_success(): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'empty',
                outcome: AiRequestOutcome::InvalidResponse,
                retryable: false,
                provider: 'gemini',
            ));

        $gateway = $this->gateway($provider);

        try {
            $gateway->generate(new AiGatewayRequest('sys', 'user'));
            $this->fail('Expected failure');
        } catch (AiGatewayException $e) {
            $this->assertNotSame(AiRequestOutcome::Success, $e->outcome);
        }
    }

    public function test_telemetry_omits_secrets_and_prompts(): void
    {
        Log::spy();

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')
            ->once()
            ->andThrow(new AiGatewayException(
                message: 'Denied AIzaSySecretValue1234567890 key=super-secret',
                outcome: AiRequestOutcome::Authentication,
                retryable: false,
                provider: 'gemini',
            ));

        $gateway = $this->gateway($provider);

        try {
            $gateway->generate(new AiGatewayRequest(
                systemPrompt: 'SECRET PROMPT BODY',
                userMessage: 'customer private message',
                businessId: 1,
            ));
        } catch (AiGatewayException) {
            // expected
        }

        Log::shouldHaveReceived('log')->withArgs(function (string $level, string $message, array $context): bool {
            $encoded = json_encode($context);

            return $level === 'warning'
                && $message === 'ai.gateway.request'
                && ! str_contains($encoded, 'AIzaSySecretValue1234567890')
                && ! str_contains($encoded, 'super-secret')
                && ! str_contains($encoded, 'SECRET PROMPT BODY')
                && ! str_contains($encoded, 'customer private message')
                && ($context['outcome'] ?? null) === 'authentication'
                && ($context['business_id'] ?? null) === 1;
        });
    }
}

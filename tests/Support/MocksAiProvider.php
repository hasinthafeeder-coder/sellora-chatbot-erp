<?php

namespace Tests\Support;

use App\Domain\AI\Contracts\AiGatewayInterface;
use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\AI\Exceptions\AiGatewayException;
use Mockery;
use Mockery\MockInterface;

/**
 * Helpers for mocking AIProviderInterface under the shared gateway.
 */
trait MocksAiProvider
{
    /**
     * @param  int|null  $times  null = any number (sales + Task 36 extraction may both call)
     */
    protected function mockAiProvider(callable|string|AiProviderResponse|AiGatewayException $result, ?int $times = null): MockInterface
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn((bool) config('ai.vision_enabled', false));

        $expectation = $provider->shouldReceive('complete');
        if ($times !== null) {
            $expectation->times($times);
        }

        if ($result instanceof AiGatewayException) {
            $expectation->andThrow($result);
        } elseif (is_callable($result)) {
            $expectation->andReturnUsing(function (...$args) use ($result) {
                $systemPrompt = (string) ($args[0] ?? '');
                if ($this->isOrderExtractionPrompt($systemPrompt)) {
                    return $this->notReadyExtractionResponse();
                }

                return $result(...$args);
            });
        } elseif ($result instanceof AiProviderResponse) {
            $expectation->andReturnUsing(function (...$args) use ($result) {
                $systemPrompt = (string) ($args[0] ?? '');
                if ($this->isOrderExtractionPrompt($systemPrompt)) {
                    return $this->notReadyExtractionResponse($result->model);
                }

                return $result;
            });
        } else {
            $salesText = $result;
            $expectation->andReturnUsing(function (...$args) use ($salesText) {
                $systemPrompt = (string) ($args[0] ?? '');
                if ($this->isOrderExtractionPrompt($systemPrompt)) {
                    return $this->notReadyExtractionResponse();
                }

                return new AiProviderResponse(
                    text: $salesText,
                    provider: 'gemini',
                    model: (string) config('ai.gemini.model', 'gemini-3.6-flash'),
                    usage: AiTokenUsage::unavailable(),
                );
            });
        }

        // Legacy generate() stubs for any direct callers.
        $provider->shouldReceive('generate')->andReturnUsing(function (...$args) use ($provider) {
            return $provider->complete(...$args)->text;
        });

        $this->bindMockedAiProvider($provider);

        return $provider;
    }

    protected function isOrderExtractionPrompt(string $systemPrompt): bool
    {
        return str_contains($systemPrompt, 'Order extraction prompt')
            || str_contains($systemPrompt, 'structured order **proposal**')
            || str_contains($systemPrompt, 'Authoritative extraction catalog');
    }

    protected function notReadyExtractionResponse(?string $model = null): AiProviderResponse
    {
        return new AiProviderResponse(
            text: '{"ready":false,"items":[]}',
            provider: 'gemini',
            model: $model ?? (string) config('ai.gemini.model', 'gemini-3.6-flash'),
            usage: AiTokenUsage::unavailable(),
        );
    }

    /**
     * Bind a provider that answers sales replies and optional extraction JSON.
     */
    protected function mockAiProviderWithExtraction(
        string|AiProviderResponse $salesReply,
        string|AiProviderResponse $extractionReply = '{"ready":false,"items":[]}',
    ): MockInterface {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);

        $sales = $salesReply instanceof AiProviderResponse
            ? $salesReply
            : new AiProviderResponse(
                text: $salesReply,
                provider: 'gemini',
                model: (string) config('ai.gemini.model', 'gemini-3.6-flash'),
                usage: AiTokenUsage::unavailable(),
            );

        $extraction = $extractionReply instanceof AiProviderResponse
            ? $extractionReply
            : new AiProviderResponse(
                text: $extractionReply,
                provider: 'gemini',
                model: (string) config('ai.gemini.model', 'gemini-3.6-flash'),
                usage: AiTokenUsage::unavailable(),
            );

        $provider->shouldReceive('complete')->andReturnUsing(function (...$args) use ($sales, $extraction) {
            $systemPrompt = (string) ($args[0] ?? '');

            return $this->isOrderExtractionPrompt($systemPrompt) ? $extraction : $sales;
        });

        $provider->shouldReceive('generate')->andReturnUsing(function (...$args) use ($provider) {
            return $provider->complete(...$args)->text;
        });

        $this->bindMockedAiProvider($provider);

        return $provider;
    }

    /**
     * AiGateway is a singleton that captures the provider at first resolve.
     * Forget it whenever tests rebind the provider so remocks take effect.
     */
    private function bindMockedAiProvider(MockInterface $provider): void
    {
        $this->app->instance(AIProviderInterface::class, $provider);
        $this->app->forgetInstance(AiGatewayInterface::class);
    }
}

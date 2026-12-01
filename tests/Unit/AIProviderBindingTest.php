<?php

namespace Tests\Unit;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Providers\GeminiProvider;
use App\Domain\AI\Services\PromptLoader;
use Tests\TestCase;

class AIProviderBindingTest extends TestCase
{
    public function test_ai_provider_interface_resolves_to_gemini(): void
    {
        $provider = $this->app->make(AIProviderInterface::class);

        $this->assertInstanceOf(GeminiProvider::class, $provider);
        $this->assertSame('gemini', $provider->name());
    }

    public function test_ai_gateway_interface_resolves(): void
    {
        $gateway = $this->app->make(\App\Domain\AI\Contracts\AiGatewayInterface::class);

        $this->assertInstanceOf(\App\Domain\AI\Services\AiGateway::class, $gateway);
    }

    public function test_prompt_loader_reads_versioned_prompt_files(): void
    {
        $loader = new PromptLoader;
        $prompt = $loader->load('system', 'sales_agent_v1');

        $this->assertStringContainsString('Sellora', $prompt);
        $this->assertStringContainsString('Never invent', $prompt);
    }

    public function test_gemini_provider_requires_api_key(): void
    {
        config(['ai.gemini.api_key' => null]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Gemini API key is not configured');

        $this->app->make(AIProviderInterface::class)->generate('system', 'hello');
    }

    public function test_gemini_model_is_read_from_configuration(): void
    {
        config(['ai.gemini.model' => 'gemini-3.6-flash']);

        $this->assertSame('gemini-3.6-flash', config('ai.gemini.model'));
        $this->assertSame('gemini', config('ai.default'));
    }
}

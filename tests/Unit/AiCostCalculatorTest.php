<?php

namespace Tests\Unit;

use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\AI\Services\AiCostCalculator;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class AiCostCalculatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config(['ai_pricing' => [
            'version' => 'test-1',
            'models' => [
                'gemini-9.9-test' => [
                    'input' => '0.10',
                    'audio_input' => '0.30',
                    'cached_input' => '0.01',
                    'cached_audio_input' => '0.03',
                    'output' => '0.40',
                    'changes' => ['2027-01-01' => ['input' => '0.20']],
                ],
                'flat-audio' => ['input' => '0.30', 'output' => '2.50'],
            ],
        ]]);
    }

    public function test_cached_tokens_are_discounted_and_thinking_is_charged_as_output(): void
    {
        $usage = AiTokenUsage::providerReported([
            'input' => 1000, 'cached' => 400, 'output' => 100, 'thinking' => 50, 'total' => 1150,
        ]);

        // (600 x 0.10 + 400 x 0.01 + 150 x 0.40) / 1,000,000
        $this->assertSame('0.0001240000', $this->cost('gemini-9.9-test', $usage));
    }

    public function test_audio_tokens_use_the_audio_price(): void
    {
        $usage = AiTokenUsage::providerReported([
            'input' => 1000, 'audio' => 300, 'cached' => 200, 'cached_audio' => 100, 'output' => 0,
        ]);

        // (600 x 0.10 + 200 x 0.30 + 100 x 0.01 + 100 x 0.03) / 1,000,000
        $this->assertSame('0.0001240000', $this->cost('gemini-9.9-test', $usage, sentAudio: true));
    }

    public function test_cost_is_unknown_instead_of_zero_when_it_cannot_be_worked_out(): void
    {
        $usage = AiTokenUsage::providerReported(['input' => 10, 'output' => 5]);

        $this->assertNull($this->cost('model-without-price', $usage));
        $this->assertNull($this->cost(null, $usage));
        $this->assertNull($this->cost('gemini-9.9-test', AiTokenUsage::unavailable()));
        $this->assertNull($this->cost('gemini-9.9-test', $usage, sentAudio: true), 'Audio share not reported');
        $this->assertNotNull($this->cost('flat-audio', $usage, sentAudio: true), 'Audio costs the same as text');
    }

    public function test_dated_price_change_applies_from_its_date(): void
    {
        $usage = AiTokenUsage::providerReported(['input' => 1_000_000, 'output' => 0]);
        $costs = new AiCostCalculator;

        $this->assertSame('0.1000000000', $costs->costUsd('gemini-9.9-test', $usage, at: CarbonImmutable::parse('2026-12-31 23:59:59', 'UTC')));
        $this->assertSame('0.2000000000', $costs->costUsd('gemini-9.9-test', $usage, at: CarbonImmutable::parse('2027-01-01 00:00:00', 'UTC')));
    }

    private function cost(?string $model, AiTokenUsage $usage, bool $sentAudio = false): ?string
    {
        return (new AiCostCalculator)->costUsd($model, $usage, $sentAudio, CarbonImmutable::parse('2026-12-30', 'UTC'));
    }
}

<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Models\AiModelRateCard;
use App\Domain\Billing\Models\BillingFxRateRule;
use App\Domain\Billing\Services\ModelRateCardService;
use App\Domain\Billing\Services\ProviderCostCalculator;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * T4: sellora:sync-ai-prices loads the prices that credit limits depend on.
 */
class AiPriceSyncTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sellora.billing.credit_metering_enabled' => true,
            'sellora.billing.credit_metering_enforcement' => true,
            'sellora.billing.credit_conversion_multiplier' => '2.2',
            'ai.default' => 'gemini',
            'ai.gemini.model' => 'model-a',
            'ai_pricing' => [
                'version' => 'v1',
                'reservation' => ['input_tokens' => 10000, 'output_tokens' => 1000],
                'models' => [
                    'model-a' => [
                        'input' => '1.00',
                        'audio_input' => '3.00',
                        'output' => '4.00',
                        'changes' => ['2027-03-01' => ['input' => '2.00', 'audio_input' => '6.00', 'output' => '8.00']],
                    ],
                ],
            ],
        ]);
        $this->travelTo(CarbonImmutable::parse('2027-02-01 00:00:00', 'UTC'));
    }

    public function test_first_run_needs_an_exchange_rate_and_saves_nothing_without_it(): void
    {
        $this->artisan('sellora:sync-ai-prices')->assertFailed();

        $this->assertSame(0, AiModelRateCard::query()->count());
        $this->assertSame(0, BillingFxRateRule::query()->count());
    }

    public function test_prices_are_loaded_once_and_the_dated_change_applies_on_its_day(): void
    {
        $this->artisan('sellora:sync-ai-prices', ['--usd-lkr' => '300'])->assertSuccessful();
        $this->artisan('sellora:sync-ai-prices', ['--usd-lkr' => '300.00'])->assertSuccessful();
        $this->artisan('sellora:sync-ai-prices')->assertSuccessful();

        $this->assertSame(['v1', 'v1@2027-03-01'], AiModelRateCard::query()->orderBy('id')->pluck('version')->all());
        $this->assertSame(1, BillingFxRateRule::query()->count());

        // (10000 × 1 + 1000 × 4) / 1M × 300 × 2.2
        $this->assertSame('9.24', app(ProviderCostCalculator::class)->estimateDefaultCall()['amount_lkr']);

        $this->travelTo(CarbonImmutable::parse('2027-03-01 00:00:00', 'UTC'));
        $this->assertSame('18.48', app(ProviderCostCalculator::class)->estimateDefaultCall()['amount_lkr']);
        $this->artisan('sellora:sync-ai-prices')->assertSuccessful();
        $this->assertSame(2, AiModelRateCard::query()->count());
    }

    public function test_first_run_after_a_dated_change_uses_the_new_price(): void
    {
        $this->travelTo(CarbonImmutable::parse('2027-04-01 00:00:00', 'UTC'));
        $this->artisan('sellora:sync-ai-prices', ['--usd-lkr' => '300'])->assertSuccessful();

        $this->assertSame(['v1@2027-03-01'], AiModelRateCard::query()->pluck('version')->all());
        $this->assertSame('18.48', app(ProviderCostCalculator::class)->estimateDefaultCall()['amount_lkr']);
    }

    public function test_changed_price_needs_a_new_version_and_old_future_prices_are_switched_off(): void
    {
        $this->artisan('sellora:sync-ai-prices', ['--usd-lkr' => '300'])->assertSuccessful();

        config(['ai_pricing.models.model-a.output' => '5.00', 'ai_pricing.models.model-a.changes' => []]);
        $this->artisan('sellora:sync-ai-prices')->assertFailed();
        $this->assertSame(2, AiModelRateCard::query()->count());

        $this->travel(1)->minutes();
        config(['ai_pricing.version' => 'v2']);
        $this->artisan('sellora:sync-ai-prices')->assertSuccessful();

        $this->assertFalse(AiModelRateCard::query()->where('version', 'v1@2027-03-01')->sole()->is_active);
        $this->travelTo(CarbonImmutable::parse('2027-03-02 00:00:00', 'UTC'));
        $this->assertSame('v2', app(ModelRateCardService::class)->resolveActive('gemini', 'model-a')?->version);
    }

    public function test_new_exchange_rate_applies_and_bad_rates_are_refused(): void
    {
        $this->artisan('sellora:sync-ai-prices', ['--usd-lkr' => '300'])->assertSuccessful();
        $this->travel(1)->minutes();
        $this->artisan('sellora:sync-ai-prices', ['--usd-lkr' => '310.50'])->assertSuccessful();

        $this->assertSame(2, BillingFxRateRule::query()->count());
        $this->assertSame('9.56', app(ProviderCostCalculator::class)->estimateDefaultCall()['amount_lkr']);

        foreach (['0', '-5', 'abc', '1e3'] as $bad) {
            $this->artisan('sellora:sync-ai-prices', ['--usd-lkr' => $bad])->assertFailed();
        }
        $this->assertSame(2, BillingFxRateRule::query()->count());
    }

    public function test_check_reports_missing_prices_and_changes_nothing(): void
    {
        $this->artisan('sellora:sync-ai-prices', ['--check' => true])->assertFailed();
        $this->assertSame(0, AiModelRateCard::query()->count());

        config(['sellora.billing.credit_metering_enforcement' => false]);
        $this->artisan('sellora:sync-ai-prices', ['--check' => true])->assertSuccessful();

        config(['sellora.billing.credit_metering_enforcement' => true]);
        $this->artisan('sellora:sync-ai-prices', ['--usd-lkr' => '300'])->assertSuccessful();
        $this->artisan('sellora:sync-ai-prices', ['--check' => true])->assertSuccessful();
    }

    public function test_thinking_images_and_audio_are_all_priced(): void
    {
        $this->artisan('sellora:sync-ai-prices', ['--usd-lkr' => '300'])->assertSuccessful();
        $costs = app(ProviderCostCalculator::class);

        // Thinking tokens cost the same as output tokens.
        $this->assertSame('5.28', $costs->calculate('gemini', 'model-a', ['output_tokens' => 1000, 'thinking_tokens' => 1000])['customer_credit_debit_lkr']);
        // Image tokens are already part of the input tokens.
        $this->assertSame('6.60', $costs->calculate('gemini', 'model-a', ['input_tokens' => 10000, 'image_units' => 1])['customer_credit_debit_lkr']);
        // 4000 of the 10000 input tokens are audio at 3x the price.
        $this->assertSame('11.88', $costs->calculate('gemini', 'model-a', ['input_tokens' => 10000, 'audio_input_tokens' => 4000, 'audio_units' => 1])['customer_credit_debit_lkr']);
    }

    public function test_the_shipped_price_file_can_be_loaded(): void
    {
        $shipped = require config_path('ai_pricing.php');
        config(['ai_pricing' => $shipped]);

        foreach (array_keys($shipped['models']) as $model) {
            config(['ai.gemini.model' => $model]);
            $this->artisan('sellora:sync-ai-prices', ['--usd-lkr' => '300'])->assertSuccessful();
        }
    }
}

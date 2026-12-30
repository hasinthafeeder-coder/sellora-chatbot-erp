<?php

namespace Tests\Feature\AI;

use App\Domain\AI\Models\AiRequestEvent;
use App\Domain\AI\Services\AiReplyCostReport;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AiReplyCostReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_calls_and_job_retries_are_summed_per_reply(): void
    {
        $business = $this->business('shop-a');
        $this->event($business, 'pm:one', '0.0001000000');
        $this->event($business, 'pm:one', '0.0002000000');
        $this->event($business, 'pm:one', null);
        $this->event($business, 'pm:two', '0.0003000000');
        $this->event($business, null, '0.0009000000');

        $report = app(AiReplyCostReport::class);
        $one = $report->replies($business, 7, 10)->firstWhere('reply_key', 'pm:one');

        $this->assertSame(3, (int) $one->calls);
        $this->assertSame(1, (int) $one->unpriced_calls);
        $this->assertSame(300, (int) $one->input_tokens);
        $this->assertEqualsWithDelta(0.0003, (float) $one->cost_usd, 1e-10);

        $totals = $report->totals($business, 7);
        $this->assertSame([2, 5, 1, 1], [
            $totals['replies'], $totals['calls'], $totals['unpriced_calls'], $totals['ungrouped_calls'],
        ]);
        $this->assertEqualsWithDelta(0.0006, (float) $totals['cost_usd'], 1e-10);
    }

    public function test_a_tenant_never_sees_another_tenants_costs_even_with_the_same_reply_key(): void
    {
        $businessA = $this->business('shop-a');
        $businessB = $this->business('shop-b');
        $this->event($businessA, 'pm:shared', '0.0001000000');
        $this->event($businessB, 'pm:shared', '0.7000000000');
        $this->event($businessB, 'pm:only-b', '0.8000000000');

        $report = app(AiReplyCostReport::class);
        $replies = $report->replies($businessA, 7, 10);

        $this->assertSame(['pm:shared'], $replies->pluck('reply_key')->all());
        $this->assertSame(1, (int) $replies[0]->calls);
        $this->assertEqualsWithDelta(0.0001, (float) $report->totals($businessA, 7)['cost_usd'], 1e-10);

        $this->assertSame(0, Artisan::call('sellora:ai-reply-costs', ['--business' => 'shop-a']));
        $output = Artisan::output();
        $this->assertStringContainsString('0.000100', $output);
        $this->assertStringNotContainsString('pm:only-b', $output);
    }

    public function test_command_needs_an_existing_business(): void
    {
        $this->artisan('sellora:ai-reply-costs')->assertFailed();
        $this->artisan('sellora:ai-reply-costs', ['--business' => 'nope'])->assertFailed();
    }

    private function business(string $slug): Business
    {
        return app(BusinessService::class)->create(['name' => $slug, 'slug' => $slug]);
    }

    private function event(Business $business, ?string $replyKey, ?string $cost): void
    {
        AiRequestEvent::query()->create([
            'business_id' => $business->id,
            'request_id' => uniqid('', true),
            'outcome' => 'success',
            'provider' => 'gemini',
            'model' => 'gemini-3.5-flash-lite',
            'attempt_count' => 1,
            'duration_ms' => 10,
            'token_usage_source' => 'provider_reported',
            'input_tokens' => 100,
            'output_tokens' => 10,
            'reply_key' => $replyKey,
            'cost_usd' => $cost,
            'created_at' => now(),
        ]);
    }
}

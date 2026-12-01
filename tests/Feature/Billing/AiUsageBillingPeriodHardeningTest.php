<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Models\AiUsageLedgerEntry;
use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Billing\Services\BillingPeriodResolver;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AiUsageBillingPeriodHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_timezone_differences_and_month_boundary_instants(): void
    {
        $colombo = $this->makeBusiness('Colombo Shop', 'colombo-shop');
        $colombo->update(['timezone' => 'Asia/Colombo']);
        $utc = $this->makeBusiness('Utc Shop', 'utc-shop');
        $utc->update(['timezone' => 'UTC']);

        $resolver = app(BillingPeriodResolver::class);

        // 2026-11-30 23:30 Colombo is still November locally; UTC instant is earlier.
        $nearMidnightColombo = CarbonImmutable::parse('2026-11-30 23:30:00', 'Asia/Colombo');
        $this->assertSame('2026-11', $resolver->resolve($colombo, $nearMidnightColombo)['period_key']);

        // Same absolute UTC moment for a UTC business may still be November.
        $this->assertSame('2026-11', $resolver->resolve($utc, $nearMidnightColombo->utc())['period_key']);

        $first = CarbonImmutable::parse('2027-01-01 00:00:00', 'Asia/Colombo');
        $lastDec = CarbonImmutable::parse('2026-12-31 23:59:59.999999', 'Asia/Colombo');
        $this->assertSame('2027-01', $resolver->resolve($colombo, $first)['period_key']);
        $this->assertSame('2026-12', $resolver->resolve($colombo, $lastDec)['period_key']);

        $novStart = $resolver->resolve($colombo, CarbonImmutable::parse('2026-11-01 00:00:00', 'Asia/Colombo'));
        $novEnd = $resolver->resolve($colombo, CarbonImmutable::parse('2026-11-30 23:59:59', 'Asia/Colombo'));
        $this->assertTrue($novStart['period_starts_at']->equalTo($novEnd['period_starts_at']));
        $this->assertTrue($novStart['period_ends_at']->equalTo($novEnd['period_ends_at']));
    }

    public function test_late_queue_processing_uses_event_timestamp_not_job_time(): void
    {
        $business = $this->makeBusiness('Late Job Shop', 'late-job-shop');
        $business->update(['timezone' => 'Asia/Colombo']);
        $this->createAssignedPlan($business, 10, '1.00');

        // Event occurred in October; job runs in November.
        $eventAt = CarbonImmutable::parse('2026-10-31 23:45:00', 'Asia/Colombo');
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-11-01 02:00:00', 'Asia/Colombo'));

        $entry = app(AiUsageBillingService::class)->recordUsageEvent(
            business: $business,
            idempotencyKey: 'late-1',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: $eventAt,
        );

        $this->assertSame('2026-10', $entry->period_key);
        $this->assertNotSame('2026-11', $entry->period_key);

        CarbonImmutable::setTestNow();
    }

    public function test_duplicate_events_at_period_boundary_remain_idempotent_and_period_correct(): void
    {
        $business = $this->makeBusiness('Boundary Shop', 'boundary-shop');
        $business->update(['timezone' => 'Asia/Colombo']);
        $this->createAssignedPlan($business, 5, '1.00');

        $boundary = CarbonImmutable::parse('2026-12-31 23:59:59', 'Asia/Colombo');
        $billing = app(AiUsageBillingService::class);

        $first = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'boundary-dup',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: $boundary,
        );
        $second = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'boundary-dup',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: $boundary->addSecond(),
        );

        $this->assertSame($first->id, $second->id);
        $this->assertSame('2026-12', $first->period_key);
        $this->assertSame(1, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());
    }

    public function test_ai_reply_idempotency_does_not_require_resending_assistant_message(): void
    {
        $business = $this->makeBusiness('Idem Msg Shop', 'idem-msg-shop');
        $this->createAssignedPlan($business, 5, '1.00');

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $assistant = Message::query()->create([
            'conversation_id' => $conversation->id,
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => 'Hello',
            'metadata' => [
                'outcome' => 'success',
                'provider' => 'gemini',
                'request_id' => 'req-1',
            ],
        ]);

        $billing = app(AiUsageBillingService::class);
        $a = $billing->recordSuccessfulAiReply($business, $assistant);
        $b = $billing->recordSuccessfulAiReply($business, $assistant);

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, Message::query()->where('conversation_id', $conversation->id)->where('role', 'assistant')->count());
        $this->assertSame(
            'ai_reply:'.$assistant->id,
            $a->idempotency_key,
        );
    }

    private function createAssignedPlan(Business $business, int $included, string $rate): void
    {
        $plans = app(BillingPlanService::class);
        $plan = $plans->createPlan([
            'code' => 'plan_'.$business->slug.'_'.uniqid(),
            'name' => 'Plan '.$business->name,
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'billing_period_kind' => BillingPeriodKind::CalendarMonth->value,
            'included_units' => $included,
            'extra_unit_rate' => $rate,
            'currency' => 'LKR',
        ]);
        $plans->assignPlanToBusiness($business, $plan);
    }

    private function makeBusiness(string $name, string $slug): Business
    {
        return app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
    }
}

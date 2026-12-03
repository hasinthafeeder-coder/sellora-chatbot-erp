<?php

namespace Tests\Feature\Billing;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Enums\UsageProcessingOutcome;
use App\Domain\Billing\Models\AiUsageLedgerEntry;
use App\Domain\Billing\Models\BillingPlan;
use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Billing\Services\BillingPeriodResolver;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Services\ConversationManager;
use App\Domain\Orders\Support\Money;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\Support\AiProviderTestResponses;
use Tests\TestCase;

class AiUsageBillingTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_plan_creation_validation_rejects_negative_rates_and_allows_zero(): void
    {
        $service = app(BillingPlanService::class);

        $zero = $service->createPlan([
            'code' => 'zero_plan',
            'name' => 'Zero Plan',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'billing_period_kind' => BillingPeriodKind::CalendarMonth->value,
            'included_units' => 0,
            'extra_unit_rate' => '0.00',
            'currency' => 'LKR',
        ]);

        $this->assertSame(0, $zero->included_units);
        $this->assertSame('0.00', (string) $zero->extra_unit_rate);

        $this->expectException(\InvalidArgumentException::class);
        $service->createPlan([
            'code' => 'bad_plan',
            'name' => 'Bad Plan',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'included_units' => -1,
            'extra_unit_rate' => '1.00',
            'currency' => 'LKR',
        ]);
    }

    public function test_super_admin_can_manage_plans_and_tenant_cannot(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $tenant = User::factory()->create();
        $business = $this->makeBusiness('Tenant Co', 'tenant-co');
        app(BusinessService::class)->addMembership($business, $tenant, self::TEST_ROLE);

        $this->actingAs($tenant)
            ->get(route('admin.billing.plans.index'))
            ->assertForbidden();

        $this->actingAs($admin)
            ->get(route('admin.billing.plans.create'))
            ->assertOk();

        $this->actingAs($admin)
            ->post(route('admin.billing.plans.store'), [
                'name' => 'Starter',
                'code' => 'starter',
                'billing_period_kind' => BillingPeriodKind::CalendarMonth->value,
                'billing_unit' => BillingUnit::SuccessfulAiReply->value,
                'included_units' => 10,
                'extra_unit_rate' => '2.50',
                'currency' => 'LKR',
                'is_active' => '1',
            ])
            ->assertRedirect();

        $plan = BillingPlan::query()->where('code', 'starter')->firstOrFail();

        $this->actingAs($tenant)
            ->post(route('admin.billing.assignments.store'), [
                'business_id' => $business->id,
                'billing_plan_id' => $plan->id,
            ])
            ->assertForbidden();

        $this->actingAs($admin)
            ->post(route('admin.billing.assignments.store'), [
                'business_id' => $business->id,
                'billing_plan_id' => $plan->id,
            ])
            ->assertRedirect();

        $this->assertNotNull(app(BillingPlanService::class)->currentActivePlan($business));
    }

    public function test_included_allowance_then_extra_usage_charges(): void
    {
        $business = $this->makeBusiness('Usage Shop', 'usage-shop');
        $plan = $this->createAssignedPlan($business, included: 2, rate: '3.00');
        $billing = app(AiUsageBillingService::class);

        $first = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'u-1',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );
        $second = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'u-2',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );
        $third = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'u-3',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );

        $this->assertSame(1, $first->included_units_consumed);
        $this->assertSame(0, $first->extra_billable_units);
        $this->assertSame(1, $second->included_units_consumed);
        $this->assertSame(0, $second->extra_billable_units);
        $this->assertSame(0, $third->included_units_consumed);
        $this->assertSame(1, $third->extra_billable_units);
        $this->assertSame('3.00', (string) $third->extra_charge_amount);

        $overview = $billing->tenantUsageOverview($business);
        $this->assertTrue($overview['configured']);
        $this->assertSame(3, $overview['summary']['total_eligible_units']);
        $this->assertSame(2, $overview['summary']['included_units_consumed']);
        $this->assertSame(0, $overview['summary']['remaining_allowance']);
        $this->assertSame(1, $overview['summary']['extra_billable_units']);
        $this->assertSame('3.00', $overview['summary']['estimated_extra_charges']);
        $this->assertSame($plan->id, $overview['plan']['id']);
    }

    public function test_no_configured_plan_skips_charges_without_fabricating_price(): void
    {
        $business = $this->makeBusiness('No Plan Shop', 'no-plan-shop');
        $billing = app(AiUsageBillingService::class);

        $entry = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'np-1',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );

        $this->assertSame(UsageProcessingOutcome::SkippedNoPlan, $entry->processing_outcome);
        $this->assertSame('0.00', (string) $entry->extra_charge_amount);
        $this->assertNull($entry->extra_unit_rate_snapshot);

        $overview = $billing->tenantUsageOverview($business);
        $this->assertFalse($overview['configured']);
        $this->assertNull($overview['plan']);
    }

    public function test_idempotent_duplicate_usage_and_reversal(): void
    {
        $business = $this->makeBusiness('Idem Shop', 'idem-shop');
        $this->createAssignedPlan($business, included: 0, rate: '1.25');
        $billing = app(AiUsageBillingService::class);

        $a = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'same-key',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );
        $b = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'same-key',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );

        $this->assertSame($a->id, $b->id);
        $this->assertSame(1, AiUsageLedgerEntry::query()->where('business_id', $business->id)->where('event_type', 'usage')->count());

        $rev1 = $billing->reverseUsage($business, $a, 'rev-same');
        $rev2 = $billing->reverseUsage($business, $a, 'rev-same');
        $this->assertSame($rev1->id, $rev2->id);

        $overview = $billing->tenantUsageOverview($business);
        $this->assertSame(0, $overview['summary']['total_eligible_units']);
        $this->assertSame('0.00', $overview['summary']['estimated_extra_charges']);
    }

    public function test_tenant_isolation_for_ledger_and_dashboard(): void
    {
        $businessA = $this->makeBusiness('A Co', 'a-co');
        $businessB = $this->makeBusiness('B Co', 'b-co');
        $this->createAssignedPlan($businessA, included: 5, rate: '1.00');
        $this->createAssignedPlan($businessB, included: 5, rate: '9.00');

        $billing = app(AiUsageBillingService::class);
        $billing->recordUsageEvent(
            business: $businessA,
            idempotencyKey: 'a-1',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );

        $this->assertSame(1, $billing->paginateLedgerForBusiness($businessA)->total());
        $this->assertSame(0, $billing->paginateLedgerForBusiness($businessB)->total());

        $userB = User::factory()->create();
        app(BusinessService::class)->addMembership($businessB, $userB, self::TEST_ROLE);

        $this->actingAs($userB)
            ->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->get(route('billing.usage'))
            ->assertOk()
            ->assertDontSee('a-1', false);
    }

    public function test_calendar_month_boundaries_use_business_timezone(): void
    {
        $business = $this->makeBusiness('TZ Shop', 'tz-shop');
        $business->update(['timezone' => 'Asia/Colombo']);

        $resolver = app(BillingPeriodResolver::class);

        $firstInstant = CarbonImmutable::parse('2026-11-01 00:00:00', 'Asia/Colombo');
        $lastInstant = CarbonImmutable::parse('2026-11-30 23:59:59', 'Asia/Colombo');
        $decJan = CarbonImmutable::parse('2026-12-31 23:30:00', 'Asia/Colombo');
        $jan = CarbonImmutable::parse('2027-01-01 00:00:00', 'Asia/Colombo');

        $novFromStart = $resolver->resolve($business, $firstInstant);
        $novFromEnd = $resolver->resolve($business, $lastInstant);
        $dec = $resolver->resolve($business, $decJan);
        $janPeriod = $resolver->resolve($business, $jan);

        $this->assertSame('2026-11', $novFromStart['period_key']);
        $this->assertSame('2026-11', $novFromEnd['period_key']);
        $this->assertTrue($novFromStart['period_starts_at']->equalTo($novFromEnd['period_starts_at']));
        $this->assertSame('2026-12', $dec['period_key']);
        $this->assertSame('2027-01', $janPeriod['period_key']);
    }

    public function test_plan_change_preserves_historical_rate_snapshots(): void
    {
        $business = $this->makeBusiness('Change Shop', 'change-shop');
        $plans = app(BillingPlanService::class);
        $billing = app(AiUsageBillingService::class);

        $old = $plans->createPlan([
            'code' => 'old_rate',
            'name' => 'Old',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'included_units' => 0,
            'extra_unit_rate' => '1.00',
            'currency' => 'LKR',
        ]);
        $plans->assignPlanToBusiness($business, $old);

        $first = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'snap-1',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );

        $new = $plans->createPlan([
            'code' => 'new_rate',
            'name' => 'New',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'included_units' => 0,
            'extra_unit_rate' => '5.00',
            'currency' => 'LKR',
        ]);
        $plans->assignPlanToBusiness($business, $new);

        $second = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'snap-2',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );

        $this->assertSame('1.00', (string) $first->fresh()->extra_unit_rate_snapshot);
        $this->assertSame('5.00', (string) $second->extra_unit_rate_snapshot);
        $this->assertSame('old_rate', $first->plan_code_snapshot);
        $this->assertSame('new_rate', $second->plan_code_snapshot);
    }

    public function test_successful_ai_reply_integration_records_usage_once(): void
    {
        $business = $this->makeBusiness('AI Shop', 'ai-shop');
        $this->createAssignedPlan($business, included: 5, rate: '1.00');

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(false);
        $provider->shouldReceive('complete')->andReturnUsing(function (string $systemPrompt) {
            if (AiProviderTestResponses::isOrderExtractionPrompt($systemPrompt)) {
                return AiProviderTestResponses::notReadyExtraction();
            }

            return new AiProviderResponse(
                text: 'Hello from assistant',
                provider: 'gemini',
            );
        });
        $provider->shouldReceive('generate')->andReturn('Hello from assistant');
        $this->app->instance(AIProviderInterface::class, $provider);

        $assistant = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Hi there',
        );

        $this->assertSame('assistant', $assistant->role);
        $this->assertSame(1, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());

        // Simulate queue/webhook retry of the same accounting identity.
        $again = app(AiUsageBillingService::class)->recordSuccessfulAiReply($business, $assistant);
        $this->assertSame(1, AiUsageLedgerEntry::query()->where('business_id', $business->id)->count());
        $this->assertSame(
            app(AiUsageBillingService::class)->aiReplyIdempotencyKey((int) $assistant->id),
            $again->idempotency_key,
        );
    }

    public function test_ineligible_system_and_internal_messages_are_not_charged(): void
    {
        $business = $this->makeBusiness('Elig Shop', 'elig-shop');
        $this->createAssignedPlan($business, included: 5, rate: '1.00');

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $system = $conversation->messages()->create([
            'role' => 'system',
            'visibility' => MessageVisibility::Customer,
            'content' => 'paused',
            'metadata' => ['ai_suppressed' => true, 'outcome' => 'success'],
        ]);

        $note = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Internal,
            'content' => 'internal note',
            'metadata' => ['outcome' => 'success'],
        ]);

        $billing = app(AiUsageBillingService::class);
        $a = $billing->recordSuccessfulAiReply($business, $system);
        $b = $billing->recordSuccessfulAiReply($business, $note);

        $this->assertSame(UsageProcessingOutcome::SkippedIneligible, $a->processing_outcome);
        $this->assertSame(UsageProcessingOutcome::SkippedIneligible, $b->processing_outcome);

        $overview = $billing->tenantUsageOverview($business);
        $this->assertSame(0, $overview['summary']['total_eligible_units']);
    }

    public function test_dashboard_totals_match_ledger_totals(): void
    {
        $business = $this->makeBusiness('Match Shop', 'match-shop');
        $this->createAssignedPlan($business, included: 1, rate: '2.00');
        $billing = app(AiUsageBillingService::class);

        foreach (['m1', 'm2', 'm3'] as $key) {
            $billing->recordUsageEvent(
                business: $business,
                idempotencyKey: $key,
                billingUnit: BillingUnit::SuccessfulAiReply,
                sourceEventType: 'assistant_message',
                quantity: 1,
                usageAt: now(),
            );
        }

        $overview = $billing->tenantUsageOverview($business);
        $ledgerCharge = AiUsageLedgerEntry::query()
            ->where('business_id', $business->id)
            ->where('processing_outcome', UsageProcessingOutcome::Recorded->value)
            ->get()
            ->reduce(fn (string $carry, AiUsageLedgerEntry $entry) => Money::add($carry, (string) $entry->extra_charge_amount), Money::zero());

        $ledgerIncluded = (int) AiUsageLedgerEntry::query()
            ->where('business_id', $business->id)
            ->where('processing_outcome', UsageProcessingOutcome::Recorded->value)
            ->sum('included_units_consumed');

        $this->assertSame($ledgerCharge, $overview['summary']['estimated_extra_charges']);
        $this->assertSame($ledgerIncluded, $overview['summary']['included_units_consumed']);
        $this->assertSame(3, $overview['summary']['total_eligible_units']);
        $this->assertSame('4.00', $overview['summary']['estimated_extra_charges']);
    }

    public function test_tenant_cannot_mutate_ledger_via_browser(): void
    {
        $business = $this->makeBusiness('Safe Shop', 'safe-shop');
        $user = User::factory()->create();
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('admin.billing.plans.store'), [
                'name' => 'Hijack',
                'billing_unit' => BillingUnit::SuccessfulAiReply->value,
                'billing_period_kind' => BillingPeriodKind::CalendarMonth->value,
                'included_units' => 9999,
                'extra_unit_rate' => '0.00',
                'currency' => 'LKR',
            ])
            ->assertForbidden();
    }

    private function createAssignedPlan(Business $business, int $included, string $rate): BillingPlan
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

        return $plan;
    }

    private function makeBusiness(string $name, string $slug): Business
    {
        return app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
    }
}

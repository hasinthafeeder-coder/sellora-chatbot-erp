<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Enums\UsageProcessingOutcome;
use App\Domain\Billing\Models\AiUsageBillingPeriodSummary;
use App\Domain\Billing\Services\AiUsageBillingReconciliationService;
use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Billing\Services\BillingPlanService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class AiUsageBillingReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_dry_run_detects_summary_mismatch_without_repairing(): void
    {
        $business = $this->makeBusiness('Reconcile Co', 'reconcile-co');
        $this->createAssignedPlan($business, 2, '1.50');
        $billing = app(AiUsageBillingService::class);

        $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'r-1',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );
        $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'r-2',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );
        $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'r-3',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );

        $summary = AiUsageBillingPeriodSummary::query()
            ->where('business_id', $business->id)
            ->firstOrFail();

        // Corrupt derived counters only — ledger stays authoritative.
        $summary->forceFill([
            'total_eligible_units' => 99,
            'included_units_consumed' => 50,
            'extra_billable_units' => 40,
            'estimated_extra_charges' => '99.99',
        ])->save();

        $report = app(AiUsageBillingReconciliationService::class)->reconcile(
            business: $business,
            periodKey: $summary->period_key,
            dryRun: true,
        );

        $this->assertSame(1, $report['checked']);
        $this->assertSame(1, $report['mismatched']);
        $this->assertSame(0, $report['repaired']);
        $this->assertContains('total_eligible_units', $report['periods'][0]['discrepancies']);

        $summary->refresh();
        $this->assertSame(99, (int) $summary->total_eligible_units);
        $this->assertSame('99.99', (string) $summary->estimated_extra_charges);
    }

    public function test_repair_restores_summary_from_ledger_and_is_idempotent(): void
    {
        $business = $this->makeBusiness('Repair Co', 'repair-co');
        $this->createAssignedPlan($business, 1, '2.00');
        $billing = app(AiUsageBillingService::class);

        foreach (['a', 'b'] as $key) {
            $billing->recordUsageEvent(
                business: $business,
                idempotencyKey: $key,
                billingUnit: BillingUnit::SuccessfulAiReply,
                sourceEventType: 'assistant_message',
                quantity: 1,
                usageAt: now(),
            );
        }

        $summary = AiUsageBillingPeriodSummary::query()
            ->where('business_id', $business->id)
            ->firstOrFail();
        $periodKey = $summary->period_key;

        $summary->forceFill([
            'total_eligible_units' => 0,
            'included_units_consumed' => 0,
            'extra_billable_units' => 0,
            'estimated_extra_charges' => '0.00',
        ])->save();

        $service = app(AiUsageBillingReconciliationService::class);
        $first = $service->reconcile($business, $periodKey, dryRun: false);
        $second = $service->reconcile($business, $periodKey, dryRun: false);

        $this->assertSame('repaired', $first['periods'][0]['status']);
        $this->assertSame('matched', $second['periods'][0]['status']);

        $summary->refresh();
        $this->assertSame(2, (int) $summary->total_eligible_units);
        $this->assertSame(1, (int) $summary->included_units_consumed);
        $this->assertSame(1, (int) $summary->extra_billable_units);
        $this->assertSame('2.00', (string) $summary->estimated_extra_charges);
    }

    public function test_reconciliation_respects_reversals_and_tenant_scope(): void
    {
        $businessA = $this->makeBusiness('A Rec', 'a-rec');
        $businessB = $this->makeBusiness('B Rec', 'b-rec');
        $this->createAssignedPlan($businessA, 0, '3.00');
        $this->createAssignedPlan($businessB, 0, '9.00');

        $billing = app(AiUsageBillingService::class);
        $entry = $billing->recordUsageEvent(
            business: $businessA,
            idempotencyKey: 'rev-source',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );
        $billing->recordUsageEvent(
            business: $businessB,
            idempotencyKey: 'other-tenant',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );
        $billing->reverseUsage($businessA, $entry, 'rev-1');

        $summaryA = AiUsageBillingPeriodSummary::query()
            ->where('business_id', $businessA->id)
            ->firstOrFail();
        $summaryA->forceFill(['total_eligible_units' => 5])->save();

        $report = app(AiUsageBillingReconciliationService::class)->reconcile(
            business: $businessA,
            periodKey: $summaryA->period_key,
            dryRun: false,
        );

        $this->assertSame(1, $report['checked']);
        $summaryA->refresh();
        $this->assertSame(0, (int) $summaryA->total_eligible_units);
        $this->assertSame('0.00', (string) $summaryA->estimated_extra_charges);

        $summaryB = AiUsageBillingPeriodSummary::query()
            ->where('business_id', $businessB->id)
            ->firstOrFail();
        $this->assertSame(1, (int) $summaryB->total_eligible_units);
    }

    public function test_artisan_command_defaults_to_dry_run_and_rejects_tenant_http(): void
    {
        $business = $this->makeBusiness('Cmd Co', 'cmd-co');
        $this->createAssignedPlan($business, 5, '1.00');
        app(AiUsageBillingService::class)->recordUsageEvent(
            business: $business,
            idempotencyKey: 'cmd-1',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );

        $exit = Artisan::call('sellora:reconcile-ai-usage-billing', [
            '--business' => $business->id,
        ]);
        $this->assertSame(0, $exit);
        $this->assertStringContainsString('Dry-run', Artisan::output());

        $tenant = User::factory()->create();
        app(BusinessService::class)->addMembership($business, $tenant, 'member');

        // No public reconciliation route exists.
        $this->actingAs($tenant)
            ->post('/admin/billing/reconcile')
            ->assertNotFound();
    }

    public function test_inactive_plan_does_not_fabricate_charges_and_preserves_history(): void
    {
        $business = $this->makeBusiness('Inactive Plan Co', 'inactive-plan-co');
        $plans = app(BillingPlanService::class);
        $plan = $plans->createPlan([
            'code' => 'soon_inactive',
            'name' => 'Soon Inactive',
            'billing_unit' => BillingUnit::SuccessfulAiReply->value,
            'billing_period_kind' => BillingPeriodKind::CalendarMonth->value,
            'included_units' => 0,
            'extra_unit_rate' => '4.00',
            'currency' => 'LKR',
        ]);
        $plans->assignPlanToBusiness($business, $plan);

        $billing = app(AiUsageBillingService::class);
        $historical = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'hist-1',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );

        $plans->deactivate($plan);

        $after = $billing->recordUsageEvent(
            business: $business,
            idempotencyKey: 'after-1',
            billingUnit: BillingUnit::SuccessfulAiReply,
            sourceEventType: 'assistant_message',
            quantity: 1,
            usageAt: now(),
        );

        $this->assertSame('4.00', (string) $historical->fresh()->extra_unit_rate_snapshot);
        $this->assertSame(UsageProcessingOutcome::SkippedInactivePlan, $after->processing_outcome);
        $this->assertSame('0.00', (string) $after->extra_charge_amount);
        $this->assertNull($after->extra_unit_rate_snapshot);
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

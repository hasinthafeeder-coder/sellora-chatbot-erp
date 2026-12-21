<?php

namespace App\Domain\Analytics\Services;

use App\Domain\Billing\Services\TenantCreditDashboardService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Support\Money;
use App\Domain\Payments\Enums\OrderPaymentState;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

/**
 * Thin workspace dashboard aggregator for the authenticated active business.
 *
 * Authorization remains the caller's responsibility (BusinessContext / membership).
 * Reuses chatbot analytics + billing overviews. Lifecycle KPIs (Task 32 Decision 11)
 * are real queries over persisted order/fulfilment/payment state; it never invents
 * profit/COGS or low-stock thresholds.
 */
class TenantWorkspaceDashboardService
{
    public function __construct(
        private readonly TenantChatbotAnalyticsService $chatbotAnalytics,
        private readonly TenantCreditDashboardService $creditDashboard,
    ) {}

    /**
     * @param  array{preset?: string|null, from?: string|null, to?: string|null}  $dateInput
     * @return array<string, mixed>
     */
    public function forBusiness(Business $business, array $dateInput = [], ?CarbonImmutable $now = null): array
    {
        $chatbot = $this->chatbotAnalytics->dashboardForBusiness($business, $dateInput, $now);
        /** @var array{
         *     preset: string,
         *     timezone: string,
         *     from_date: string,
         *     to_date: string,
         *     starts_at: CarbonImmutable,
         *     ends_at: CarbonImmutable,
         *     label: string
         * } $range
         */
        $range = $chatbot['range'];
        $creditOverview = $this->creditDashboard->overview($business);

        return [
            'range' => $range,
            'ai' => $this->aiMetrics($chatbot),
            'billing' => $chatbot['billing'],
            'credits' => $creditOverview,
            'orders' => $this->orderMetrics($business, $range['starts_at'], $range['ends_at']),
            'expenses' => $this->expenseMetrics($business, $range['from_date'], $range['to_date']),
            'lifecycle' => $this->lifecycleMetrics($business, $range['starts_at'], $range['ends_at']),
            'sales' => $this->completedSalesMetrics($business, $range['starts_at'], $range['ends_at']),
            'profit' => [
                'available' => false,
                'reason' => 'Profit is unavailable because COGS / costing rules are not locked.',
            ],
            'low_stock' => [
                'available' => false,
                'reason' => 'Low-stock alerts are unavailable: no reorder threshold is defined in inventory rules.',
            ],
            'metric_notes' => array_merge($chatbot['metric_notes'] ?? [], $this->workspaceMetricNotes()),
        ];
    }

    /**
     * @param  array<string, mixed>  $chatbot
     * @return array<string, mixed>
     */
    private function aiMetrics(array $chatbot): array
    {
        $period = $chatbot['period'] ?? [];
        $reliability = $chatbot['ai_reliability'] ?? [];
        $current = $chatbot['current'] ?? [];

        return [
            'inbound_messages' => (int) ($period['customer_inbound_messages'] ?? 0),
            'successful_ai_replies' => (int) ($period['successful_ai_replies'] ?? 0),
            'ai_processing_failures' => (int) ($period['ai_processing_failures'] ?? 0),
            'human_handovers' => (int) ($period['human_handovers'] ?? 0),
            'human_agent_replies' => (int) ($period['human_agent_replies'] ?? 0),
            'gateway_successful_requests' => (int) ($reliability['successful_requests'] ?? 0),
            'gateway_failed_requests' => (int) ($reliability['failed_requests'] ?? 0),
            'awaiting_human' => (int) ($current['awaiting_human'] ?? 0),
            'chatbot_status' => $chatbot['chatbot']['status'] ?? null,
            'chatbot_status_label' => $chatbot['chatbot']['status_label'] ?? null,
            'source' => 'TenantChatbotAnalyticsService',
        ];
    }

    /**
     * @return array{
     *     available: bool,
     *     draft_created: int,
     *     proposed_created: int,
     *     draft_label: string,
     *     proposed_label: string,
     *     confirmation_implemented: bool,
     *     note: string
     * }
     */
    private function orderMetrics(
        Business $business,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
    ): array {
        $base = Order::query()
            ->where('business_id', $business->id)
            ->whereBetween('created_at', [$startsAt, $endsAt]);

        return [
            'available' => true,
            'draft_created' => (clone $base)->where('status', OrderStatus::Draft->value)->count(),
            'proposed_created' => (clone $base)->where('status', OrderStatus::Proposed->value)->count(),
            'draft_label' => OrderStatus::Draft->staffReviewLabel(),
            'proposed_label' => OrderStatus::Proposed->staffReviewLabel(),
            'confirmation_implemented' => true,
            'note' => 'Draft and proposed counts use orders created_at in the selected range. Proposed orders are pending staff review and are not confirmed.',
        ];
    }

    /**
     * Task 32 Decision 11 progressive KPIs. Every figure is a real query over
     * persisted lifecycle data; zero means "none", never "not implemented".
     * Fulfilment and payment figures are current snapshots (not period-filtered).
     *
     * @return array<string, mixed>
     */
    private function lifecycleMetrics(
        Business $business,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
    ): array {
        $orders = fn () => Order::query()->where('orders.business_id', $business->id);
        $confirmed = fn () => $orders()->where('orders.status', OrderStatus::Confirmed->value);

        $pendingProposals = $orders()
            ->where('orders.status', OrderStatus::Proposed->value)
            ->where(function ($query): void {
                $query->whereNotNull('orders.conversation_id')
                    ->orWhereNotNull('orders.proposal_payload');
            })
            ->count();

        $confirmedInPeriod = $confirmed()
            ->whereBetween('orders.confirmed_at', [$startsAt, $endsAt])
            ->count();

        $confirmedTotal = $confirmed()->count();
        $fulfilmentCompleted = $confirmed()->fullyFulfilled()->count();
        $fulfilmentPartial = $confirmed()->partiallyFulfilled()->count();
        $fulfilmentNone = $confirmed()->nothingFulfilled()->count();

        $unpaid = $confirmed()
            ->where(function ($query): void {
                $query->where('orders.payment_status', OrderPaymentState::Unpaid->value)
                    ->orWhereNull('orders.payment_status');
            })
            ->count();
        $underReview = $confirmed()
            ->where('orders.payment_status', OrderPaymentState::UnderReview->value)
            ->count();

        return [
            'pending_proposals' => [
                'count' => $pendingProposals,
                'empty' => $pendingProposals === 0,
                'label' => OrderStatus::Proposed->staffReviewLabel(),
                'note' => 'Current snapshot: proposed orders created from a conversation/chatbot proposal, awaiting staff confirmation.',
            ],
            'confirmed_orders' => [
                'count' => $confirmedInPeriod,
                'empty' => $confirmedInPeriod === 0,
                'note' => 'Orders with status confirmed and confirmed_at in the selected range. Confirmation does not deduct stock or collect payment.',
            ],
            'fulfilment' => [
                'total_confirmed' => $confirmedTotal,
                'not_fulfilled' => $fulfilmentNone,
                'partial' => $fulfilmentPartial,
                'completed' => $fulfilmentCompleted,
                'empty' => $confirmedTotal === 0,
                'note' => 'Current snapshot across all confirmed orders (not period-filtered). Fulfilment state is computed from fulfilled vs ordered line quantities.',
            ],
            'payments' => [
                'unpaid' => $unpaid,
                'under_review' => $underReview,
                'pending_total' => $unpaid + $underReview,
                'empty' => ($unpaid + $underReview) === 0,
                'note' => 'Current snapshot of confirmed orders with payment status Unpaid or Under review. Counts only — no amounts are summed or treated as revenue.',
            ],
        ];
    }

    /**
     * Completed sale = confirmed AND fully fulfilled (Decision 10). Period filter
     * uses confirmed_at, matching the /sales page.
     *
     * @return array<string, mixed>
     */
    private function completedSalesMetrics(
        Business $business,
        CarbonImmutable $startsAt,
        CarbonImmutable $endsAt,
    ): array {
        $count = Order::query()
            ->where('orders.business_id', $business->id)
            ->completedSales()
            ->whereBetween('orders.confirmed_at', [$startsAt, $endsAt])
            ->count();

        return [
            'available' => true,
            'completed_count' => $count,
            'empty' => $count === 0,
            'definition' => 'Confirmed orders that are fully fulfilled, confirmed in the selected range.',
            'note' => 'Counts only; no revenue or profit is derived. Confirmation alone is not a completed sale.',
        ];
    }

    /**
     * @return array{
     *     available: bool,
     *     active_count: int,
     *     total_amount: string,
     *     currency: string,
     *     empty: bool,
     *     note: string
     * }
     */
    private function expenseMetrics(Business $business, string $fromDate, string $toDate): array
    {
        $query = Expense::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->whereDate('occurred_on', '>=', $fromDate)
            ->whereDate('occurred_on', '<=', $toDate);

        $activeCount = (clone $query)->count();
        $sum = (clone $query)->toBase()->sum('amount');

        $total = $sum === null || $sum === ''
            ? Money::zero()
            : Money::of((string) BigDecimal::of((string) $sum)->toScale(Money::SCALE, RoundingMode::HalfUp), 'Expense total');

        return [
            'available' => true,
            'active_count' => $activeCount,
            'total_amount' => $total,
            'currency' => $business->currency ?: 'LKR',
            'empty' => $activeCount === 0,
            'note' => 'Active expenses with occurred_on inside the selected analytics date range. Inactive expenses are excluded. This is not a profit figure.',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function workspaceMetricNotes(): array
    {
        return [
            'orders' => 'Period counts of orders created_at within the analytics range, split by draft vs proposed.',
            'lifecycle' => 'Pending proposals, fulfilment progress, and pending payments are current snapshots; confirmed orders use confirmed_at in range.',
            'expenses' => 'Period sum of active expense amounts by occurred_on in the business calendar range.',
            'sales' => 'Completed sales = confirmed and fully fulfilled orders, filtered by confirmed_at in range.',
            'profit' => 'Unavailable until COGS rules are locked.',
            'low_stock' => 'Unavailable: inventory has stock_quantity movements but no reorder/low-stock threshold rule.',
            'ai' => 'Inbound/outbound AI activity and handovers come from TenantChatbotAnalyticsService period metrics; gateway success/failure from ai_request_events.',
            'billing' => 'Calendar-month hybrid allowance overview via AiUsageBillingService. Extra charges are estimates only.',
            'credits' => 'AI credit balances from CreditAccountService / TenantCreditDashboardService (ledger). Distinct from hybrid unit allowance.',
        ];
    }
}

<?php

namespace App\Domain\Reports\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Support\Money;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Tenant-scoped business reports (Task 35 foundation).
 *
 * Aggregates confirmed sales, stock levels, and expenses only.
 * Never invents profit/COGS, discounts, or taxes.
 */
class BusinessReportService
{
    /**
     * @param  array{from?: string|null, to?: string|null}  $filters
     * @return array<string, mixed>
     */
    public function overview(Business $business, array $filters = [], ?CarbonImmutable $now = null): array
    {
        $range = $this->resolveRange($business, $filters, $now);

        return [
            'range' => $range,
            'sales' => $this->salesSummary($business, $range['starts_at'], $range['ends_at']),
            'stock' => $this->stockSummary($business),
            'expenses' => $this->expenseSummary($business, $range['from_date'], $range['to_date']),
            'profit' => [
                'available' => false,
                'reason' => 'Profit reporting is unavailable until COGS / costing rules are locked.',
            ],
            'attribution' => [
                'available' => true,
                'note' => 'Attribution metrics use observed Meta referral identifiers only; Marketing API spend sync is separate.',
            ],
        ];
    }

    /**
     * @return list<array<string, string|int|null>>
     */
    public function salesCsvRows(Business $business, CarbonImmutable $startsAt, CarbonImmutable $endsAt): array
    {
        $orders = Order::query()
            ->where('business_id', $business->id)
            ->where('status', OrderStatus::Confirmed->value)
            ->whereBetween('confirmed_at', [$startsAt, $endsAt])
            ->with(['customer'])
            ->orderBy('confirmed_at')
            ->get();

        $rows = [];
        foreach ($orders as $order) {
            $rows[] = [
                'order_id' => (int) $order->id,
                'confirmed_at' => optional($order->confirmed_at)?->toIso8601String(),
                'customer_name' => $order->customer_name,
                'customer_phone' => $order->customer_phone,
                'subtotal' => (string) $order->subtotal,
                'delivery_fee' => $order->delivery_fee_amount !== null ? (string) $order->delivery_fee_amount : '',
                'total' => (string) $order->total,
                'currency' => (string) ($order->currency ?: 'LKR'),
                'payment_status' => (string) ($order->payment_status ?? 'unpaid'),
            ];
        }

        return $rows;
    }

    /**
     * @param  array{from?: string|null, to?: string|null}  $filters
     * @return array{
     *     timezone: string,
     *     from_date: string,
     *     to_date: string,
     *     starts_at: CarbonImmutable,
     *     ends_at: CarbonImmutable,
     *     label: string
     * }
     */
    public function resolveRange(Business $business, array $filters = [], ?CarbonImmutable $now = null): array
    {
        $timezone = $business->timezone ?: 'Asia/Colombo';
        $now ??= CarbonImmutable::now($timezone);

        $from = filled($filters['from'] ?? null)
            ? CarbonImmutable::createFromFormat('Y-m-d', (string) $filters['from'], $timezone)->startOfDay()
            : $now->startOfMonth();

        $to = filled($filters['to'] ?? null)
            ? CarbonImmutable::createFromFormat('Y-m-d', (string) $filters['to'], $timezone)->endOfDay()
            : $now->endOfDay();

        if ($from->greaterThan($to)) {
            throw new InvalidArgumentException('Report "from" date must be on or before "to" date.');
        }

        return [
            'timezone' => $timezone,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'starts_at' => $from,
            'ends_at' => $to,
            'label' => $from->toDateString().' → '.$to->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function salesSummary(Business $business, CarbonImmutable $startsAt, CarbonImmutable $endsAt): array
    {
        $orders = Order::query()
            ->where('business_id', $business->id)
            ->where('status', OrderStatus::Confirmed->value)
            ->whereBetween('confirmed_at', [$startsAt, $endsAt])
            ->get(['id', 'total', 'subtotal', 'delivery_fee_amount', 'currency']);

        $count = $orders->count();
        $gross = Money::zero();
        foreach ($orders as $order) {
            $gross = Money::add($gross, (string) $order->total);
        }

        return [
            'confirmed_order_count' => $count,
            'gross_sales_total' => $gross,
            'currency' => $business->currency ?: 'LKR',
            'average_order_value' => $count > 0
                ? (string) BigDecimal::of($gross)->dividedBy($count, Money::SCALE, RoundingMode::HalfUp)
                : Money::zero(),
            'source' => 'orders.status=confirmed by confirmed_at',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function stockSummary(Business $business): array
    {
        $variants = ProductVariant::query()
            ->whereHas('product', function ($query) use ($business) {
                $query->where('business_id', $business->id)->where('is_active', true);
            })
            ->get(['id', 'stock_quantity', 'is_available']);

        $onHand = 0;
        $availableSkus = 0;
        $unavailableSkus = 0;
        foreach ($variants as $variant) {
            $onHand += (int) $variant->stock_quantity;
            if ($variant->is_available) {
                $availableSkus++;
            } else {
                $unavailableSkus++;
            }
        }

        $activeProducts = Product::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->count();

        return [
            'active_products' => $activeProducts,
            'variant_count' => $variants->count(),
            'available_skus' => $availableSkus,
            'unavailable_skus' => $unavailableSkus,
            'units_on_hand' => $onHand,
            'source' => 'product_variants.stock_quantity (inventory ledger)',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function expenseSummary(Business $business, string $fromDate, string $toDate): array
    {
        /** @var Collection<int, Expense> $expenses */
        $expenses = Expense::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->whereBetween('occurred_on', [$fromDate, $toDate])
            ->get(['amount', 'currency']);

        $total = Money::zero();
        foreach ($expenses as $expense) {
            $total = Money::add($total, (string) $expense->amount);
        }

        return [
            'expense_count' => $expenses->count(),
            'expense_total' => $total,
            'currency' => $business->currency ?: 'LKR',
            'source' => 'expenses.is_active by occurred_on',
        ];
    }
}

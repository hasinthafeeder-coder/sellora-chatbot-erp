<?php

namespace App\Domain\Orders\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Fulfilment\Enums\FulfilmentBatchStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Payments\Enums\OrderPaymentState;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;

/**
 * Task 32 Phase E (Decision 10) — read-only "Sales" view.
 *
 * Completed sale (this release) = order status `confirmed` AND fulfilment state
 * completed (every line fully fulfilled; see Order::scopeCompletedSales()).
 * Confirmation alone is never a completed sale. Payment state is a separate
 * dimension and does not gate listing.
 *
 * Date filter: applied to `orders.confirmed_at` in the business timezone.
 * Fulfilment batches have no dedicated `completed_at` column, so confirmed_at
 * is the single reliable, indexed-friendly timestamp; the latest completed
 * batch `updated_at` is shown only as an approximate "fulfilled at".
 *
 * This service never writes orders, stock, or payments.
 */
class CompletedSalesService
{
    /**
     * @param  array{from?: ?string, to?: ?string, payment_status?: ?string}  $filters
     */
    public function paginateForBusiness(Business $business, int $perPage = 20, array $filters = []): LengthAwarePaginator
    {
        return $this->queryForBusiness($business, $filters)
            ->with(['customer'])
            ->withCount('items')
            ->withMax(
                ['fulfilmentBatches as fulfilled_at_max' => function (Builder $batches): void {
                    $batches->where('status', FulfilmentBatchStatus::Completed->value);
                }],
                'updated_at',
            )
            ->orderByDesc('confirmed_at')
            ->orderByDesc('orders.id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Business-scoped completed-sales query (also used for counts).
     *
     * @param  array{from?: ?string, to?: ?string, payment_status?: ?string}  $filters
     * @return Builder<Order>
     */
    public function queryForBusiness(Business $business, array $filters = []): Builder
    {
        $query = Order::query()
            ->where('orders.business_id', $business->id)
            ->completedSales();

        $timezone = $business->timezone ?: 'Asia/Colombo';

        $from = $this->parseDate($filters['from'] ?? null, $timezone);
        if ($from !== null) {
            $query->where('orders.confirmed_at', '>=', $from->startOfDay()->utc());
        }

        $to = $this->parseDate($filters['to'] ?? null, $timezone);
        if ($to !== null) {
            $query->where('orders.confirmed_at', '<=', $to->endOfDay()->utc());
        }

        $payment = OrderPaymentState::tryFrom((string) ($filters['payment_status'] ?? ''));
        if ($payment !== null) {
            $query->where('orders.payment_status', $payment->value);
        }

        return $query;
    }

    private function parseDate(mixed $value, string $timezone): ?CarbonImmutable
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value, $timezone) ?: null;
        } catch (\Throwable) {
            return null;
        }
    }
}

<?php

namespace App\Domain\Customers\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Support\Money;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use InvalidArgumentException;

/**
 * Read-only customer CRM insights from authoritative order history.
 *
 * Spend uses confirmed order totals only. Does not invent loyalty tiers.
 */
class CustomerInsightService
{
    /**
     * @return array{
     *     order_count: int,
     *     confirmed_order_count: int,
     *     total_spend: string,
     *     currency: string,
     *     last_order_at: ?string,
     *     previously_purchased: list<array{product_name: string, quantity: int}>
     * }
     */
    public function summarize(Business $business, Customer $customer): array
    {
        $this->assertOwned($business, $customer);

        $orders = Order::query()
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->with(['items'])
            ->orderByDesc('id')
            ->get();

        $confirmed = $orders->filter(
            fn (Order $order): bool => $order->status === OrderStatus::Confirmed
        );

        $spend = Money::zero();
        foreach ($confirmed as $order) {
            $spend = Money::add($spend, (string) $order->total);
        }

        /** @var array<string, int> $products */
        $products = [];
        foreach ($confirmed as $order) {
            foreach ($order->items as $item) {
                $name = (string) $item->product_name;
                $products[$name] = ($products[$name] ?? 0) + (int) $item->quantity;
            }
        }

        arsort($products);
        $previouslyPurchased = [];
        foreach (array_slice($products, 0, 20, true) as $name => $qty) {
            $previouslyPurchased[] = [
                'product_name' => $name,
                'quantity' => $qty,
            ];
        }

        $lastConfirmed = $confirmed->sortByDesc(
            fn (Order $order) => $order->confirmed_at?->getTimestamp() ?? 0
        )->first();

        return [
            'order_count' => $orders->count(),
            'confirmed_order_count' => $confirmed->count(),
            'total_spend' => $spend,
            'currency' => $business->currency ?: 'LKR',
            'last_order_at' => $lastConfirmed?->confirmed_at?->toIso8601String(),
            'previously_purchased' => $previouslyPurchased,
        ];
    }

    /**
     * @return LengthAwarePaginator<int, Order>
     */
    public function paginateOrders(Business $business, Customer $customer, int $perPage = 15): LengthAwarePaginator
    {
        $this->assertOwned($business, $customer);

        return Order::query()
            ->where('business_id', $business->id)
            ->where('customer_id', $customer->id)
            ->withCount('items')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Index helpers: spend map for the current page of customers.
     *
     * @param  Collection<int, Customer>  $customers
     * @return array<int, array{confirmed_order_count: int, total_spend: string}>
     */
    public function spendIndex(Business $business, Collection $customers): array
    {
        $ids = $customers->pluck('id')->filter()->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return [];
        }

        $orders = Order::query()
            ->where('business_id', $business->id)
            ->whereIn('customer_id', $ids)
            ->where('status', OrderStatus::Confirmed->value)
            ->get(['customer_id', 'total']);

        $map = [];
        foreach ($ids as $id) {
            $map[$id] = [
                'confirmed_order_count' => 0,
                'total_spend' => Money::zero(),
            ];
        }

        foreach ($orders as $order) {
            $cid = (int) $order->customer_id;
            if (! isset($map[$cid])) {
                continue;
            }
            $map[$cid]['confirmed_order_count']++;
            $map[$cid]['total_spend'] = Money::add($map[$cid]['total_spend'], (string) $order->total);
        }

        return $map;
    }

    private function assertOwned(Business $business, Customer $customer): void
    {
        if ((int) $customer->business_id !== (int) $business->id) {
            throw new InvalidArgumentException('Customer does not belong to this business.');
        }
    }
}

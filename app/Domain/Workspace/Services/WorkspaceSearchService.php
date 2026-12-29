<?php

namespace App\Domain\Workspace\Services;

use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Customers\Models\Customer;
use App\Domain\Orders\Models\Order;
use App\Domain\Products\Models\Product;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

/**
 * Tenant-scoped workspace global search.
 *
 * Read-only. Every query is constrained by `business_id` of the server-resolved
 * Business (never a client-supplied id), and a result group is only searched when
 * the user passes the model's `viewAny` policy. Only display fields and
 * workspace route URLs are returned — no money amounts, payloads or storage paths.
 *
 * Searched types and columns:
 *  - products:      name, sku
 *  - customers:     name, phone   (the customers table has no email column)
 *  - orders:        id (exact, "#123" or "123"), customer_name
 *                   (orders have no reference column)
 *  - conversations: customer_name, customer_phone
 *
 * Deliberately NOT searched (cannot be searched safely / not locked):
 *  - Conversation message bodies: may hold private or staff-internal content.
 *  - Order delivery address, payment evidence, bank details, proposal payloads.
 *  - Suppliers, purchases, expenses, inventory: out of scope for this task;
 *    each has its own module search.
 */
class WorkspaceSearchService
{
    public const MIN_QUERY_LENGTH = 2;

    public const MAX_QUERY_LENGTH = 100;

    public const GROUP_LIMIT = 6;

    private const LIKE_ESCAPE = '!';

    /**
     * @return array{query: string, groups: list<array{key: string, label: string, items: list<array{id: int, title: string, subtitle: ?string, url: string}>}>, total: int}
     */
    public function search(Business $business, User $user, string $query): array
    {
        $query = $this->normalizeQuery($query);

        $result = ['query' => $query, 'groups' => [], 'total' => 0];

        if (mb_strlen($query) < self::MIN_QUERY_LENGTH) {
            return $result;
        }

        $gate = Gate::forUser($user);
        $term = $this->likeTerm($query);

        $groups = [];

        if ($gate->allows('viewAny', Product::class)) {
            $groups[] = ['key' => 'products', 'label' => 'Products', 'items' => $this->products($business, $term)];
        }

        if ($gate->allows('viewAny', Customer::class)) {
            $groups[] = ['key' => 'customers', 'label' => 'Customers', 'items' => $this->customers($business, $term)];
        }

        if ($gate->allows('viewAny', Order::class)) {
            $groups[] = ['key' => 'orders', 'label' => 'Orders', 'items' => $this->orders($business, $query, $term)];
        }

        if ($gate->allows('viewAny', Conversation::class)
            && app(ModuleEntitlementService::class)->isEnabled($business, BusinessModule::Chatbot)) {
            $groups[] = ['key' => 'conversations', 'label' => 'Conversations', 'items' => $this->conversations($business, $term)];
        }

        foreach ($groups as $group) {
            if ($group['items'] === []) {
                continue;
            }

            $result['groups'][] = $group;
            $result['total'] += count($group['items']);
        }

        return $result;
    }

    /**
     * @return list<array{id: int, title: string, subtitle: ?string, url: string}>
     */
    private function products(Business $business, string $term): array
    {
        return Product::query()
            ->where('business_id', $business->id)
            ->where(function (Builder $inner) use ($term) {
                $this->whereLike($inner, 'name', $term);
                $this->whereLike($inner, 'sku', $term, or: true);
            })
            ->orderBy('name')
            ->limit(self::GROUP_LIMIT)
            ->get(['id', 'name', 'sku', 'is_active'])
            ->map(fn (Product $product) => [
                'id' => (int) $product->id,
                'title' => (string) $product->name,
                'subtitle' => $this->joinParts([
                    $product->sku !== null && $product->sku !== '' ? 'SKU '.$product->sku : null,
                    $product->is_active ? null : 'Inactive',
                ]),
                'url' => route('products.edit', $product, false),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{id: int, title: string, subtitle: ?string, url: string}>
     */
    private function customers(Business $business, string $term): array
    {
        return Customer::query()
            ->where('business_id', $business->id)
            ->where(function (Builder $inner) use ($term) {
                $this->whereLike($inner, 'name', $term);
                $this->whereLike($inner, 'phone', $term, or: true);
            })
            ->orderBy('name')
            ->limit(self::GROUP_LIMIT)
            ->get(['id', 'name', 'phone', 'is_active'])
            ->map(fn (Customer $customer) => [
                'id' => (int) $customer->id,
                'title' => (string) $customer->name,
                'subtitle' => $this->joinParts([
                    $customer->phone,
                    $customer->is_active ? null : 'Inactive',
                ]),
                'url' => route('customers.edit', $customer, false),
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{id: int, title: string, subtitle: ?string, url: string}>
     */
    private function orders(Business $business, string $query, string $term): array
    {
        $orderId = $this->orderIdFromQuery($query);

        return Order::query()
            ->where('business_id', $business->id)
            ->where(function (Builder $inner) use ($term, $orderId) {
                $this->whereLike($inner, 'customer_name', $term);

                if ($orderId !== null) {
                    $inner->orWhere('id', $orderId);
                }
            })
            ->orderByDesc('id')
            ->limit(self::GROUP_LIMIT)
            ->get(['id', 'customer_name', 'status'])
            ->map(fn (Order $order) => [
                'id' => (int) $order->id,
                'title' => 'Order #'.$order->id,
                'subtitle' => $this->joinParts([
                    $order->customer_name,
                    $order->status?->staffReviewLabel(),
                ]),
                'url' => route('orders.show', $order, false),
            ])
            ->values()
            ->all();
    }

    /**
     * Customer name/phone only — message bodies are never queried or returned.
     *
     * @return list<array{id: int, title: string, subtitle: ?string, url: string}>
     */
    private function conversations(Business $business, string $term): array
    {
        return Conversation::query()
            ->where('business_id', $business->id)
            ->where(function (Builder $inner) use ($term) {
                $this->whereLike($inner, 'customer_name', $term);
                $this->whereLike($inner, 'customer_phone', $term, or: true);
            })
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->limit(self::GROUP_LIMIT)
            ->get(['id', 'customer_name', 'customer_phone', 'channel', 'status'])
            ->map(fn (Conversation $conversation) => [
                'id' => (int) $conversation->id,
                'title' => $this->conversationTitle($conversation),
                'subtitle' => $this->joinParts([
                    $conversation->customer_name ? $conversation->customer_phone : null,
                    $conversation->channel,
                    $conversation->status?->label(),
                ]),
                'url' => route('conversations.show', $conversation, false),
            ])
            ->values()
            ->all();
    }

    private function conversationTitle(Conversation $conversation): string
    {
        foreach ([$conversation->customer_name, $conversation->customer_phone] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return $candidate;
            }
        }

        return 'Conversation #'.$conversation->id;
    }

    private function normalizeQuery(string $query): string
    {
        $query = preg_replace('/\s+/u', ' ', trim($query)) ?? '';

        return mb_substr($query, 0, self::MAX_QUERY_LENGTH);
    }

    /**
     * Lower-cased `%term%` with LIKE wildcards (and the escape char) neutralised.
     */
    private function likeTerm(string $query): string
    {
        $escaped = str_replace(
            [self::LIKE_ESCAPE, '%', '_'],
            [self::LIKE_ESCAPE.self::LIKE_ESCAPE, self::LIKE_ESCAPE.'%', self::LIKE_ESCAPE.'_'],
            mb_strtolower($query),
        );

        return '%'.$escaped.'%';
    }

    /**
     * Case-insensitive, escape-aware LIKE that behaves the same on SQLite, MySQL and PostgreSQL.
     * $column is always a hard-coded literal from this class.
     */
    private function whereLike(Builder $query, string $column, string $term, bool $or = false): void
    {
        $sql = 'LOWER('.$column.") LIKE ? ESCAPE '".self::LIKE_ESCAPE."'";

        $or ? $query->orWhereRaw($sql, [$term]) : $query->whereRaw($sql, [$term]);
    }

    private function orderIdFromQuery(string $query): ?int
    {
        if (preg_match('/^#?(\d{1,15})$/', $query, $matches) !== 1) {
            return null;
        }

        $id = (int) $matches[1];

        return $id > 0 ? $id : null;
    }

    /**
     * @param  list<?string>  $parts
     */
    private function joinParts(array $parts): ?string
    {
        $parts = array_values(array_filter(
            $parts,
            fn ($part) => is_string($part) && trim($part) !== '',
        ));

        return $parts === [] ? null : implode(' · ', $parts);
    }
}

<?php

namespace App\Domain\Products\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Orders\Support\Money;
use App\Domain\Products\Models\Product;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * Provides grounded product knowledge for the chatbot.
 *
 * Always reads from application data scoped to the resolved BusinessContext.
 * Never invents catalog facts. Never loads another business's catalog.
 */
class ProductKnowledgeService
{
    public function __construct(
        private readonly BusinessContext $businessContext,
    ) {}

    /**
     * Active products with variants for the current business only.
     *
     * @return Collection<int, Product>
     */
    public function activeCatalog(): Collection
    {
        $business = $this->requireBusiness();

        return $business->products()
            ->where('is_active', true)
            ->with(['variants' => fn ($query) => $query->orderBy('id')])
            ->orderBy('id')
            ->get();
    }

    /**
     * Structured catalog payload for tests and debugging.
     *
     * @return array{
     *     data_classification: string,
     *     currency: string,
     *     unavailable_information: list<string>,
     *     products: list<array<string, mixed>>
     * }
     */
    public function authoritativeCatalog(): array
    {
        $business = $this->requireBusiness();
        $currency = $business->currency;

        $products = $this->activeCatalog()->map(function (Product $product) use ($currency): array {
            return [
                'sku' => $product->sku,
                'name' => $product->name,
                'description' => $product->description,
                'is_test_data' => str_starts_with((string) $product->sku, 'TEST-'),
                'variants' => $product->variants->map(function ($variant) use ($currency): array {
                    return [
                        'sku' => $variant->sku,
                        'name' => $variant->name,
                        'attributes' => $variant->attributes ?? [],
                        'price' => Money::of($variant->price, 'Variant price'),
                        'currency' => $currency,
                        'stock_quantity' => (int) $variant->stock_quantity,
                        'is_available' => (bool) $variant->is_available,
                    ];
                })->values()->all(),
            ];
        })->values()->all();

        return [
            'data_classification' => 'TEST DATA — fictional catalog for AI Sales Proof v0.1',
            'currency' => $currency,
            'unavailable_information' => [
                'Delivery fees are not configured.',
                'Delivery times are not configured.',
                'Discounts and promotions are not configured.',
                'Order creation is not available in this phase.',
            ],
            'products' => $products,
        ];
    }

    /**
     * Markdown/text block injected into the sales system prompt.
     */
    public function toPromptContext(): string
    {
        $catalog = $this->authoritativeCatalog();
        $currency = $catalog['currency'];

        $lines = [
            '## Authoritative product knowledge (application database)',
            '',
            'DATA CLASSIFICATION: '.$catalog['data_classification'],
            'Currency: '.$currency,
            '',
            'Information that is NOT available (do not invent):',
        ];

        foreach ($catalog['unavailable_information'] as $item) {
            $lines[] = '- '.$item;
        }

        $lines[] = '';

        if ($catalog['products'] === []) {
            $lines[] = 'No active products are currently configured in the database.';

            return implode("\n", $lines);
        }

        foreach ($catalog['products'] as $product) {
            $lines[] = '### Product: '.$product['name'];
            $lines[] = 'SKU: '.$product['sku'];
            if ($product['is_test_data']) {
                $lines[] = 'Note: This is TEST DATA.';
            }
            $lines[] = '';
            $lines[] = (string) $product['description'];
            $lines[] = '';
            $lines[] = 'Variants:';

            foreach ($product['variants'] as $variant) {
                $colour = data_get($variant, 'attributes.colour', 'n/a');
                $size = data_get($variant, 'attributes.size', 'n/a');
                $availability = $variant['is_available'] ? 'in stock' : 'unavailable';
                $lines[] = sprintf(
                    '- %s | colour=%s | size=%s | price=%s %s | stock=%d | status=%s | sku=%s',
                    $variant['name'],
                    $colour,
                    $size,
                    $variant['currency'],
                    $variant['price'],
                    $variant['stock_quantity'],
                    $availability,
                    $variant['sku']
                );
            }

            $lines[] = '';
        }

        $lines[] = 'Rules for using this knowledge:';
        $lines[] = '- Treat the stock and prices above as the only truth.';
        $lines[] = '- If a variant has stock=0 or status=unavailable, say it is currently unavailable.';
        $lines[] = '- If the customer asks for delivery fees, delivery times, discounts, or order placement, say that information is not currently configured / available.';

        return implode("\n", $lines);
    }

    private function requireBusiness(): Business
    {
        $business = $this->businessContext->business();

        if ($business === null) {
            throw new RuntimeException('Business context is required to load product knowledge.');
        }

        return $business;
    }
}

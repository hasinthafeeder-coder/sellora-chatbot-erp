<?php

namespace App\Domain\Chatbot\Data;

/**
 * Normalized, tenant-scoped facts for a sales AI request.
 *
 * Prices are fixed-precision decimal strings. Never invent missing policies.
 * Feeder products are discovery-only verified prices; local products remain
 * the orderable Sellora catalog.
 */
final class SalesContext
{
    /**
     * @param  array{
     *     id: int,
     *     name: string,
     *     currency: string,
     *     timezone: string,
     * }  $business
     * @param  array<string, mixed>  $knowledge
     * @param  list<array<string, mixed>>  $products
     * @param  list<string>  $unavailable
     * @param  list<array<string, mixed>>  $feederProducts
     * @param  array{status: string, error: string|null, from_cache: bool}  $feederCatalog
     */
    public function __construct(
        public readonly array $business,
        public readonly array $knowledge,
        public readonly array $products,
        public readonly array $unavailable,
        public readonly array $feederProducts = [],
        public readonly array $feederCatalog = [
            'status' => 'disconnected',
            'error' => null,
            'from_cache' => false,
        ],
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'business' => $this->business,
            'knowledge' => $this->knowledge,
            'products' => $this->products,
            'feeder_products' => $this->feederProducts,
            'feeder_catalog' => $this->feederCatalog,
            'unavailable_information' => $this->unavailable,
        ];
    }
}

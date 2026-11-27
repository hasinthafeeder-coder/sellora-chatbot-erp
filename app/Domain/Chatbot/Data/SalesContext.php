<?php

namespace App\Domain\Chatbot\Data;

/**
 * Normalized, tenant-scoped facts for a sales AI request.
 *
 * Prices are fixed-precision decimal strings. Never invent missing policies.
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
     */
    public function __construct(
        public readonly array $business,
        public readonly array $knowledge,
        public readonly array $products,
        public readonly array $unavailable,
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
            'unavailable_information' => $this->unavailable,
        ];
    }
}

<?php

namespace App\Domain\Orders\Exceptions;

/**
 * Confirmation blocked because live stock cannot cover ordered quantities.
 *
 * @phpstan-type Shortfall array{product_variant_id: int, sku: ?string, ordered: int, available: int}
 */
class OrderInsufficientStockException extends OrderException
{
    /**
     * @param  list<Shortfall>  $shortfalls
     */
    public function __construct(
        string $message,
        private readonly array $shortfalls = [],
    ) {
        parent::__construct($message);
    }

    /**
     * @return list<Shortfall>
     */
    public function shortfalls(): array
    {
        return $this->shortfalls;
    }
}

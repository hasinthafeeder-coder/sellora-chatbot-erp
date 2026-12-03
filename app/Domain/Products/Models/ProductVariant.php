<?php

namespace App\Domain\Products\Models;

use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Support\ProductVariantStockMutator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

class ProductVariant extends Model
{
    protected $fillable = [
        'product_id',
        'sku',
        'name',
        'image_path',
        'image_mime',
        'attributes',
        'price',
        'minimum_selling_price',
        'cost_price',
        'is_available',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'image_path',
    ];

    protected function casts(): array
    {
        return [
            'attributes' => 'array',
            'price' => 'decimal:2',
            'minimum_selling_price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'stock_quantity' => 'integer',
            'is_available' => 'boolean',
        ];
    }

    /**
     * Negotiation floor (REQ-NEG Q3): configured minimum, else catalog selling price.
     */
    public function effectiveMinimumSellingPrice(): string
    {
        if ($this->minimum_selling_price !== null && $this->minimum_selling_price !== '') {
            return (string) $this->minimum_selling_price;
        }

        return (string) $this->price;
    }

    protected static function booted(): void
    {
        static::saving(function (ProductVariant $variant): void {
            if (! $variant->isDirty('stock_quantity')) {
                return;
            }

            if (ProductVariantStockMutator::isAllowed()) {
                return;
            }

            // Allow initial insert at the schema default (0) without inventory service.
            if (! $variant->exists && (int) $variant->stock_quantity === 0) {
                return;
            }

            throw new RuntimeException(
                'Stock quantity may only be changed through the inventory domain.'
            );
        });
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function stockMovements(): HasMany
    {
        return $this->hasMany(StockMovement::class);
    }
}

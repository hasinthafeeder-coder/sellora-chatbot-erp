<?php

namespace App\Http\Requests\Catalog;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Orders\Support\Money;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Product $product */
        $product = $this->route('product');

        return $this->user()?->can('update', $product) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('is_active')) {
            $this->merge([
                'is_active' => $this->boolean('is_active'),
            ]);
        }

        if ($this->input('category_id') === '') {
            $this->merge(['category_id' => null]);
        }

        $variants = $this->input('variants', []);

        if (is_array($variants)) {
            foreach ($variants as $index => $variant) {
                if (! is_array($variant)) {
                    continue;
                }

                if (array_key_exists('cost_price', $variant) && $variant['cost_price'] === '') {
                    $variants[$index]['cost_price'] = null;
                }

                if (array_key_exists('minimum_selling_price', $variant) && $variant['minimum_selling_price'] === '') {
                    $variants[$index]['minimum_selling_price'] = null;
                }

                if (array_key_exists('is_available', $variant)) {
                    $variants[$index]['is_available'] = filter_var(
                        $variant['is_available'],
                        FILTER_VALIDATE_BOOLEAN,
                        FILTER_NULL_ON_FAILURE
                    ) ?? false;
                }
            }

            $this->merge(['variants' => $variants]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $businessId = app(BusinessContext::class)->business()?->id;

        /** @var Product $product */
        $product = $this->route('product');

        return [
            'name' => ['required', 'string', 'max:255'],
            'sku' => [
                'required',
                'string',
                'max:255',
                Rule::unique('products', 'sku')
                    ->where(fn ($query) => $query->where('business_id', $businessId))
                    ->ignore($product->id),
            ],
            'description' => ['nullable', 'string'],
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('categories', 'id')->where(fn ($query) => $query->where('business_id', $businessId)),
            ],
            'is_active' => ['sometimes', 'boolean'],
            'variants' => ['sometimes', 'array'],
            'variants.*.id' => [
                'required',
                'integer',
                Rule::exists('product_variants', 'id')->where(fn ($query) => $query->where('product_id', $product->id)),
            ],
            'variants.*.name' => ['required', 'string', 'max:255'],
            'variants.*.sku' => ['required', 'string', 'max:255'],
            'variants.*.price' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            'variants.*.cost_price' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'variants.*.minimum_selling_price' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'variants.*.is_available' => ['sometimes', 'boolean'],
            'variants.*.stock_quantity' => ['prohibited'],
            'business_id' => ['prohibited'],
            'stock_quantity' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach ($this->input('variants', []) as $index => $variant) {
                if (! is_array($variant) || ! isset($variant['sku'], $variant['id'])) {
                    continue;
                }

                $minimum = $variant['minimum_selling_price'] ?? null;
                $price = $variant['price'] ?? null;

                if (is_numeric($minimum) && is_numeric($price) && Money::compare(Money::of($minimum), Money::of($price)) > 0) {
                    $validator->errors()->add(
                        "variants.{$index}.minimum_selling_price",
                        'Minimum selling price cannot be higher than the selling price.'
                    );
                }

                $exists = ProductVariant::query()
                    ->where('sku', $variant['sku'])
                    ->whereKeyNot((int) $variant['id'])
                    ->exists();

                if ($exists) {
                    $validator->errors()->add(
                        "variants.{$index}.sku",
                        'A variant with this SKU already exists.'
                    );
                }
            }
        });
    }
}

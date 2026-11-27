<?php

namespace App\Http\Requests\Catalog;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Products\Models\Product;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProductRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Product::class) ?? false;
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

        if ($this->input('cost_price') === '') {
            $this->merge(['cost_price' => null]);
        }

        if ($this->input('selling_price') === '') {
            $this->merge(['selling_price' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $businessId = app(BusinessContext::class)->business()?->id;

        return [
            'name' => ['required', 'string', 'max:255'],
            'sku' => [
                'required',
                'string',
                'max:255',
                Rule::unique('products', 'sku')->where(fn ($query) => $query->where('business_id', $businessId)),
            ],
            'description' => ['nullable', 'string'],
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('categories', 'id')->where(fn ($query) => $query->where('business_id', $businessId)),
            ],
            'is_active' => ['sometimes', 'boolean'],
            'variant_name' => ['nullable', 'string', 'max:255', 'required_with:selling_price'],
            'variant_sku' => [
                'nullable',
                'string',
                'max:255',
                'required_with:selling_price',
                Rule::unique('product_variants', 'sku'),
            ],
            'selling_price' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'cost_price' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'business_id' => ['prohibited'],
            'stock_quantity' => ['prohibited'],
        ];
    }
}

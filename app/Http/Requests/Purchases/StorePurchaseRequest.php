<?php

namespace App\Http\Requests\Purchases;

use App\Domain\Purchases\Models\Purchase;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StorePurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Purchase::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('supplier_id') === '') {
            $this->merge(['supplier_id' => null]);
        }

        if ($this->input('notes') === '') {
            $this->merge(['notes' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'supplier_id' => ['nullable', 'integer', Rule::exists('suppliers', 'id')],
            'notes' => ['nullable', 'string', 'max:2000'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_variant_id' => [
                'required',
                'integer',
                Rule::exists('product_variants', 'id'),
            ],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.unit_cost' => ['required', 'numeric', 'min:0', 'decimal:0,2'],
            // Server owns tenancy, status, and totals.
            'business_id' => ['prohibited'],
            'status' => ['prohibited'],
            'subtotal' => ['prohibited'],
            'total' => ['prohibited'],
            'currency' => ['prohibited'],
            'received_at' => ['prohibited'],
            'items.*.line_total' => ['prohibited'],
            'items.*.product_name' => ['prohibited'],
            'items.*.sku' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'items.required' => 'Add at least one product variant.',
            'items.min' => 'Add at least one product variant.',
            'items.*.unit_cost.required' => 'Each item requires a purchase cost.',
            'items.*.unit_cost.min' => 'Purchase cost cannot be negative.',
        ];
    }
}

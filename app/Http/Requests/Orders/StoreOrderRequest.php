<?php

namespace App\Http\Requests\Orders;

use App\Domain\Orders\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Order::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('idempotency_key') === '') {
            $this->merge(['idempotency_key' => null]);
        }

        if ($this->input('customer_id') === '') {
            $this->merge(['customer_id' => null]);
        }

        foreach (['customer_name', 'customer_phone', 'delivery_address', 'payment_method', 'delivery_fee_amount'] as $field) {
            if ($this->input($field) === '') {
                $this->merge([$field => null]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'items' => ['required', 'array', 'min:1'],
            'items.*.product_variant_id' => [
                'required',
                'integer',
                Rule::exists('product_variants', 'id'),
            ],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            // Ownership and active status are enforced in OrderService via BusinessContext.
            'customer_id' => ['nullable', 'integer', Rule::exists('customers', 'id')],
            'customer_name' => ['nullable', 'string', 'max:255'],
            'customer_phone' => ['nullable', 'string', 'max:255'],
            'delivery_address' => ['nullable', 'string'],
            'payment_method' => ['nullable', 'string', 'max:255'],
            'delivery_fee_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            // Idempotency is resolved in OrderService (return existing), not rejected here.
            'idempotency_key' => ['nullable', 'string', 'max:255'],
            // Server resolves commercial values; clients must not supply them.
            'business_id' => ['prohibited'],
            'subtotal' => ['prohibited'],
            'total' => ['prohibited'],
            'confirmed_at' => ['prohibited'],
            'confirmed_by_user_id' => ['prohibited'],
            'unit_price' => ['prohibited'],
            'line_total' => ['prohibited'],
            'items.*.unit_price' => ['prohibited'],
            'items.*.line_total' => ['prohibited'],
            'items.*.product_name' => ['prohibited'],
            'items.*.sku' => ['prohibited'],
            'status' => ['prohibited'],
            'currency' => ['prohibited'],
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
        ];
    }
}

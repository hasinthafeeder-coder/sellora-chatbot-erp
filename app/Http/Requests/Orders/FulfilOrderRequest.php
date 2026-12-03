<?php

namespace App\Http\Requests\Orders;

use App\Domain\Orders\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

class FulfilOrderRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            && ($this->user()?->can('fulfil', $order) ?? false);
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('idempotency_key') === '') {
            $this->merge(['idempotency_key' => null]);
        }

        // No-JS form posts every line with a default; zero/blank means "skip this line".
        $lines = $this->input('lines');

        if (is_array($lines)) {
            $filtered = [];

            foreach ($lines as $line) {
                $quantity = is_array($line) ? ($line['quantity'] ?? null) : null;

                if ($quantity === null || $quantity === '' || $quantity === '0' || $quantity === 0) {
                    continue;
                }

                $filtered[] = $line;
            }

            $this->merge(['lines' => $filtered]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.order_item_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'idempotency_key' => ['nullable', 'string', 'max:200'],
            'business_id' => ['prohibited'],
            'order_id' => ['prohibited'],
            'status' => ['prohibited'],
            'lines.*.product_variant_id' => ['prohibited'],
            'lines.*.stock_movement_id' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.required' => 'Enter a quantity to fulfil for at least one line.',
            'lines.min' => 'Enter a quantity to fulfil for at least one line.',
        ];
    }
}

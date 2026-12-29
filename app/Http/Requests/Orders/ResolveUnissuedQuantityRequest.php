<?php

namespace App\Http\Requests\Orders;

use App\Domain\Delivery\Services\OrderQuantityResolutionService;
use App\Domain\Orders\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

class ResolveUnissuedQuantityRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            && ($this->user()?->can('resolveQuantity', $order) ?? false);
    }

    protected function prepareForValidation(): void
    {
        foreach (['idempotency_key', 'reason', 'notes'] as $field) {
            if ($this->input($field) === '') {
                $this->merge([$field => null]);
            }
        }

        $lines = $this->input('lines');

        if (is_array($lines)) {
            $this->merge(['lines' => array_values(array_filter(
                $lines,
                fn ($line): bool => ! in_array(is_array($line) ? ($line['quantity'] ?? null) : null, [null, '', '0', 0], true),
            ))]);
        }
    }

    /**
     * Amount, payment, stock and order-state changes cannot be represented by a
     * resolution and are rejected rather than ignored.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.order_item_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:200'],
            'business_id' => ['prohibited'],
            'order_id' => ['prohibited'],
            'resolved_by_user_id' => ['prohibited'],
        ];

        foreach (OrderQuantityResolutionService::UNSUPPORTED_KEYS as $key) {
            $rules[$key] = ['prohibited'];
        }

        return $rules;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        $messages = [
            'lines.required' => 'Enter a quantity to resolve for at least one line.',
            'lines.min' => 'Enter a quantity to resolve for at least one line.',
            'reason.required' => 'Enter a reason for resolving the unissued quantity.',
        ];

        foreach (OrderQuantityResolutionService::UNSUPPORTED_KEYS as $key) {
            $messages[$key.'.prohibited'] = 'Resolving unissued quantity cannot change amounts, payment, stock or order status; Sellora has no approved way to record that adjustment.';
        }

        return $messages;
    }
}

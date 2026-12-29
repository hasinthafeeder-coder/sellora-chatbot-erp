<?php

namespace App\Http\Requests\Orders;

use App\Domain\Orders\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

class RedeliverOutcomeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            && ($this->user()?->can('correctDelivery', $order) ?? false);
    }

    protected function prepareForValidation(): void
    {
        foreach (['idempotency_key', 'occurred_at', 'reason', 'notes'] as $field) {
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
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.order_item_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'occurred_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'reason' => ['required', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:200'],
            'business_id' => ['prohibited'],
            'order_id' => ['prohibited'],
            'outcome' => ['prohibited'],
            'source' => ['prohibited'],
            'recorded_by_user_id' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'lines.required' => 'Enter a re-delivered quantity for at least one line.',
            'lines.min' => 'Enter a re-delivered quantity for at least one line.',
            'reason.required' => 'Enter a reason for the re-delivery.',
            'occurred_at.date_format' => 'Enter a valid delivery date and time.',
        ];
    }
}

<?php

namespace App\Http\Requests\Orders;

use App\Domain\Delivery\Services\OrderReturnReceiptService;
use App\Domain\Orders\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

class RecordReturnReceiptRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            && ($this->user()?->can('receiveReturn', $order) ?? false);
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
                fn ($line): bool => ! in_array(is_array($line) ? ($line['received_quantity'] ?? null) : null, [null, '', '0', 0], true),
            ))]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $rules = [
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.order_item_id' => ['required', 'integer', 'min:1'],
            'lines.*.received_quantity' => ['required', 'integer', 'min:1'],
            'lines.*.sellable_quantity' => ['required', 'integer', 'min:0'],
            'occurred_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'reason' => ['required', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:200'],
            'business_id' => ['prohibited'],
            'order_id' => ['prohibited'],
            'recorded_by_user_id' => ['prohibited'],
        ];

        foreach (OrderReturnReceiptService::UNSUPPORTED_KEYS as $key) {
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
            'lines.required' => 'Enter a received quantity for at least one line.',
            'lines.min' => 'Enter a received quantity for at least one line.',
            'reason.required' => 'Enter a reason for the return receipt.',
            'occurred_at.date_format' => 'Enter a valid return receipt date and time.',
        ];

        foreach (OrderReturnReceiptService::UNSUPPORTED_KEYS as $key) {
            $messages[$key.'.prohibited'] = 'A return receipt cannot change amounts, payment, refunds or order status.';
        }

        return $messages;
    }
}

<?php

namespace App\Http\Requests\Orders;

use App\Domain\Delivery\Enums\DeliveryOutcome;
use App\Domain\Orders\Models\Order;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class RecordDeliveryRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            && ($this->user()?->can('recordDelivery', $order) ?? false);
    }

    protected function prepareForValidation(): void
    {
        foreach (['idempotency_key', 'occurred_at', 'reason', 'notes'] as $field) {
            if ($this->input($field) === '') {
                $this->merge([$field => null]);
            }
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
            'outcome' => ['required', Rule::in([DeliveryOutcome::Delivered->value, DeliveryOutcome::Failed->value])],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.order_item_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1'],
            'occurred_at' => ['nullable', 'date_format:Y-m-d\TH:i'],
            'reason' => ['nullable', 'required_if:outcome,'.DeliveryOutcome::Failed->value, 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:200'],
            'business_id' => ['prohibited'],
            'order_id' => ['prohibited'],
            'status' => ['prohibited'],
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
            'lines.required' => 'Enter a delivery quantity for at least one line.',
            'lines.min' => 'Enter a delivery quantity for at least one line.',
            'reason.required_if' => 'Enter a reason for the failed delivery.',
            'occurred_at.date_format' => 'Enter a valid delivery date and time.',
        ];
    }
}

<?php

namespace App\Http\Requests\Orders;

use App\Domain\Orders\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

class VoidDeliveryOutcomeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            && ($this->user()?->can('correctDelivery', $order) ?? false);
    }

    protected function prepareForValidation(): void
    {
        foreach (['idempotency_key', 'reason', 'notes'] as $field) {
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
            'reason' => ['required', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:500'],
            'idempotency_key' => ['nullable', 'string', 'max:200'],
            'business_id' => ['prohibited'],
            'order_id' => ['prohibited'],
            'outcome' => ['prohibited'],
            'lines' => ['prohibited'],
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
            'reason.required' => 'Enter a reason for the correction.',
        ];
    }
}

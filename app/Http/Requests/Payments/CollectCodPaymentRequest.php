<?php

namespace App\Http\Requests\Payments;

use App\Domain\Orders\Models\Order;
use Illuminate\Foundation\Http\FormRequest;

class CollectCodPaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $order = $this->route('order');

        return $order instanceof Order
            && ($this->user()?->can('recordPayment', $order) ?? false);
    }

    protected function prepareForValidation(): void
    {
        foreach (['reference', 'idempotency_key'] as $field) {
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
            'amount' => ['required', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'reference' => ['nullable', 'string', 'max:120'],
            'idempotency_key' => ['nullable', 'string', 'max:200'],
            'business_id' => ['prohibited'],
            'order_id' => ['prohibited'],
            'status' => ['prohibited'],
            'method' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.regex' => 'Enter a valid amount with at most two decimal places.',
        ];
    }
}

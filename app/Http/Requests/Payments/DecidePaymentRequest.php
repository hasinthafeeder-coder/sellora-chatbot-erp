<?php

namespace App\Http\Requests\Payments;

use App\Domain\Payments\Models\OrderPayment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class DecidePaymentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $payment = $this->route('payment');

        if (! $payment instanceof OrderPayment) {
            return false;
        }

        $order = $payment->order;

        return $order !== null
            && ($this->user()?->can('reviewPayment', $order) ?? false);
    }

    protected function prepareForValidation(): void
    {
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
            'decision' => ['required', Rule::in(['paid', 'rejected', 'insufficient'])],
            'notes' => ['nullable', 'string', 'max:2000'],
            'business_id' => ['prohibited'],
            'order_id' => ['prohibited'],
            'amount' => ['prohibited'],
        ];
    }
}

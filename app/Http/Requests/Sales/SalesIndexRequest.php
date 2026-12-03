<?php

namespace App\Http\Requests\Sales;

use App\Domain\Payments\Enums\OrderPaymentState;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Query-string filters only. Authorization is handled by OrderPolicy@viewAny in the controller.
 */
class SalesIndexRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'payment_status' => ['nullable', 'string', Rule::in(OrderPaymentState::values())],
        ];
    }

    /**
     * @return array{from: ?string, to: ?string, payment_status: ?string}
     */
    public function filters(): array
    {
        $validated = $this->validated();

        return [
            'from' => $validated['from'] ?? null,
            'to' => $validated['to'] ?? null,
            'payment_status' => $validated['payment_status'] ?? null,
        ];
    }
}

<?php

namespace App\Http\Requests\Inventory;

use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Models\StockMovement;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreStockMovementRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', StockMovement::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->input('idempotency_key') === '') {
            $this->merge(['idempotency_key' => null]);
        }

        if ($this->input('reason') === '') {
            $this->merge(['reason' => null]);
        }

        if ($this->input('reference') === '') {
            $this->merge(['reference' => null]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $type = (string) $this->input('movement_type');

        return [
            'movement_type' => ['required', 'string', Rule::in(StockMovementType::values())],
            'quantity' => [
                Rule::requiredIf(in_array($type, [
                    StockMovementType::OpeningBalance->value,
                    StockMovementType::Receipt->value,
                    StockMovementType::Issue->value,
                ], true)),
                'nullable',
                'integer',
                'min:1',
            ],
            'quantity_delta' => [
                Rule::requiredIf($type === StockMovementType::Adjustment->value),
                'nullable',
                'integer',
                'not_in:0',
            ],
            'reason' => [
                Rule::requiredIf($type === StockMovementType::Adjustment->value),
                'nullable',
                'string',
                'max:1000',
            ],
            'reference' => ['nullable', 'string', 'max:255'],
            'idempotency_key' => ['nullable', 'string', 'max:255'],
            'resulting_quantity' => ['prohibited'],
            'business_id' => ['prohibited'],
            'product_variant_id' => ['prohibited'],
            'stock_quantity' => ['prohibited'],
        ];
    }
}

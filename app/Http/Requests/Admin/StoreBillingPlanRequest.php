<?php

namespace App\Http\Requests\Admin;

use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Billing\Enums\BillingUnit;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreBillingPlanRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->isPlatformAdmin() === true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['nullable', 'string', 'max:64', 'regex:/^[a-z0-9_\-]+$/'],
            'name' => ['required', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'billing_period_kind' => ['required', Rule::enum(BillingPeriodKind::class)],
            'billing_unit' => ['required', Rule::enum(BillingUnit::class)],
            'included_units' => ['required', 'integer', 'min:0'],
            'extra_unit_rate' => ['required', 'numeric', 'min:0', 'regex:/^\d+(\.\d{1,2})?$/'],
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z]{3}$/'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function planPayload(): array
    {
        return [
            'code' => $this->input('code'),
            'name' => $this->input('name'),
            'is_active' => $this->boolean('is_active', true),
            'billing_period_kind' => $this->input('billing_period_kind'),
            'billing_unit' => $this->input('billing_unit'),
            'included_units' => (int) $this->input('included_units'),
            'extra_unit_rate' => $this->input('extra_unit_rate'),
            'currency' => strtoupper((string) $this->input('currency')),
        ];
    }
}

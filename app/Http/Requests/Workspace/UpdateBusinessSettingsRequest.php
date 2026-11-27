<?php

namespace App\Http\Requests\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use Illuminate\Foundation\Http\FormRequest;

class UpdateBusinessSettingsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $business = app(BusinessContext::class)->business();

        if ($business === null || $this->user() === null) {
            return false;
        }

        return $this->user()->can('update', $business);
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('name')) {
            $this->merge([
                'name' => trim((string) $this->input('name')),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['prohibited'],
            'currency' => ['prohibited'],
            'timezone' => ['prohibited'],
            'is_active' => ['prohibited'],
            'role' => ['prohibited'],
            'is_platform_admin' => ['prohibited'],
            'business_id' => ['prohibited'],
            'membership_id' => ['prohibited'],
        ];
    }
}

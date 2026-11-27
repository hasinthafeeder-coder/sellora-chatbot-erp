<?php

namespace App\Http\Requests\Catalog;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Products\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Category::class) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('is_active')) {
            $this->merge([
                'is_active' => $this->boolean('is_active'),
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $businessId = app(BusinessContext::class)->business()?->id;

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('categories', 'name')->where(fn ($query) => $query->where('business_id', $businessId)),
            ],
            'is_active' => ['sometimes', 'boolean'],
            'business_id' => ['prohibited'],
        ];
    }
}

<?php

namespace App\Http\Requests\Catalog;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Products\Models\Category;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Category $category */
        $category = $this->route('category');

        return $this->user()?->can('update', $category) ?? false;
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

        /** @var Category $category */
        $category = $this->route('category');

        return [
            'name' => [
                'required',
                'string',
                'max:255',
                Rule::unique('categories', 'name')
                    ->where(fn ($query) => $query->where('business_id', $businessId))
                    ->ignore($category->id),
            ],
            'is_active' => ['sometimes', 'boolean'],
            'business_id' => ['prohibited'],
        ];
    }
}

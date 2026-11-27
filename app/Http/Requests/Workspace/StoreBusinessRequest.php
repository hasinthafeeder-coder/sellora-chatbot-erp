<?php

namespace App\Http\Requests\Workspace;

use App\Domain\Businesses\Models\Business;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Validator;

class StoreBusinessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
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
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $name = trim((string) $this->input('name', ''));
            $slug = Str::slug($name);

            if ($slug === '') {
                $validator->errors()->add(
                    'name',
                    'A business URL slug could not be derived from this name.',
                );

                return;
            }

            if (Business::query()->where('slug', $slug)->exists()) {
                $validator->errors()->add(
                    'name',
                    'A business with a similar name already exists. Choose a different name.',
                );
            }
        });
    }
}

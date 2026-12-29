<?php

namespace App\Http\Requests\Admin;

use App\Domain\Businesses\Enums\BusinessModule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateBusinessModulesRequest extends FormRequest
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
        $rules = [
            'modules' => ['required', 'array:'.implode(',', BusinessModule::values())],
        ];

        foreach (BusinessModule::values() as $module) {
            $rules['modules.'.$module] = ['required', 'boolean'];
        }

        return $rules;
    }

    /**
     * @return array<string, bool>
     */
    public function desiredModules(): array
    {
        return collect($this->validated('modules'))
            ->map(fn ($enabled): bool => filter_var($enabled, FILTER_VALIDATE_BOOLEAN))
            ->all();
    }
}

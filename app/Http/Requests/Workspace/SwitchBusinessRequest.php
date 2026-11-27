<?php

namespace App\Http\Requests\Workspace;

use Illuminate\Foundation\Http\FormRequest;

class SwitchBusinessRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        // Existence and membership are verified in the domain via BusinessContext::activate().
        // Do not use exists:businesses here — that would distinguish unknown IDs from unauthorized ones.
        return [
            'business_id' => ['required', 'integer'],
        ];
    }
}

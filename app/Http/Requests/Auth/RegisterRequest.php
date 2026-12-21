<?php

namespace App\Http\Requests\Auth;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegisterRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'confirmed', Password::defaults()],
            // Client must never self-elevate.
            'is_platform_admin' => ['prohibited'],
            'role' => ['prohibited'],
            'business_id' => ['prohibited'],
            // Intent is a session hint only — prices/entitlements are never accepted from the client.
            'intent' => ['sometimes', 'nullable', 'string', 'in:subscribe,top_up'],
        ];
    }
}

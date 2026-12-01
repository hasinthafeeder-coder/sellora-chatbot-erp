<?php

namespace App\Http\Requests\Chatbot;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Tenant-submitted WhatsApp Cloud API credentials for manual connection.
 *
 * Never accepts Meta App Secret. Tokens are validated then encrypted server-side.
 */
class ConnectWhatsAppManualRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'waba_id' => is_string($this->input('waba_id'))
                ? trim($this->input('waba_id'))
                : $this->input('waba_id'),
            'phone_number_id' => is_string($this->input('phone_number_id'))
                ? trim($this->input('phone_number_id'))
                : $this->input('phone_number_id'),
            'access_token' => is_string($this->input('access_token'))
                ? trim($this->input('access_token'))
                : $this->input('access_token'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'waba_id' => ['required', 'string', 'max:64', 'regex:/^\d+$/'],
            'phone_number_id' => ['required', 'string', 'max:64', 'regex:/^\d+$/'],
            'access_token' => ['required', 'string', 'min:20', 'max:4096'],
            // Meta Business ID is not required by Sellora messaging; reject if invented by clients.
            'meta_business_id' => ['prohibited'],
            'business_id' => ['prohibited'],
            'app_secret' => ['prohibited'],
            'meta_app_secret' => ['prohibited'],
            'client_secret' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'waba_id.required' => 'Enter your WhatsApp Business Account ID (WABA ID).',
            'waba_id.regex' => 'WABA ID must be a numeric Meta identifier.',
            'phone_number_id.required' => 'Enter your WhatsApp Phone Number ID.',
            'phone_number_id.regex' => 'Phone Number ID must be a numeric Meta identifier.',
            'access_token.required' => 'Enter a WhatsApp Cloud API access token.',
            'access_token.min' => 'Access token looks too short. Paste the full token from Meta.',
            'app_secret.prohibited' => 'Do not submit Meta App Secret. That value stays on the Sellora server only.',
            'meta_app_secret.prohibited' => 'Do not submit Meta App Secret. That value stays on the Sellora server only.',
            'client_secret.prohibited' => 'Do not submit Meta App Secret. That value stays on the Sellora server only.',
            'meta_business_id.prohibited' => 'Meta Business ID is not required for this connection.',
            'business_id.prohibited' => 'Business context is resolved from your active membership, not from this form.',
        ];
    }

    /**
     * @return array{waba_id: string, phone_number_id: string, access_token: string}
     */
    public function connectionAttributes(): array
    {
        return [
            'waba_id' => (string) $this->validated('waba_id'),
            'phone_number_id' => (string) $this->validated('phone_number_id'),
            'access_token' => (string) $this->validated('access_token'),
        ];
    }
}

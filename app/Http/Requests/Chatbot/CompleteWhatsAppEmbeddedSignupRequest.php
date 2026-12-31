<?php

namespace App\Http\Requests\Chatbot;

use App\Domain\Chatbot\Services\WhatsAppEmbeddedSignupService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Browser payload from WhatsApp Embedded Signup session logging + FB.login.
 *
 * Client-supplied business IDs are never authorization. The code is exchanged
 * server-side and is never stored or returned.
 */
class CompleteWhatsAppEmbeddedSignupRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'code' => is_string($this->input('code')) ? trim($this->input('code')) : $this->input('code'),
            'waba_id' => is_string($this->input('waba_id')) ? trim($this->input('waba_id')) : $this->input('waba_id'),
            'phone_number_id' => is_string($this->input('phone_number_id'))
                ? trim($this->input('phone_number_id'))
                : $this->input('phone_number_id'),
            'event' => is_string($this->input('event')) ? trim($this->input('event')) : $this->input('event'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'min:10', 'max:2048'],
            'waba_id' => ['required', 'string', 'max:64', 'regex:/^\d+$/'],
            'phone_number_id' => ['required', 'string', 'max:64', 'regex:/^\d+$/'],
            'event' => ['required', 'string', Rule::in([
                WhatsAppEmbeddedSignupService::EVENT_FINISH,
                WhatsAppEmbeddedSignupService::EVENT_COEXISTENCE,
            ])],
            'business_id' => ['prohibited'],
            'access_token' => ['prohibited'],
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
            'code.required' => 'Embedded Signup did not return an authorization code. Finish the Meta flow and try again.',
            'waba_id.required' => 'Embedded Signup did not return a WhatsApp Business Account ID.',
            'phone_number_id.required' => 'Embedded Signup did not return a Phone Number ID.',
            'event.in' => 'Embedded Signup did not finish successfully.',
            'business_id.prohibited' => 'Business context is resolved from your active membership, not from this form.',
            'access_token.prohibited' => 'Do not submit an access token. Sellora exchanges the Embedded Signup code on the server.',
            'app_secret.prohibited' => 'Do not submit Meta App Secret. That value stays on the Sellora server only.',
            'meta_app_secret.prohibited' => 'Do not submit Meta App Secret. That value stays on the Sellora server only.',
            'client_secret.prohibited' => 'Do not submit Meta App Secret. That value stays on the Sellora server only.',
        ];
    }

    /**
     * @return array{code: string, waba_id: string, phone_number_id: string, event: string}
     */
    public function signupAttributes(): array
    {
        return [
            'code' => (string) $this->validated('code'),
            'waba_id' => (string) $this->validated('waba_id'),
            'phone_number_id' => (string) $this->validated('phone_number_id'),
            'event' => (string) $this->validated('event'),
        ];
    }
}

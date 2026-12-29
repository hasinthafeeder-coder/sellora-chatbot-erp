<?php

namespace App\Http\Requests\Billing;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Customer details PayHere requires on the checkout form. They are forwarded
 * to PayHere only and are not stored by Sellora.
 */
class StartPayHereSubscriptionRequest extends FormRequest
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
            'first_name' => ['required', 'string', 'max:50'],
            'last_name' => ['required', 'string', 'max:50'],
            'phone' => ['required', 'string', 'max:20', 'regex:/^[0-9+()\-\s]{7,20}$/'],
            'address' => ['required', 'string', 'max:100'],
            'city' => ['required', 'string', 'max:50'],
            'accept_recurring_terms' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'phone.regex' => 'Enter a valid phone number.',
            'accept_recurring_terms.accepted' => 'Confirm that you authorize monthly automatic charges until you cancel.',
        ];
    }
}

<?php

namespace App\Http\Requests\Admin;

use App\Domain\Billing\Services\AdminCreditTopUpService;
use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

class StoreCreditTopUpRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->isPlatformAdmin();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'amount' => ['required', 'string', 'regex:/^\d{1,6}(\.\d{1,2})?$/', 'numeric', 'gt:0', 'max:'.(int) AdminCreditTopUpService::MAX_AMOUNT],
            'payment_reference' => ['required', 'string', 'max:191'],
            'note' => ['nullable', 'string', 'max:255'],
            'payment_verified' => ['accepted'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'amount.regex' => 'Enter the amount in LKR with at most 2 decimals, without commas.',
            'payment_verified.accepted' => 'Confirm that you checked the payment before adding credits.',
        ];
    }
}

<?php

namespace App\Http\Requests\Billing;

use App\Domain\Billing\Services\SubscriptionPlanCatalog;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Public plan enquiry. Only identity/contact fields and a plan code are accepted;
 * price, allowance and status always come from the server.
 */
class StoreSubscriptionEnquiryRequest extends FormRequest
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
        $planCodes = array_column(app(SubscriptionPlanCatalog::class)->offeredPlans(), 'plan_code');

        return [
            'plan_code' => ['required', 'string', 'max:64', Rule::in($planCodes)],
            'full_name' => ['required', 'string', 'min:2', 'max:120'],
            'business_name' => ['required', 'string', 'min:2', 'max:160'],
            'email' => ['required', 'string', 'email', 'max:191'],
            'contact_number' => ['required', 'string', 'max:40', 'regex:/^\+?[0-9 ()\-]{7,40}$/'],
            'estimated_requirements' => ['nullable', 'string', 'max:2000'],
            'message' => ['nullable', 'string', 'max:2000'],
            // Honeypot: real users never see or fill this field.
            'website' => ['prohibited'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'plan_code.in' => 'The selected plan is not available.',
            'contact_number.regex' => 'Enter a valid WhatsApp or contact number (digits, spaces, +, brackets or dashes).',
            'website.prohibited' => 'Your enquiry could not be submitted.',
        ];
    }
}

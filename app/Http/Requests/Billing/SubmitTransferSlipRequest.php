<?php

namespace App\Http\Requests\Billing;

use App\Domain\Users\Enums\BusinessPermission;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Bank slip for the billing owner's open payment request. The request, business and
 * amount are resolved on the server and never read from the form.
 */
class SubmitTransferSlipRequest extends FormRequest
{
    public const MAX_KILOBYTES = 5120;

    public function authorize(): bool
    {
        return $this->user()?->can(BusinessPermission::BillingManage->value) ?? false;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'slip' => [
                'required',
                'file',
                'mimes:jpg,jpeg,png,pdf',
                'mimetypes:image/jpeg,image/png,application/pdf',
                'max:'.self::MAX_KILOBYTES,
            ],
            'customer_reference' => ['nullable', 'string', 'max:120'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'slip.required' => 'Choose your bank slip to upload.',
            'slip.mimes' => 'The slip must be a JPG, PNG or PDF file.',
            'slip.mimetypes' => 'The slip must be a JPG, PNG or PDF file.',
            'slip.max' => 'The slip must be 5 MB or smaller.',
        ];
    }
}

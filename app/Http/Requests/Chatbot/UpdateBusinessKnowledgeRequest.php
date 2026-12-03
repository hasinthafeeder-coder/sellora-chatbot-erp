<?php

namespace App\Http\Requests\Chatbot;

use App\Domain\Chatbot\Services\BusinessKnowledgeService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateBusinessKnowledgeRequest extends FormRequest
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
            'description' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_DESCRIPTION],
            'opening_hours' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_OPENING_HOURS],
            'delivery_areas' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_DELIVERY_AREAS],
            'delivery_fees_rules' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_DELIVERY_FEES_RULES],
            'delivery_fee_amount' => ['nullable', 'numeric', 'min:0', 'decimal:0,2'],
            'cod_available' => ['nullable', 'in:unknown,1,0'],
            'return_exchange_policy' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_RETURN_POLICY],
            'assistant_instructions' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_ASSISTANT_INSTRUCTIONS],
            'bank_name' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_BANK_NAME],
            'account_name' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_ACCOUNT_NAME],
            'account_number' => [
                'nullable',
                'string',
                'max:'.BusinessKnowledgeService::MAX_ACCOUNT_NUMBER,
                'regex:'.BusinessKnowledgeService::ACCOUNT_NUMBER_PATTERN,
            ],
            'branch' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_BANK_BRANCH],
            'bank_transfer_instructions' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_BANK_TRANSFER_INSTRUCTIONS],
            'faqs' => ['nullable', 'array', 'max:'.BusinessKnowledgeService::MAX_FAQ_ITEMS],
            'faqs.*.question' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_FAQ_QUESTION],
            'faqs.*.answer' => ['nullable', 'string', 'max:'.BusinessKnowledgeService::MAX_FAQ_ANSWER],
            'business_id' => ['prohibited'],
            'role' => ['prohibited'],
            'is_platform_admin' => ['prohibited'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            $faqs = $this->input('faqs', []);
            if (! is_array($faqs)) {
                return;
            }

            foreach ($faqs as $index => $faq) {
                if (! is_array($faq)) {
                    continue;
                }
                $question = trim((string) ($faq['question'] ?? ''));
                $answer = trim((string) ($faq['answer'] ?? ''));
                if (($question === '') xor ($answer === '')) {
                    $validator->errors()->add(
                        "faqs.{$index}.question",
                        'Each FAQ must include both a question and an answer.'
                    );
                }
            }
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function knowledgeAttributes(): array
    {
        $cod = $this->input('cod_available');

        return [
            'description' => $this->input('description'),
            'opening_hours' => $this->input('opening_hours'),
            'delivery_areas' => $this->input('delivery_areas'),
            'delivery_fees_rules' => $this->input('delivery_fees_rules'),
            'delivery_fee_amount' => $this->input('delivery_fee_amount'),
            'cod_available' => $cod === 'unknown' || $cod === null || $cod === '' ? null : $cod,
            'return_exchange_policy' => $this->input('return_exchange_policy'),
            'assistant_instructions' => $this->input('assistant_instructions'),
            'bank_name' => $this->input('bank_name'),
            'account_name' => $this->input('account_name'),
            'account_number' => $this->input('account_number'),
            'branch' => $this->input('branch'),
            'bank_transfer_instructions' => $this->input('bank_transfer_instructions'),
            'faqs' => $this->input('faqs', []),
        ];
    }
}

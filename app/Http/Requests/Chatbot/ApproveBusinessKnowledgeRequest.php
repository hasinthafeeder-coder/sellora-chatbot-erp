<?php

namespace App\Http\Requests\Chatbot;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Explicit member approval of business knowledge.
 *
 * Business identity and approver identity come only from BusinessContext and
 * the authenticated session user — never from the request body.
 */
class ApproveBusinessKnowledgeRequest extends FormRequest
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
            'business_id' => ['prohibited'],
            'knowledge_approved_by_user_id' => ['prohibited'],
            'approved_by_user_id' => ['prohibited'],
            'role' => ['prohibited'],
            'is_platform_admin' => ['prohibited'],
        ];
    }
}

<?php

namespace App\Http\Requests\Chat;

use App\Domain\Conversations\Models\Conversation;
use Illuminate\Foundation\Http\FormRequest;

class StoreConversationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Conversation::class) ?? false;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'language' => ['sometimes', 'nullable', 'string', 'max:16'],
            // Client-supplied business_id must never override BusinessContext.
            'business_id' => ['prohibited'],
        ];
    }
}

<?php

namespace App\Http\Requests\Chat;

use App\Domain\Conversations\Models\Conversation;
use Illuminate\Foundation\Http\FormRequest;

class StoreChatMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        $conversation = $this->route('conversation');

        if (! $conversation instanceof Conversation) {
            return false;
        }

        return $this->user()?->can('reply', $conversation) ?? false;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->message)) {
            $this->merge([
                'message' => trim($this->message),
            ]);
        }
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'message' => ['required', 'string', 'max:4000'],
            // Client-supplied business_id must never override BusinessContext.
            'business_id' => ['prohibited'],
        ];
    }
}

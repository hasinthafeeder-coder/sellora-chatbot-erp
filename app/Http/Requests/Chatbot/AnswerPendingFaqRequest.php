<?php

namespace App\Http\Requests\Chatbot;

use App\Domain\Chatbot\Services\FaqLearningService;
use Illuminate\Foundation\Http\FormRequest;

class AnswerPendingFaqRequest extends FormRequest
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
            'canonical_question' => ['nullable', 'string', 'max:'.FaqLearningService::MAX_QUESTION],
            'answer' => ['required', 'string', 'max:'.FaqLearningService::MAX_ANSWER],
            'alternative_phrasings' => ['nullable', 'array', 'max:'.FaqLearningService::MAX_ALTERNATIVES],
            'alternative_phrasings.*' => ['nullable', 'string', 'max:'.FaqLearningService::MAX_QUESTION],
            'action' => ['required', 'in:draft,activate'],
        ];
    }

    /**
     * @return array{canonical_question?: string, answer: string, alternative_phrasings: list<string>|null}
     */
    public function faqAttributes(): array
    {
        $alts = $this->input('alternative_phrasings');
        $normalizedAlts = null;
        if (is_array($alts)) {
            $normalizedAlts = array_values(array_filter(array_map(
                static fn ($v) => is_string($v) || is_numeric($v) ? trim((string) $v) : '',
                $alts
            )));
            $normalizedAlts = $normalizedAlts === [] ? null : $normalizedAlts;
        }

        $attrs = [
            'answer' => trim((string) $this->input('answer')),
            'alternative_phrasings' => $normalizedAlts,
        ];

        $question = trim((string) $this->input('canonical_question', ''));
        if ($question !== '') {
            $attrs['canonical_question'] = $question;
        }

        return $attrs;
    }
}

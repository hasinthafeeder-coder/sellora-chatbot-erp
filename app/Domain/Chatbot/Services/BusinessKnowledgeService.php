<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Orders\Support\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Tenant-scoped business knowledge CRUD.
 *
 * Tenant-supplied text/FAQ content is treated as untrusted data for the AI layer.
 */
class BusinessKnowledgeService
{
    public const MAX_DESCRIPTION = 4000;

    public const MAX_OPENING_HOURS = 2000;

    public const MAX_DELIVERY_AREAS = 2000;

    public const MAX_DELIVERY_FEES_RULES = 2000;

    public const MAX_RETURN_POLICY = 4000;

    public const MAX_ASSISTANT_INSTRUCTIONS = 4000;

    public const MAX_FAQ_ITEMS = 20;

    public const MAX_FAQ_QUESTION = 500;

    public const MAX_FAQ_ANSWER = 2000;

    public function findForBusiness(Business $business): ?BusinessKnowledge
    {
        return BusinessKnowledge::query()
            ->where('business_id', $business->id)
            ->first();
    }

    /**
     * @param  array{
     *     description?: ?string,
     *     opening_hours?: ?string,
     *     delivery_areas?: ?string,
     *     delivery_fees_rules?: ?string,
     *     delivery_fee_amount?: mixed,
     *     cod_available?: bool|string|null,
     *     return_exchange_policy?: ?string,
     *     faqs?: list<array{question?: mixed, answer?: mixed}>|null,
     *     assistant_instructions?: ?string,
     * }  $attributes
     */
    public function upsert(Business $business, array $attributes): BusinessKnowledge
    {
        $normalized = $this->normalize($attributes);

        return DB::transaction(function () use ($business, $normalized): BusinessKnowledge {
            $knowledge = BusinessKnowledge::query()
                ->where('business_id', $business->id)
                ->lockForUpdate()
                ->first();

            if ($knowledge === null) {
                $knowledge = new BusinessKnowledge([
                    'business_id' => $business->id,
                ]);
            }

            $knowledge->fill($normalized);
            $knowledge->save();

            return $knowledge->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalize(array $attributes): array
    {
        return [
            'description' => $this->nullableText($attributes['description'] ?? null, self::MAX_DESCRIPTION, 'Description'),
            'opening_hours' => $this->nullableText($attributes['opening_hours'] ?? null, self::MAX_OPENING_HOURS, 'Opening hours'),
            'delivery_areas' => $this->nullableText($attributes['delivery_areas'] ?? null, self::MAX_DELIVERY_AREAS, 'Delivery areas'),
            'delivery_fees_rules' => $this->nullableText($attributes['delivery_fees_rules'] ?? null, self::MAX_DELIVERY_FEES_RULES, 'Delivery fees and rules'),
            'delivery_fee_amount' => $this->normalizeOptionalMoney($attributes['delivery_fee_amount'] ?? null),
            'cod_available' => $this->normalizeOptionalBool($attributes['cod_available'] ?? null),
            'return_exchange_policy' => $this->nullableText($attributes['return_exchange_policy'] ?? null, self::MAX_RETURN_POLICY, 'Return/exchange policy'),
            'faqs' => $this->normalizeFaqs($attributes['faqs'] ?? null),
            'assistant_instructions' => $this->nullableText($attributes['assistant_instructions'] ?? null, self::MAX_ASSISTANT_INSTRUCTIONS, 'Assistant instructions'),
        ];
    }

    private function nullableText(mixed $value, int $max, string $label): ?string
    {
        if ($value === null) {
            return null;
        }

        if (! is_string($value) && ! is_numeric($value)) {
            throw new InvalidArgumentException("{$label} must be text.");
        }

        $text = trim((string) $value);

        if ($text === '') {
            return null;
        }

        if (mb_strlen($text) > $max) {
            throw new InvalidArgumentException("{$label} must be at most {$max} characters.");
        }

        return $text;
    }

    private function normalizeOptionalMoney(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        return Money::of($value, 'Delivery fee amount');
    }

    private function normalizeOptionalBool(mixed $value): ?bool
    {
        if ($value === null || $value === '') {
            return null;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            $normalized = strtolower(trim($value));

            return match ($normalized) {
                '1', 'true', 'yes', 'on' => true,
                '0', 'false', 'no', 'off' => false,
                'unknown', 'null' => null,
                default => throw new InvalidArgumentException('COD availability must be yes, no, or unknown.'),
            };
        }

        if (is_int($value)) {
            return $value === 1 ? true : ($value === 0 ? false : null);
        }

        throw new InvalidArgumentException('COD availability must be yes, no, or unknown.');
    }

    /**
     * @return list<array{question: string, answer: string}>|null
     */
    private function normalizeFaqs(mixed $faqs): ?array
    {
        if ($faqs === null || $faqs === '') {
            return null;
        }

        if (! is_array($faqs)) {
            throw new InvalidArgumentException('FAQs must be a list of question/answer pairs.');
        }

        $normalized = [];

        foreach ($faqs as $index => $item) {
            if (! is_array($item)) {
                throw new InvalidArgumentException('Each FAQ entry must be an object with question and answer.');
            }

            $question = trim((string) ($item['question'] ?? ''));
            $answer = trim((string) ($item['answer'] ?? ''));

            if ($question === '' && $answer === '') {
                continue;
            }

            if ($question === '' || $answer === '') {
                throw new InvalidArgumentException('Each FAQ must include both a question and an answer.');
            }

            if (mb_strlen($question) > self::MAX_FAQ_QUESTION) {
                throw new InvalidArgumentException('FAQ questions must be at most '.self::MAX_FAQ_QUESTION.' characters.');
            }

            if (mb_strlen($answer) > self::MAX_FAQ_ANSWER) {
                throw new InvalidArgumentException('FAQ answers must be at most '.self::MAX_FAQ_ANSWER.' characters.');
            }

            $normalized[] = [
                'question' => $question,
                'answer' => $answer,
            ];

            if (count($normalized) > self::MAX_FAQ_ITEMS) {
                throw new InvalidArgumentException('At most '.self::MAX_FAQ_ITEMS.' FAQ items are allowed.');
            }

            unset($index);
        }

        return $normalized === [] ? null : $normalized;
    }
}

<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Orders\Support\Money;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Tenant-scoped business knowledge CRUD.
 *
 * Tenant-supplied text/FAQ content is treated as untrusted data for the AI layer.
 * Material knowledge edits clear member approval via BusinessKnowledgeGateService.
 */
class BusinessKnowledgeService
{
    public const MAX_DESCRIPTION = 4000;

    public const MAX_OPENING_HOURS = 2000;

    public const MAX_DELIVERY_AREAS = 2000;

    public const MAX_DELIVERY_FEES_RULES = 2000;

    public const MAX_RETURN_POLICY = 4000;

    public const MAX_ASSISTANT_INSTRUCTIONS = 4000;

    public const MAX_BANK_NAME = 120;

    public const MAX_ACCOUNT_NAME = 160;

    public const MAX_ACCOUNT_NUMBER = 40;

    public const MAX_BANK_BRANCH = 160;

    public const MAX_BANK_TRANSFER_INSTRUCTIONS = 1000;

    /** Digits, letters, spaces, hyphens, slashes and dots — no free-form secrets. */
    public const ACCOUNT_NUMBER_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9 \-\/.]*$/';

    public const MAX_FAQ_ITEMS = 20;

    public const MAX_FAQ_QUESTION = 500;

    public const MAX_FAQ_ANSWER = 2000;

    public function __construct(
        private readonly BusinessKnowledgeGateService $gate,
        private readonly BusinessService $businesses,
    ) {}

    public function findForBusiness(Business $business): ?BusinessKnowledge
    {
        return BusinessKnowledge::query()
            ->where('business_id', $business->id)
            ->first();
    }

    /**
     * Customer-safe bank-transfer display details for ONE business, or null when
     * none are configured. Scoped strictly by the supplied tenant Business.
     *
     * @return array{bank_name: ?string, account_name: ?string, account_number: ?string, branch: ?string, instructions: ?string}|null
     */
    public function customerSafeBankDetails(Business $business, ?BusinessKnowledge $record = null): ?array
    {
        $record ??= $this->findForBusiness($business);

        if ($record === null || (int) $record->business_id !== (int) $business->id || ! $record->hasBankDetails()) {
            return null;
        }

        return [
            'bank_name' => $this->presentable($record->bank_name),
            'account_name' => $this->presentable($record->account_name),
            'account_number' => $this->presentable($record->account_number),
            'branch' => $this->presentable($record->branch),
            'instructions' => $this->presentable($record->bank_transfer_instructions),
        ];
    }

    private function presentable(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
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
     *     bank_name?: ?string,
     *     account_name?: ?string,
     *     account_number?: ?string,
     *     branch?: ?string,
     *     bank_transfer_instructions?: ?string,
     * }  $attributes  Bank fields are only changed when their key is present.
     */
    public function upsert(Business $business, array $attributes): BusinessKnowledge
    {
        $normalized = $this->normalize($attributes);

        return DB::transaction(function () use ($business, $normalized): BusinessKnowledge {
            // Lock order: businesses → business_knowledge (matches activation/approval).
            $lockedBusiness = $this->businesses->lockForUpdate($business);

            $knowledge = BusinessKnowledge::query()
                ->where('business_id', $lockedBusiness->id)
                ->lockForUpdate()
                ->first();

            if ($knowledge === null) {
                $knowledge = new BusinessKnowledge([
                    'business_id' => $lockedBusiness->id,
                ]);
            }

            $knowledge->fill($normalized);
            $knowledge->save();

            // Material edits require explicit re-approval before chatbot activation.
            $this->gate->clearApproval($knowledge);

            return $knowledge->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function normalize(array $attributes): array
    {
        return $this->normalizeBankDetails($attributes) + [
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

    /**
     * Bank-transfer display fields (REQ-BANK). Only keys present in the input are
     * returned so partial upserts never silently erase configured bank details.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, ?string>
     */
    private function normalizeBankDetails(array $attributes): array
    {
        $normalized = [];

        if (array_key_exists('bank_name', $attributes)) {
            $normalized['bank_name'] = $this->nullableSingleLine($attributes['bank_name'], self::MAX_BANK_NAME, 'Bank name');
        }

        if (array_key_exists('account_name', $attributes)) {
            $normalized['account_name'] = $this->nullableSingleLine($attributes['account_name'], self::MAX_ACCOUNT_NAME, 'Account name');
        }

        if (array_key_exists('account_number', $attributes)) {
            $number = $this->nullableSingleLine($attributes['account_number'], self::MAX_ACCOUNT_NUMBER, 'Account number');

            if ($number !== null && preg_match(self::ACCOUNT_NUMBER_PATTERN, $number) !== 1) {
                throw new InvalidArgumentException('Account number may contain only letters, digits, spaces, hyphens, slashes and dots.');
            }

            $normalized['account_number'] = $number;
        }

        if (array_key_exists('branch', $attributes)) {
            $normalized['branch'] = $this->nullableSingleLine($attributes['branch'], self::MAX_BANK_BRANCH, 'Branch');
        }

        if (array_key_exists('bank_transfer_instructions', $attributes)) {
            $normalized['bank_transfer_instructions'] = $this->nullableText(
                $attributes['bank_transfer_instructions'],
                self::MAX_BANK_TRANSFER_INSTRUCTIONS,
                'Bank transfer instructions',
            );
        }

        return $normalized;
    }

    private function nullableSingleLine(mixed $value, int $max, string $label): ?string
    {
        $text = $this->nullableText($value, $max, $label);

        if ($text !== null && preg_match('/[\r\n]/', $text) === 1) {
            throw new InvalidArgumentException("{$label} must be a single line.");
        }

        return $text;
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

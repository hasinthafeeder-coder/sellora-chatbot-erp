<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\BusinessFaqStatus;
use App\Domain\Chatbot\Enums\PendingFaqQuestionStatus;
use App\Domain\Chatbot\Models\BusinessFaq;
use App\Domain\Chatbot\Models\BusinessFaqPendingQuestion;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Tenant FAQ learning: capture unanswered questions, approve answers, manage FAQs.
 *
 * Unapproved drafts are never customer-usable. All queries are business-scoped.
 */
class FaqLearningService
{
    public const MAX_QUESTION = 500;

    public const MAX_ANSWER = 2000;

    public const MAX_ALTERNATIVES = 10;

    public const DEFAULT_FALLBACK_REPLY = "Sorry, I don't have confirmed information about that yet. Our team can help you with the correct answer.";

    public const KNOWLEDGE_GAP_MARKER_PATTERN = '/\[\[SELLORA_KNOWLEDGE_GAP:(yes|no)\]\]/i';

    public function __construct(
        private readonly FaqQuestionNormalizer $normalizer,
        private readonly FaqMatchingService $matcher,
    ) {}

    public function matchActiveFaq(Business $business, string $question)
    {
        return $this->matcher->match($business, $question);
    }

    /**
     * Record an unanswered question for tenant review (idempotent per pending dedupe key).
     */
    public function captureUnansweredQuestion(
        Business $business,
        string $question,
        ?Conversation $conversation = null,
        ?Message $sourceMessage = null,
        string $captureReason = 'knowledge_gap',
    ): ?BusinessFaqPendingQuestion {
        $question = trim($question);
        if ($question === '' || $this->isSmallTalk($question)) {
            return null;
        }

        if (mb_strlen($question) > self::MAX_QUESTION) {
            $question = mb_substr($question, 0, self::MAX_QUESTION);
        }

        $normalized = $this->normalizer->normalize($question);
        if ($normalized === '') {
            return null;
        }

        $key = $this->normalizer->key($question);
        $now = now();

        try {
            return DB::transaction(function () use (
                $business,
                $question,
                $normalized,
                $key,
                $conversation,
                $sourceMessage,
                $captureReason,
                $now,
            ): BusinessFaqPendingQuestion {
                $existing = BusinessFaqPendingQuestion::query()
                    ->where('business_id', $business->id)
                    ->where('pending_dedupe_key', $key)
                    ->where('status', PendingFaqQuestionStatus::Pending->value)
                    ->lockForUpdate()
                    ->first();

                if ($existing !== null) {
                    $meta = [
                        'occurrence_count' => (int) $existing->occurrence_count + 1,
                        'last_seen_at' => $now,
                    ];

                    if ($sourceMessage !== null && $existing->source_message_id === null) {
                        $meta['source_message_id'] = $sourceMessage->id;
                    }
                    if ($conversation !== null && $existing->conversation_id === null) {
                        $meta['conversation_id'] = $conversation->id;
                    }

                    $existing->forceFill($meta)->save();

                    return $existing->refresh();
                }

                return BusinessFaqPendingQuestion::query()->create([
                    'business_id' => $business->id,
                    'conversation_id' => $conversation?->id,
                    'source_message_id' => $sourceMessage?->id,
                    'original_question' => $question,
                    'normalized_question' => $normalized,
                    'normalized_question_key' => $key,
                    'pending_dedupe_key' => $key,
                    'status' => PendingFaqQuestionStatus::Pending,
                    'occurrence_count' => 1,
                    'first_seen_at' => $now,
                    'last_seen_at' => $now,
                    'capture_reason' => $captureReason,
                ]);
            });
        } catch (UniqueConstraintViolationException) {
            $existing = BusinessFaqPendingQuestion::query()
                ->where('business_id', $business->id)
                ->where('pending_dedupe_key', $key)
                ->where('status', PendingFaqQuestionStatus::Pending->value)
                ->first();

            if ($existing === null) {
                return null;
            }

            $existing->forceFill([
                'occurrence_count' => (int) $existing->occurrence_count + 1,
                'last_seen_at' => $now,
            ])->save();

            return $existing->refresh();
        }
    }

    /**
     * @param  array{
     *     canonical_question: string,
     *     answer: string,
     *     alternative_phrasings?: list<string>|null,
     *     activate?: bool
     * }  $attributes
     */
    public function createFaq(Business $business, array $attributes, ?User $actor = null): BusinessFaq
    {
        $normalized = $this->normalizeFaqAttributes($attributes);
        $activate = (bool) ($attributes['activate'] ?? false);

        return DB::transaction(function () use ($business, $normalized, $activate, $actor): BusinessFaq {
            $faq = BusinessFaq::query()->create([
                'business_id' => $business->id,
                'canonical_question' => $normalized['canonical_question'],
                'normalized_question_key' => $this->normalizer->key($normalized['canonical_question']),
                'answer' => $normalized['answer'],
                'alternative_phrasings' => $normalized['alternative_phrasings'],
                'status' => $activate ? BusinessFaqStatus::Active : BusinessFaqStatus::Draft,
                'created_by_user_id' => $actor?->id,
                'approved_by_user_id' => $activate ? $actor?->id : null,
                'approved_at' => $activate ? now() : null,
                'usage_count' => 0,
                'revision' => 1,
            ]);

            return $faq->refresh();
        });
    }

    /**
     * @param  array{
     *     canonical_question?: string,
     *     answer?: string,
     *     alternative_phrasings?: list<string>|null,
     * }  $attributes
     */
    public function updateFaq(BusinessFaq $faq, array $attributes, Business $business): BusinessFaq
    {
        $this->assertOwned($faq, $business);

        $merged = [
            'canonical_question' => $attributes['canonical_question'] ?? $faq->canonical_question,
            'answer' => $attributes['answer'] ?? $faq->answer,
            'alternative_phrasings' => array_key_exists('alternative_phrasings', $attributes)
                ? $attributes['alternative_phrasings']
                : $faq->alternative_phrasings,
        ];
        $normalized = $this->normalizeFaqAttributes($merged);

        $contentChanged = $normalized['canonical_question'] !== $faq->canonical_question
            || $normalized['answer'] !== $faq->answer
            || ($normalized['alternative_phrasings'] ?? null) != ($faq->alternative_phrasings ?? null);

        return DB::transaction(function () use ($faq, $normalized, $contentChanged): BusinessFaq {
            $locked = BusinessFaq::query()->whereKey($faq->id)->lockForUpdate()->firstOrFail();

            $wasActive = $locked->status === BusinessFaqStatus::Active;

            $locked->fill([
                'canonical_question' => $normalized['canonical_question'],
                'normalized_question_key' => $this->normalizer->key($normalized['canonical_question']),
                'answer' => $normalized['answer'],
                'alternative_phrasings' => $normalized['alternative_phrasings'],
            ]);

            // Editing an active FAQ must not serve unapproved content — demote to draft.
            if ($wasActive && $contentChanged) {
                $locked->status = BusinessFaqStatus::Draft;
                $locked->approved_by_user_id = null;
                $locked->approved_at = null;
                $locked->revision = (int) $locked->revision + 1;
            } elseif ($contentChanged) {
                $locked->revision = (int) $locked->revision + 1;
            }

            $locked->save();

            return $locked->refresh();
        });
    }

    public function approveAndActivate(BusinessFaq $faq, Business $business, User $actor): BusinessFaq
    {
        $this->assertOwned($faq, $business);

        if (trim($faq->answer) === '' || trim($faq->canonical_question) === '') {
            throw new InvalidArgumentException('FAQ question and answer are required before activation.');
        }

        return DB::transaction(function () use ($faq, $actor): BusinessFaq {
            $locked = BusinessFaq::query()->whereKey($faq->id)->lockForUpdate()->firstOrFail();

            if ($locked->status === BusinessFaqStatus::Archived) {
                throw new InvalidArgumentException('Archived FAQs cannot be activated. Create a new FAQ instead.');
            }

            $locked->forceFill([
                'status' => BusinessFaqStatus::Active,
                'approved_by_user_id' => $actor->id,
                'approved_at' => now(),
            ])->save();

            return $locked->refresh();
        });
    }

    public function deactivate(BusinessFaq $faq, Business $business): BusinessFaq
    {
        $this->assertOwned($faq, $business);

        return DB::transaction(function () use ($faq): BusinessFaq {
            $locked = BusinessFaq::query()->whereKey($faq->id)->lockForUpdate()->firstOrFail();
            $locked->status = BusinessFaqStatus::Draft;
            $locked->approved_by_user_id = null;
            $locked->approved_at = null;
            $locked->save();

            return $locked->refresh();
        });
    }

    public function archive(BusinessFaq $faq, Business $business): BusinessFaq
    {
        $this->assertOwned($faq, $business);

        return DB::transaction(function () use ($faq): BusinessFaq {
            $locked = BusinessFaq::query()->whereKey($faq->id)->lockForUpdate()->firstOrFail();
            $locked->status = BusinessFaqStatus::Archived;
            $locked->save();

            return $locked->refresh();
        });
    }

    /**
     * Approve a pending question into an active FAQ in one transaction.
     *
     * @param  array{answer: string, canonical_question?: string, alternative_phrasings?: list<string>|null}  $attributes
     */
    public function approvePendingAsFaq(
        BusinessFaqPendingQuestion $pending,
        Business $business,
        User $actor,
        array $attributes,
        bool $activate = true,
    ): BusinessFaq {
        $this->assertPendingOwned($pending, $business);

        if ($pending->status !== PendingFaqQuestionStatus::Pending) {
            throw new InvalidArgumentException('Only pending questions can be answered.');
        }

        $question = trim((string) ($attributes['canonical_question'] ?? $pending->original_question));
        $answer = trim((string) ($attributes['answer'] ?? ''));

        $faqAttributes = [
            'canonical_question' => $question,
            'answer' => $answer,
            'alternative_phrasings' => $attributes['alternative_phrasings'] ?? null,
            'activate' => $activate,
        ];

        return DB::transaction(function () use ($pending, $business, $actor, $faqAttributes, $activate): BusinessFaq {
            $lockedPending = BusinessFaqPendingQuestion::query()
                ->whereKey($pending->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ($lockedPending->status !== PendingFaqQuestionStatus::Pending) {
                throw new InvalidArgumentException('Only pending questions can be answered.');
            }

            $faq = $this->createFaq($business, $faqAttributes, $actor);

            if ($activate && $faq->status !== BusinessFaqStatus::Active) {
                $faq = $this->approveAndActivate($faq, $business, $actor);
            }

            $lockedPending->forceFill([
                'status' => PendingFaqQuestionStatus::Answered,
                'pending_dedupe_key' => null,
                'reviewed_by_user_id' => $actor->id,
                'reviewed_at' => now(),
                'linked_faq_id' => $faq->id,
            ])->save();

            return $faq->refresh();
        });
    }

    /**
     * Save a draft FAQ from a pending question without activating it.
     *
     * @param  array{answer: string, canonical_question?: string, alternative_phrasings?: list<string>|null}  $attributes
     */
    public function savePendingAsDraftFaq(
        BusinessFaqPendingQuestion $pending,
        Business $business,
        User $actor,
        array $attributes,
    ): BusinessFaq {
        return $this->approvePendingAsFaq($pending, $business, $actor, $attributes, activate: false);
    }

    public function dismissPending(
        BusinessFaqPendingQuestion $pending,
        Business $business,
        User $actor,
    ): BusinessFaqPendingQuestion {
        $this->assertPendingOwned($pending, $business);

        return DB::transaction(function () use ($pending, $actor): BusinessFaqPendingQuestion {
            $locked = BusinessFaqPendingQuestion::query()->whereKey($pending->id)->lockForUpdate()->firstOrFail();

            if ($locked->status !== PendingFaqQuestionStatus::Pending) {
                throw new InvalidArgumentException('Only pending questions can be dismissed.');
            }

            $locked->forceFill([
                'status' => PendingFaqQuestionStatus::Dismissed,
                'pending_dedupe_key' => null,
                'reviewed_by_user_id' => $actor->id,
                'reviewed_at' => now(),
            ])->save();

            return $locked->refresh();
        });
    }

    public function recordSuccessfulFaqUsage(BusinessFaq $faq, Business $business): void
    {
        $this->assertOwned($faq, $business);

        if (! $faq->isActive()) {
            return;
        }

        BusinessFaq::query()
            ->whereKey($faq->id)
            ->where('business_id', $business->id)
            ->where('status', BusinessFaqStatus::Active->value)
            ->increment('usage_count', 1, [
                'last_used_at' => now(),
            ]);
    }

    /**
     * @return LengthAwarePaginator<int, BusinessFaqPendingQuestion>
     */
    public function paginatePending(Business $business, int $perPage = 20): LengthAwarePaginator
    {
        return BusinessFaqPendingQuestion::query()
            ->where('business_id', $business->id)
            ->where('status', PendingFaqQuestionStatus::Pending->value)
            ->orderByDesc('last_seen_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * @return LengthAwarePaginator<int, BusinessFaqPendingQuestion>
     */
    public function paginateDismissed(Business $business, int $perPage = 20): LengthAwarePaginator
    {
        return BusinessFaqPendingQuestion::query()
            ->where('business_id', $business->id)
            ->where('status', PendingFaqQuestionStatus::Dismissed->value)
            ->orderByDesc('reviewed_at')
            ->orderByDesc('id')
            ->paginate($perPage);
    }

    /**
     * @return LengthAwarePaginator<int, BusinessFaq>
     */
    public function paginateFaqs(
        Business $business,
        ?string $search = null,
        ?BusinessFaqStatus $status = null,
        int $perPage = 20,
    ): LengthAwarePaginator {
        $query = BusinessFaq::query()
            ->where('business_id', $business->id)
            ->orderByDesc('updated_at')
            ->orderByDesc('id');

        if ($status !== null) {
            $query->where('status', $status->value);
        }

        if ($search !== null && trim($search) !== '') {
            $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($search)).'%';
            $query->where(function ($q) use ($term): void {
                $q->where('canonical_question', 'like', $term)
                    ->orWhere('answer', 'like', $term);
            });
        }

        return $query->paginate($perPage);
    }

    public function findFaqForBusiness(Business $business, int $faqId): ?BusinessFaq
    {
        return BusinessFaq::query()
            ->where('business_id', $business->id)
            ->whereKey($faqId)
            ->first();
    }

    public function findPendingForBusiness(Business $business, int $pendingId): ?BusinessFaqPendingQuestion
    {
        return BusinessFaqPendingQuestion::query()
            ->where('business_id', $business->id)
            ->whereKey($pendingId)
            ->first();
    }

    /**
     * Strip knowledge-gap marker from model text and return gap flag.
     *
     * @return array{reply: string, knowledge_gap: bool|null}
     */
    public function parseKnowledgeGapMarker(string $reply): array
    {
        $knowledgeGap = null;

        if (preg_match(self::KNOWLEDGE_GAP_MARKER_PATTERN, $reply, $matches) === 1) {
            $knowledgeGap = strtolower($matches[1]) === 'yes';
            $reply = trim(preg_replace(self::KNOWLEDGE_GAP_MARKER_PATTERN, '', $reply) ?? $reply);
        }

        return [
            'reply' => $reply,
            'knowledge_gap' => $knowledgeGap,
        ];
    }

    public function isSmallTalk(string $content): bool
    {
        $normalized = $this->normalizer->normalize($content);
        if ($normalized === '') {
            return true;
        }

        $greetings = [
            'hi', 'hello', 'hey', 'thanks', 'thank you', 'ok', 'okay', 'bye', 'good morning',
            'good afternoon', 'good evening', 'good night', 'ayubowan', 'hari', 'hri',
            'ස්තුතියි', 'බොහොම ස්තුතියි',
        ];

        if (in_array($normalized, $greetings, true)) {
            return true;
        }

        // Very short non-question acknowledgements.
        if (mb_strlen($normalized) <= 12 && ! str_contains($content, '?') && ! preg_match('/\b(how|what|when|where|why|price|cost|deliver|fee|charge|කියද|කීයද)\b/iu', $normalized)) {
            $tokens = $this->normalizer->tokens($normalized);

            return count($tokens) <= 2;
        }

        return false;
    }

    /**
     * Active approved FAQs for prompt context (bounded).
     *
     * @return list<array{question: string, answer: string}>
     */
    public function activeFaqsForPrompt(Business $business, int $limit = 50): array
    {
        return BusinessFaq::query()
            ->where('business_id', $business->id)
            ->where('status', BusinessFaqStatus::Active->value)
            ->orderByDesc('usage_count')
            ->orderBy('id')
            ->limit($limit)
            ->get(['canonical_question', 'answer'])
            ->map(static fn (BusinessFaq $faq): array => [
                'question' => $faq->canonical_question,
                'answer' => $faq->answer,
            ])
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array{canonical_question: string, answer: string, alternative_phrasings: list<string>|null}
     */
    private function normalizeFaqAttributes(array $attributes): array
    {
        $question = trim((string) ($attributes['canonical_question'] ?? ''));
        $answer = trim((string) ($attributes['answer'] ?? ''));

        if ($question === '') {
            throw new InvalidArgumentException('FAQ question is required.');
        }
        if ($answer === '') {
            throw new InvalidArgumentException('FAQ answer is required.');
        }
        if (mb_strlen($question) > self::MAX_QUESTION) {
            throw new InvalidArgumentException('FAQ questions must be at most '.self::MAX_QUESTION.' characters.');
        }
        if (mb_strlen($answer) > self::MAX_ANSWER) {
            throw new InvalidArgumentException('FAQ answers must be at most '.self::MAX_ANSWER.' characters.');
        }

        $alts = $attributes['alternative_phrasings'] ?? null;
        $normalizedAlts = null;

        if (is_array($alts)) {
            $normalizedAlts = [];
            foreach ($alts as $alt) {
                if (! is_string($alt) && ! is_numeric($alt)) {
                    continue;
                }
                $text = trim((string) $alt);
                if ($text === '') {
                    continue;
                }
                if (mb_strlen($text) > self::MAX_QUESTION) {
                    throw new InvalidArgumentException('Alternative phrasings must be at most '.self::MAX_QUESTION.' characters.');
                }
                $normalizedAlts[] = $text;
                if (count($normalizedAlts) > self::MAX_ALTERNATIVES) {
                    throw new InvalidArgumentException('At most '.self::MAX_ALTERNATIVES.' alternative phrasings are allowed.');
                }
            }
            $normalizedAlts = $normalizedAlts === [] ? null : $normalizedAlts;
        }

        return [
            'canonical_question' => $question,
            'answer' => $answer,
            'alternative_phrasings' => $normalizedAlts,
        ];
    }

    private function assertOwned(BusinessFaq $faq, Business $business): void
    {
        if ((int) $faq->business_id !== (int) $business->id) {
            throw new InvalidArgumentException('FAQ does not belong to the active business.');
        }
    }

    private function assertPendingOwned(BusinessFaqPendingQuestion $pending, Business $business): void
    {
        if ((int) $pending->business_id !== (int) $business->id) {
            throw new InvalidArgumentException('Pending question does not belong to the active business.');
        }
    }
}

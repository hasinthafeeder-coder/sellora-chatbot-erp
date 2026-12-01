<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Data\FaqMatchResult;
use App\Domain\Chatbot\Enums\BusinessFaqStatus;
use App\Domain\Chatbot\Models\BusinessFaq;

/**
 * Tenant-scoped matching of customer questions to active approved FAQs.
 *
 * Matching strategy (no paid embedding provider):
 * 1. Exact normalized key match against canonical question or alternative phrasings.
 * 2. Conservative token Jaccard similarity with a high threshold.
 *
 * Ambiguous near-ties do not select an FAQ. Draft/archived FAQs are never returned.
 * FAQ answers never mutate live product/order records.
 */
class FaqMatchingService
{
    public const EXACT_SCORE = 1.0;

    /** Minimum Jaccard token overlap for a non-exact confident match. */
    public const SIMILARITY_THRESHOLD = 0.72;

    /** Reject when the top two scores are this close. */
    public const AMBIGUITY_MARGIN = 0.08;

    /** Bound active FAQ scan per turn. */
    public const MAX_ACTIVE_FAQS = 200;

    public function __construct(
        private readonly FaqQuestionNormalizer $normalizer,
    ) {}

    public function match(Business $business, string $customerQuestion): FaqMatchResult
    {
        $question = trim($customerQuestion);
        if ($question === '') {
            return FaqMatchResult::none('empty_question');
        }

        $questionKey = $this->normalizer->key($question);
        $questionTokens = $this->normalizer->tokens($question);

        $faqs = BusinessFaq::query()
            ->where('business_id', $business->id)
            ->where('status', BusinessFaqStatus::Active->value)
            ->orderBy('id')
            ->limit(self::MAX_ACTIVE_FAQS)
            ->get();

        if ($faqs->isEmpty()) {
            return FaqMatchResult::none('no_active_faqs');
        }

        /** @var list<array{faq: BusinessFaq, score: float, method: string}> $candidates */
        $candidates = [];

        foreach ($faqs as $faq) {
            if ((int) $faq->business_id !== (int) $business->id) {
                continue;
            }

            if (! $faq->isActive()) {
                continue;
            }

            $phrases = $this->phrasesFor($faq);

            foreach ($phrases as $phrase) {
                $phraseKey = $this->normalizer->key($phrase);
                if ($phraseKey === $questionKey && $phraseKey !== hash('sha256', '')) {
                    $candidates[] = [
                        'faq' => $faq,
                        'score' => self::EXACT_SCORE,
                        'method' => 'exact_normalized',
                    ];
                    continue 2;
                }
            }

            if ($questionTokens === []) {
                continue;
            }

            $bestPhraseScore = 0.0;
            foreach ($phrases as $phrase) {
                $score = $this->jaccard($questionTokens, $this->normalizer->tokens($phrase));
                if ($score > $bestPhraseScore) {
                    $bestPhraseScore = $score;
                }
            }

            if ($bestPhraseScore >= self::SIMILARITY_THRESHOLD) {
                $candidates[] = [
                    'faq' => $faq,
                    'score' => $bestPhraseScore,
                    'method' => 'token_jaccard',
                ];
            }
        }

        if ($candidates === []) {
            return FaqMatchResult::none('below_threshold');
        }

        usort($candidates, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score'] ?: $a['faq']->id <=> $b['faq']->id;
        });

        // Deduplicate by FAQ id keeping best score.
        $bestByFaq = [];
        foreach ($candidates as $candidate) {
            $id = (int) $candidate['faq']->id;
            if (! isset($bestByFaq[$id]) || $candidate['score'] > $bestByFaq[$id]['score']) {
                $bestByFaq[$id] = $candidate;
            }
        }

        $ranked = array_values($bestByFaq);
        usort($ranked, static function (array $a, array $b): int {
            return $b['score'] <=> $a['score'] ?: $a['faq']->id <=> $b['faq']->id;
        });

        $top = $ranked[0];
        $second = $ranked[1] ?? null;

        if ($second !== null
            && $top['score'] < self::EXACT_SCORE
            && abs($top['score'] - $second['score']) < self::AMBIGUITY_MARGIN
            && (int) $top['faq']->id !== (int) $second['faq']->id
        ) {
            return FaqMatchResult::ambiguous('near_tie', $top['score']);
        }

        if ($top['score'] < self::SIMILARITY_THRESHOLD && $top['method'] !== 'exact_normalized') {
            return FaqMatchResult::none('below_threshold');
        }

        return new FaqMatchResult(
            faq: $top['faq'],
            method: $top['method'],
            score: $top['score'],
            confident: true,
        );
    }

    /**
     * @return list<string>
     */
    private function phrasesFor(BusinessFaq $faq): array
    {
        $phrases = [$faq->canonical_question];
        $alternatives = $faq->alternative_phrasings ?? [];

        if (is_array($alternatives)) {
            foreach ($alternatives as $alt) {
                if (is_string($alt) && trim($alt) !== '') {
                    $phrases[] = trim($alt);
                }
            }
        }

        return $phrases;
    }

    /**
     * @param  list<string>  $a
     * @param  list<string>  $b
     */
    private function jaccard(array $a, array $b): float
    {
        if ($a === [] || $b === []) {
            return 0.0;
        }

        $setA = array_unique($a);
        $setB = array_unique($b);
        $intersection = count(array_intersect($setA, $setB));
        $union = count(array_unique(array_merge($setA, $setB)));

        if ($union === 0) {
            return 0.0;
        }

        return $intersection / $union;
    }
}

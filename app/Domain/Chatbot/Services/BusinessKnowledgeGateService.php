<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use JsonException;
use Throwable;

/**
 * Server-side completeness + member-approval gate for chatbot activation.
 *
 * Checklist uses only fields/relationships the current system can store.
 * Client-supplied business IDs and approval actor IDs are never trusted —
 * callers must pass the BusinessContext business and authenticated User.
 *
 * Lock order for write-path activation/approval and fingerprint-affecting writers
 * (deadlock avoidance): businesses → business_knowledge → products → product_variants
 * → chatbot_settings. Locking businesses first coordinates catalog INSERTs as well as
 * updates, because new product rows are not covered by locks on existing products.
 */
class BusinessKnowledgeGateService
{
    public const STATUS_INCOMPLETE = 'incomplete';

    public const STATUS_AWAITING_APPROVAL = 'awaiting_approval';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_STALE = 'stale';

    /**
     * @return list<array{id: string, label: string, done: bool}>
     */
    public function checklist(Business $business): array
    {
        $knowledge = $this->knowledgeFor($business);
        $satisfied = $this->satisfiedIds($business, $knowledge);

        $items = [];
        foreach ($this->requirementDefinitions() as $id => $label) {
            $items[] = [
                'id' => $id,
                'label' => $label,
                'done' => in_array($id, $satisfied, true),
            ];
        }

        return $items;
    }

    /**
     * @return array{
     *     status: string,
     *     status_label: string,
     *     is_complete: bool,
     *     is_approved: bool,
     *     can_activate: bool,
     *     can_approve: bool,
     *     missing: list<array{id: string, label: string}>,
     *     checklist: list<array{id: string, label: string, done: bool}>,
     *     stale_reasons: list<array{id: string, label: string}>,
     *     approved_at: ?string,
     *     approved_by_user_id: ?int,
     *     blocked_reason: ?string
     * }
     */
    public function evaluate(Business $business): array
    {
        $knowledge = $this->knowledgeFor($business);
        $checklist = $this->checklist($business);
        $missing = [];
        foreach ($checklist as $item) {
            if (! $item['done']) {
                $missing[] = [
                    'id' => $item['id'],
                    'label' => $item['label'],
                ];
            }
        }

        $isComplete = $missing === [];

        try {
            $fingerprint = $this->fingerprint($business, $knowledge);
        } catch (InvalidArgumentException $exception) {
            return $this->malformedEvaluation($checklist, $missing, $knowledge, $exception->getMessage());
        }

        $hasApprovalRecord = $knowledge !== null
            && $knowledge->knowledge_approved_at !== null
            && filled($knowledge->knowledge_approved_fingerprint);

        $staleReasons = [];
        $isApproved = false;

        if ($isComplete && $hasApprovalRecord) {
            if (hash_equals((string) $knowledge->knowledge_approved_fingerprint, $fingerprint)) {
                $isApproved = true;
            } else {
                $staleReasons = $this->staleReasons($business, $knowledge);
            }
        }

        $status = match (true) {
            ! $isComplete => self::STATUS_INCOMPLETE,
            $isApproved => self::STATUS_APPROVED,
            $hasApprovalRecord && $staleReasons !== [] => self::STATUS_STALE,
            default => self::STATUS_AWAITING_APPROVAL,
        };

        $canActivate = $isComplete && $isApproved;
        $blockedReason = $this->blockedReason($status, $missing, $staleReasons);

        return [
            'status' => $status,
            'status_label' => $this->statusLabel($status),
            'is_complete' => $isComplete,
            'is_approved' => $isApproved,
            'can_activate' => $canActivate,
            'can_approve' => $isComplete && ! $isApproved,
            'missing' => $missing,
            'checklist' => $checklist,
            'stale_reasons' => $staleReasons,
            'approved_at' => $knowledge?->knowledge_approved_at?->toIso8601String(),
            'approved_by_user_id' => $knowledge?->knowledge_approved_by_user_id !== null
                ? (int) $knowledge->knowledge_approved_by_user_id
                : null,
            'blocked_reason' => $blockedReason,
        ];
    }

    /**
     * @throws InvalidArgumentException
     */
    public function assertCanActivate(Business $business): void
    {
        $evaluation = $this->evaluate($business);

        if ($evaluation['can_activate']) {
            return;
        }

        throw new InvalidArgumentException(
            $evaluation['blocked_reason'] ?? 'Chatbot activation is blocked until business knowledge is complete and explicitly approved by an authorized business member.'
        );
    }

    /**
     * Re-read approval + fingerprint under row locks. Must run inside an open DB transaction.
     *
     * Closes the activate TOCTOU window against knowledge upserts (shared business_knowledge
     * lock) and in-place catalog/identity mutations (business/product/variant locks).
     *
     * @throws InvalidArgumentException
     */
    public function assertCanActivateUnderLock(Business $business): void
    {
        if (DB::transactionLevel() < 1) {
            throw new InvalidArgumentException('Activation gate re-check must run inside a database transaction.');
        }

        $lockedBusiness = $this->acquireFingerprintLocks($business);
        $this->assertCanActivate($lockedBusiness);
    }

    /**
     * Record explicit member approval for the active business's current fingerprint.
     *
     * @throws InvalidArgumentException
     */
    public function approve(Business $business, User $actor): BusinessKnowledge
    {
        $evaluation = $this->evaluate($business);

        if (! $evaluation['is_complete']) {
            $blocked = (string) ($evaluation['blocked_reason'] ?? '');
            if ($blocked !== '' && str_contains(strtolower($blocked), 'malformed')) {
                throw new InvalidArgumentException($blocked);
            }

            $labels = collect($evaluation['missing'])->pluck('label')->implode('; ');
            throw new InvalidArgumentException(
                'Cannot approve incomplete business knowledge. Missing: '.$labels
            );
        }

        return DB::transaction(function () use ($business, $actor): BusinessKnowledge {
            $lockedBusiness = $this->acquireFingerprintLocks($business);

            $knowledge = BusinessKnowledge::query()
                ->where('business_id', $lockedBusiness->id)
                ->first();

            if ($knowledge === null) {
                throw new InvalidArgumentException('Business knowledge must be saved before approval.');
            }

            // Re-check completeness under lock using the same fingerprint rules.
            $freshEvaluationMissing = [];
            foreach ($this->checklist($lockedBusiness) as $item) {
                if (! $item['done']) {
                    $freshEvaluationMissing[] = $item['label'];
                }
            }
            if ($freshEvaluationMissing !== []) {
                throw new InvalidArgumentException(
                    'Cannot approve incomplete business knowledge. Missing: '.implode('; ', $freshEvaluationMissing)
                );
            }

            $knowledge->forceFill([
                'knowledge_approved_at' => now(),
                'knowledge_approved_by_user_id' => $actor->id,
                'knowledge_approved_fingerprint' => $this->fingerprint($lockedBusiness, $knowledge),
            ])->save();

            return $knowledge->refresh();
        });
    }

    public function clearApproval(BusinessKnowledge $knowledge): void
    {
        if (
            $knowledge->knowledge_approved_at === null
            && $knowledge->knowledge_approved_by_user_id === null
            && $knowledge->knowledge_approved_fingerprint === null
        ) {
            return;
        }

        $knowledge->forceFill([
            'knowledge_approved_at' => null,
            'knowledge_approved_by_user_id' => null,
            'knowledge_approved_fingerprint' => null,
        ])->save();
    }

    /**
     * @throws InvalidArgumentException
     */
    public function fingerprint(Business $business, ?BusinessKnowledge $knowledge = null): string
    {
        $knowledge ??= $this->knowledgeFor($business);

        try {
            $payload = [
                'business_id' => (int) $business->id,
                'business_name' => (string) $business->name,
                'description' => $knowledge?->description,
                'opening_hours' => $knowledge?->opening_hours,
                'delivery_areas' => $knowledge?->delivery_areas,
                'delivery_fees_rules' => $knowledge?->delivery_fees_rules,
                'delivery_fee_amount' => $knowledge?->delivery_fee_amount !== null
                    ? (string) $knowledge->delivery_fee_amount
                    : null,
                'cod_available' => $knowledge?->cod_available,
                'return_exchange_policy' => $knowledge?->return_exchange_policy,
                'assistant_instructions' => $knowledge?->assistant_instructions,
                'faqs' => $this->fingerprintFaqs($knowledge),
                'catalog' => $this->catalogFingerprintPayload($business),
            ];

            // REQ-BANK: bank display fields join the fingerprint only when configured so
            // existing approvals for tenants without bank details are not invalidated.
            if ($knowledge !== null && $knowledge->hasBankDetails()) {
                $payload['bank_transfer'] = [
                    'bank_name' => $knowledge->bank_name,
                    'account_name' => $knowledge->account_name,
                    'account_number' => $knowledge->account_number,
                    'branch' => $knowledge->branch,
                    'instructions' => $knowledge->bank_transfer_instructions,
                ];
            }

            return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
        } catch (JsonException $exception) {
            throw new InvalidArgumentException(
                'Business knowledge is malformed and cannot be fingerprinted. Correct the knowledge record before approving or activating the chatbot.',
                0,
                $exception
            );
        }
    }

    /**
     * Lock fingerprint inputs in a fixed order. Caller must already be in a transaction.
     *
     * businesses is locked first so concurrent catalog INSERTs (which also lock the
     * parent business row before writing) cannot land between fingerprint and Active write.
     */
    public function acquireFingerprintLocks(Business $business): Business
    {
        // 1) businesses — parent gate for identity + catalog INSERT coordination
        $lockedBusiness = Business::query()
            ->whereKey($business->id)
            ->lockForUpdate()
            ->first();

        if ($lockedBusiness === null) {
            throw new InvalidArgumentException('Business was not found for knowledge gate locking.');
        }

        // 2) business_knowledge — approval columns + knowledge fields
        BusinessKnowledge::query()
            ->where('business_id', $lockedBusiness->id)
            ->lockForUpdate()
            ->first();

        // 3) products then variants — defense-in-depth for in-place catalog mutations
        $productIds = Product::query()
            ->where('business_id', $lockedBusiness->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->all();

        if ($productIds !== []) {
            ProductVariant::query()
                ->whereIn('product_id', $productIds)
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);
        }

        return $lockedBusiness;
    }

    /**
     * @return array<string, string>
     */
    private function requirementDefinitions(): array
    {
        return [
            'business_description' => 'Business description',
            'opening_hours' => 'Business hours',
            'delivery_areas' => 'Service / delivery area',
            'delivery_fees' => 'Delivery fees or rules',
            'cod_availability' => 'Cash on delivery (COD) availability',
            'return_policy' => 'Return / exchange policy',
            'active_catalog' => 'At least one active product with a selling price',
            'assistant_guidance' => 'Assistant guidance covering languages, ordering/enquiry workflow, and human escalation',
        ];
    }

    /**
     * @return list<string>
     */
    private function satisfiedIds(Business $business, ?BusinessKnowledge $knowledge): array
    {
        $ids = [];

        if ($this->filledText($knowledge?->description)) {
            $ids[] = 'business_description';
        }
        if ($this->filledText($knowledge?->opening_hours)) {
            $ids[] = 'opening_hours';
        }
        if ($this->filledText($knowledge?->delivery_areas)) {
            $ids[] = 'delivery_areas';
        }
        if (
            $this->filledText($knowledge?->delivery_fees_rules)
            || ($knowledge?->delivery_fee_amount !== null && $knowledge->delivery_fee_amount !== '')
        ) {
            $ids[] = 'delivery_fees';
        }
        if ($knowledge !== null && $knowledge->cod_available !== null) {
            $ids[] = 'cod_availability';
        }
        if ($this->filledText($knowledge?->return_exchange_policy)) {
            $ids[] = 'return_policy';
        }
        if ($this->hasPricedActiveCatalog($business)) {
            $ids[] = 'active_catalog';
        }
        if ($this->filledText($knowledge?->assistant_instructions)) {
            $ids[] = 'assistant_guidance';
        }

        return $ids;
    }

    private function hasPricedActiveCatalog(Business $business): bool
    {
        return Product::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->whereHas('variants', function ($query): void {
                $query->whereNotNull('price');
            })
            ->exists();
    }

    /**
     * @return list<array{id: int, name: string, sku: string, is_active: bool, variants: list<array{id: int, sku: string, price: string, is_available: bool}>}>
     */
    private function catalogFingerprintPayload(Business $business): array
    {
        return Product::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->with(['variants' => fn ($query) => $query->orderBy('id')])
            ->orderBy('id')
            ->get()
            ->map(function (Product $product): array {
                return [
                    'id' => (int) $product->id,
                    'name' => (string) $product->name,
                    'sku' => (string) $product->sku,
                    'is_active' => (bool) $product->is_active,
                    'variants' => $product->variants
                        ->map(function ($variant): array {
                            $row = [
                                'id' => (int) $variant->id,
                                'sku' => (string) $variant->sku,
                                'price' => (string) $variant->price,
                                'is_available' => (bool) $variant->is_available,
                            ];

                            // REQ-NEG: only when configured, so existing approvals stay valid.
                            if ($variant->minimum_selling_price !== null) {
                                $row['minimum_selling_price'] = (string) $variant->minimum_selling_price;
                            }

                            return $row;
                        })
                        ->values()
                        ->all(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array{question: string, answer: string}>|null
     *
     * @throws InvalidArgumentException
     */
    private function fingerprintFaqs(?BusinessKnowledge $knowledge): ?array
    {
        if ($knowledge === null) {
            return null;
        }

        try {
            $faqs = $knowledge->faqs;
        } catch (Throwable $exception) {
            throw new InvalidArgumentException(
                'Business knowledge FAQs are malformed. Correct them before approving or activating the chatbot.',
                0,
                $exception
            );
        }

        if ($faqs === null) {
            return null;
        }

        if (! is_array($faqs)) {
            throw new InvalidArgumentException(
                'Business knowledge FAQs are malformed. Correct them before approving or activating the chatbot.'
            );
        }

        $normalized = [];

        foreach ($faqs as $item) {
            if (
                ! is_array($item)
                || ! is_string($item['question'] ?? null)
                || ! is_string($item['answer'] ?? null)
            ) {
                throw new InvalidArgumentException(
                    'Business knowledge FAQs are malformed. Correct them before approving or activating the chatbot.'
                );
            }

            $question = trim($item['question']);
            $answer = trim($item['answer']);

            if ($question === '' || $answer === '') {
                throw new InvalidArgumentException(
                    'Business knowledge FAQs are malformed. Correct them before approving or activating the chatbot.'
                );
            }

            $normalized[] = [
                'question' => $question,
                'answer' => $answer,
            ];
        }

        return $normalized === [] ? null : $normalized;
    }

    /**
     * @param  list<array{id: string, label: string, done: bool}>  $checklist
     * @param  list<array{id: string, label: string}>  $missing
     * @return array{
     *     status: string,
     *     status_label: string,
     *     is_complete: bool,
     *     is_approved: bool,
     *     can_activate: bool,
     *     can_approve: bool,
     *     missing: list<array{id: string, label: string}>,
     *     checklist: list<array{id: string, label: string, done: bool}>,
     *     stale_reasons: list<array{id: string, label: string}>,
     *     approved_at: ?string,
     *     approved_by_user_id: ?int,
     *     blocked_reason: ?string
     * }
     */
    private function malformedEvaluation(
        array $checklist,
        array $missing,
        ?BusinessKnowledge $knowledge,
        string $reason,
    ): array {
        return [
            'status' => self::STATUS_INCOMPLETE,
            'status_label' => $this->statusLabel(self::STATUS_INCOMPLETE),
            'is_complete' => false,
            'is_approved' => false,
            'can_activate' => false,
            'can_approve' => false,
            'missing' => $missing,
            'checklist' => $checklist,
            'stale_reasons' => [],
            'approved_at' => $knowledge?->knowledge_approved_at?->toIso8601String(),
            'approved_by_user_id' => $knowledge?->knowledge_approved_by_user_id !== null
                ? (int) $knowledge->knowledge_approved_by_user_id
                : null,
            'blocked_reason' => $reason,
        ];
    }

    /**
     * @return list<array{id: string, label: string}>
     */
    private function staleReasons(Business $business, BusinessKnowledge $knowledge): array
    {
        unset($business);

        // Knowledge upserts clear approval immediately. Remaining fingerprint mismatches
        // are therefore treated as catalog/identity drift unless updated_at advanced
        // after approval without going through the service (defensive).
        if (
            $knowledge->knowledge_approved_at !== null
            && $knowledge->updated_at !== null
            && $knowledge->updated_at->greaterThan($knowledge->knowledge_approved_at)
        ) {
            return [[
                'id' => 'knowledge_changed',
                'label' => 'Business knowledge fields changed after approval',
            ]];
        }

        return [[
            'id' => 'catalog_or_identity_changed',
            'label' => 'Active catalog or business identity changed after approval',
        ]];
    }

    /**
     * @param  list<array{id: string, label: string}>  $missing
     * @param  list<array{id: string, label: string}>  $staleReasons
     */
    private function blockedReason(string $status, array $missing, array $staleReasons): ?string
    {
        return match ($status) {
            self::STATUS_INCOMPLETE => 'Chatbot activation is blocked because required business knowledge is incomplete: '
                .collect($missing)->pluck('label')->implode('; ').'.',
            self::STATUS_AWAITING_APPROVAL => 'Chatbot activation is blocked until an authorized member explicitly approves the completed business knowledge.',
            self::STATUS_STALE => 'Chatbot activation is blocked because approved knowledge is out of date: '
                .collect($staleReasons)->pluck('label')->implode('; ')
                .'. Re-review and approve again before activating.',
            default => null,
        };
    }

    private function statusLabel(string $status): string
    {
        return match ($status) {
            self::STATUS_INCOMPLETE => 'Incomplete',
            self::STATUS_AWAITING_APPROVAL => 'Awaiting approval',
            self::STATUS_APPROVED => 'Approved',
            self::STATUS_STALE => 'Re-review required',
            default => 'Unknown',
        };
    }

    private function knowledgeFor(Business $business): ?BusinessKnowledge
    {
        return BusinessKnowledge::query()
            ->where('business_id', $business->id)
            ->first();
    }

    private function filledText(?string $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }
}

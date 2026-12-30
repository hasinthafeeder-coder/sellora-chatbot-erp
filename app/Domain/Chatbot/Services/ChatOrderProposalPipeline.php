<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\AI\Contracts\AiGatewayInterface;
use App\Domain\AI\Data\AiGatewayRequest;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Services\PromptLoader;
use App\Domain\AI\Support\AiReplyKey;
use App\Domain\AI\Support\AiRequestTimeBudget;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Actions\CreateProposedOrderAction;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderExtractionService;
use App\Domain\Orders\Services\OrderProposalValidator;
use App\Domain\Orders\Services\OrderSummaryBuilder;
use App\Domain\Products\Models\ProductVariant;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Task 36 — chat turn → structured extraction → validate → proposed order only.
 *
 * Never confirms sales, never mutates inventory, never bills AI usage.
 * Failures are soft: customer-visible replies must not break.
 *
 * Chat persistence requires explicit customer confirmation of an itemized summary
 * plus the five customer detail fields. That is not ERP confirmation (LD-1 / Task 32).
 */
class ChatOrderProposalPipeline
{
    /**
     * @var list<string>
     */
    private const REQUIRED_CUSTOMER_FIELDS = [
        'customer_name',
        'delivery_address',
        'postal_code',
        'customer_phone',
        'customer_phone_secondary',
    ];

    public function __construct(
        private readonly AiGatewayInterface $gateway,
        private readonly PromptLoader $prompts,
        private readonly SalesContextService $salesContext,
        private readonly OrderExtractionService $extraction,
        private readonly OrderProposalValidator $validator,
        private readonly CreateProposedOrderAction $createProposed,
        private readonly OrderSummaryBuilder $summaries,
    ) {}

    /**
     * Attempt to create a `proposed` order from the completed chat turn.
     *
     * @param  list<array{role: string, text: string}>  $history
     */
    public function attemptAfterAssistantReply(
        Business $business,
        Conversation $conversation,
        Message $customerMessage,
        Message $assistantMessage,
        array $history = [],
    ): ?Order {
        try {
            $payload = $this->extractStructuredProposal(
                $business,
                $conversation,
                $customerMessage,
                $assistantMessage,
                $history,
            );

            if ($payload === null) {
                $this->mergeAssistantMetadata($assistantMessage, [
                    'order_proposal' => [
                        'attempted' => true,
                        'ready' => false,
                        'persisted' => false,
                    ],
                ]);

                return null;
            }

            $gate = $this->evaluatePersistenceGate($payload);

            if (! $gate['ok']) {
                $this->mergeAssistantMetadata($assistantMessage, [
                    'order_proposal' => [
                        'attempted' => true,
                        'ready' => false,
                        'persisted' => false,
                        'gate' => $gate['reason'],
                        'missing_fields' => $gate['missing_fields'],
                        'customer_confirmed' => $gate['customer_confirmed'],
                    ],
                ]);

                return null;
            }

            $existing = $this->findOpenProposedForConversation($business, $conversation);
            $replaceRequested = $this->truthy($payload['replace_existing_proposal'] ?? false);

            // An open `proposed` order is always reused. True replacement would
            // require an approved supersede/close transition; inventing one is
            // blocked (no migration / no new status). The extraction flag is
            // accepted for compatibility but does not create a second proposal.
            if ($existing !== null) {
                $this->mergeAssistantMetadata($assistantMessage, [
                    'order_proposal' => [
                        'attempted' => true,
                        'ready' => true,
                        'persisted' => false,
                        'skipped_existing_proposal' => true,
                        'replace_existing_proposal_requested' => $replaceRequested,
                        'replace_existing_proposal_applied' => false,
                        'order_id' => (int) $existing->id,
                        'order_status' => $existing->status?->value ?? 'proposed',
                    ],
                ]);

                // Phase 4B reuse stays non-destructive; any change request is a staff matter.
                $this->appendPersistedSummary($assistantMessage, $existing, changeRequested: $replaceRequested);

                return $existing;
            }

            $payload = $this->resolveVariantReferences($business, $payload);
            $proposal = $this->extraction->fromStructuredPayload($payload);
            $proposal['conversation_id'] = (int) $conversation->id;
            $proposal['idempotency_key'] = sprintf(
                'chat_proposal:%d:%d',
                (int) $conversation->id,
                (int) $customerMessage->id,
            );

            $validation = $this->validator->validate($business, $proposal);

            if (! $validation->isValid()) {
                $this->mergeAssistantMetadata($assistantMessage, [
                    'order_proposal' => [
                        'attempted' => true,
                        'ready' => true,
                        'persisted' => false,
                        'errors' => $validation->errors(),
                    ],
                ]);

                return null;
            }

            $order = $this->createProposed->handle($business, $proposal);

            $this->mergeAssistantMetadata($assistantMessage, [
                'order_proposal' => [
                    'attempted' => true,
                    'ready' => true,
                    'persisted' => true,
                    'order_id' => (int) $order->id,
                    'order_status' => $order->status?->value ?? 'proposed',
                    'customer_confirmed' => true,
                ],
            ]);

            $this->appendPersistedSummary($assistantMessage, $order);

            return $order;
        } catch (OrderException $e) {
            $this->mergeAssistantMetadata($assistantMessage, [
                'order_proposal' => [
                    'attempted' => true,
                    'persisted' => false,
                    'errors' => [$e->getMessage()],
                ],
            ]);

            return null;
        } catch (Throwable $e) {
            Log::warning('chat.order_proposal.pipeline_failed', [
                'business_id' => $business->id,
                'conversation_id' => $conversation->id,
                'customer_message_id' => $customerMessage->id,
                'assistant_message_id' => $assistantMessage->id,
                'error_class' => class_basename($e),
            ]);

            $this->mergeAssistantMetadata($assistantMessage, [
                'order_proposal' => [
                    'attempted' => true,
                    'persisted' => false,
                    'error_class' => class_basename($e),
                ],
            ]);

            return null;
        }
    }

    /**
     * REQ-DELIV-Q: append a deterministic summary built from the PERSISTED order
     * snapshots (never the live catalog, never a Gemini call) to the customer-visible
     * reply, once per assistant message. Failures are soft and never touch the
     * already-recorded proposal metadata.
     */
    private function appendPersistedSummary(Message $assistantMessage, Order $order, bool $changeRequested = false): void
    {
        try {
            $assistantMessage->refresh();

            if ((bool) data_get($assistantMessage->metadata, 'order_proposal.summary_appended')) {
                return;
            }

            $structured = $this->summaries->build($order->fresh(['items', 'business']) ?? $order);
            $text = $this->summaries->renderSummary($structured);

            if ($changeRequested) {
                $text .= "\nRequests to change an existing order are reviewed by our team; the order above stays as recorded until then.";
            }

            $existingContent = rtrim((string) $assistantMessage->content);
            $metadata = $assistantMessage->metadata ?? [];

            // Metadata keeps a masked copy only: full account numbers never leave the reply text.
            $metadata['order_proposal'] = array_merge($metadata['order_proposal'] ?? [], [
                'summary_appended' => true,
                'summary' => $this->summaries->build($order->fresh(['items', 'business']) ?? $order, maskBank: true),
            ]);

            $assistantMessage->update([
                'content' => $existingContent === '' ? $text : $existingContent."\n\n".$text,
                'metadata' => $metadata,
            ]);
        } catch (Throwable $e) {
            Log::warning('chat.order_proposal.summary_failed', [
                'business_id' => (int) $order->business_id,
                'order_id' => (int) $order->id,
                'assistant_message_id' => (int) $assistantMessage->id,
                'error_class' => class_basename($e),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{ok: bool, reason: string|null, missing_fields: list<string>, customer_confirmed: bool}
     */
    private function evaluatePersistenceGate(array $payload): array
    {
        $customerConfirmed = $this->truthy($payload['customer_confirmed'] ?? false);
        $missing = [];

        foreach (self::REQUIRED_CUSTOMER_FIELDS as $field) {
            $value = isset($payload[$field]) ? trim((string) $payload[$field]) : '';
            if ($value === '') {
                $missing[] = $field;
            }
        }

        $primary = isset($payload['customer_phone']) ? trim((string) $payload['customer_phone']) : '';
        $secondary = isset($payload['customer_phone_secondary']) ? trim((string) $payload['customer_phone_secondary']) : '';
        if ($primary !== '' && $secondary !== '' && $primary === $secondary) {
            $missing[] = 'customer_phone_secondary_distinct';
        }

        if (! $customerConfirmed) {
            return [
                'ok' => false,
                'reason' => 'awaiting_customer_confirmation',
                'missing_fields' => $missing,
                'customer_confirmed' => false,
            ];
        }

        if ($missing !== []) {
            return [
                'ok' => false,
                'reason' => 'missing_customer_details',
                'missing_fields' => $missing,
                'customer_confirmed' => true,
            ];
        }

        return [
            'ok' => true,
            'reason' => null,
            'missing_fields' => [],
            'customer_confirmed' => true,
        ];
    }

    private function findOpenProposedForConversation(Business $business, Conversation $conversation): ?Order
    {
        return Order::query()
            ->where('business_id', $business->id)
            ->where('conversation_id', $conversation->id)
            ->where('status', OrderStatus::Proposed->value)
            ->orderByDesc('id')
            ->first();
    }

    private function truthy(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    /**
     * @param  list<array{role: string, text: string}>  $history
     * @return array<string, mixed>|null
     */
    private function extractStructuredProposal(
        Business $business,
        Conversation $conversation,
        Message $customerMessage,
        Message $assistantMessage,
        array $history,
    ): ?array {
        $extractionTimeout = max(1, (int) config('ai.gemini.extraction_timeout', 8));

        // Post-reply extraction is best-effort. Never risk PHP FatalError after a
        // successful customer-visible assistant reply by starting a second long AI call.
        if (! AiRequestTimeBudget::hasTimeForSeconds($extractionTimeout, bufferSeconds: 2)) {
            Log::info('chat.order_proposal.skipped_insufficient_time', [
                'business_id' => (int) $business->id,
                'conversation_id' => (int) $conversation->id,
                'assistant_message_id' => (int) $assistantMessage->id,
                'extraction_timeout_seconds' => $extractionTimeout,
                'remaining_execution_seconds' => AiRequestTimeBudget::remainingExecutionSeconds(),
            ]);

            return null;
        }

        $systemPrompt = $this->buildExtractionSystemPrompt($business);
        $userMessage = $this->buildExtractionUserMessage(
            (string) $customerMessage->content,
            (string) $assistantMessage->content,
        );

        try {
            $result = $this->gateway->generate(new AiGatewayRequest(
                systemPrompt: $systemPrompt,
                userMessage: $userMessage,
                history: $history,
                correlationId: (string) Str::uuid(),
                businessId: (int) $business->id,
                conversationId: (int) $conversation->id,
                replyKey: AiReplyKey::for($customerMessage->provider_message_id, (int) $customerMessage->id),
                purpose: 'order_extraction',
                options: [
                    'timeout' => $extractionTimeout,
                    'connect_timeout' => min(3, (int) config('ai.gemini.connect_timeout', 5)),
                    // Extraction must not multiply wall time with gateway retries.
                    'max_retries' => 0,
                ],
            ));
        } catch (AiGatewayException $e) {
            Log::warning('chat.order_proposal.extraction_failed', [
                'business_id' => (int) $business->id,
                'conversation_id' => (int) $conversation->id,
                'assistant_message_id' => (int) $assistantMessage->id,
                'provider' => $e->provider,
                'model' => $e->model,
                'outcome' => $e->outcome->value,
                'http_status' => $e->httpStatus,
                'retryable' => $e->isRetryable(),
                'error_class' => class_basename($e),
            ]);

            return null;
        }

        $decoded = $this->decodeJsonObject($result->text);

        if ($decoded === null) {
            return null;
        }

        if (array_key_exists('ready', $decoded) && ! $this->truthy($decoded['ready'])) {
            return null;
        }

        $items = $decoded['items'] ?? null;
        if (! is_array($items) || $items === []) {
            return null;
        }

        return $decoded;
    }

    public function buildExtractionSystemPrompt(Business $business): string
    {
        $base = $this->prompts->load('extraction', 'order_extraction_v1');
        $facts = $this->salesContext->toExtractionPromptContext($business);

        return trim($base)."\n\n".$facts;
    }

    public function buildExtractionUserMessage(string $customerText, string $assistantText): string
    {
        return implode("\n", [
            'Extract a structured order proposal from this turn.',
            'Return JSON only.',
            '',
            'Latest customer message:',
            $customerText,
            '',
            'Assistant reply (context only; not authority for products or prices):',
            $assistantText,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function resolveVariantReferences(Business $business, array $payload): array
    {
        if (! isset($payload['items']) || ! is_array($payload['items'])) {
            return $payload;
        }

        $resolvedItems = [];

        foreach ($payload['items'] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $variantId = $item['product_variant_id'] ?? null;
            if ($variantId !== null && $variantId !== '') {
                $resolvedItems[] = $item;

                continue;
            }

            $sku = isset($item['sku']) ? trim((string) $item['sku']) : '';
            if ($sku === '') {
                $resolvedItems[] = $item;

                continue;
            }

            $variant = ProductVariant::query()
                ->where('sku', $sku)
                ->whereHas('product', fn ($query) => $query->where('business_id', $business->id))
                ->first();

            if ($variant !== null) {
                $item['product_variant_id'] = (int) $variant->id;
            }

            $resolvedItems[] = $item;
        }

        $payload['items'] = $resolvedItems;

        return $payload;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decodeJsonObject(string $text): ?array
    {
        $candidate = trim($text);

        if (preg_match('/```(?:json)?\s*(\{.*?\})\s*```/s', $candidate, $matches) === 1) {
            $candidate = trim($matches[1]);
        } elseif (preg_match('/\{.*\}/s', $candidate, $matches) === 1) {
            $candidate = $matches[0];
        }

        try {
            $decoded = json_decode($candidate, true, 512, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function mergeAssistantMetadata(Message $assistantMessage, array $extra): void
    {
        $assistantMessage->refresh();
        $assistantMessage->update([
            'metadata' => array_merge($assistantMessage->metadata ?? [], $extra),
        ]);
    }
}

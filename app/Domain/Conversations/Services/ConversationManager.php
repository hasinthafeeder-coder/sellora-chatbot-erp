<?php

namespace App\Domain\Conversations\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Services\SalesAssistantService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use RuntimeException;
use Throwable;

/**
 * Orchestrates staff-session / inbound customer turns.
 *
 * AI replies are suppressed while the conversation is under human control.
 * Business identity comes from the authorized conversation record.
 */
class ConversationManager
{
    public function __construct(
        private readonly SalesAssistantService $salesAssistant,
        private readonly HumanHandoverService $handover,
    ) {}

    /**
     * Handle one customer turn and return the persisted assistant/system message.
     *
     * @throws RuntimeException when the AI provider fails after the customer message is stored
     *                          and the conversation still allows AI replies
     */
    /**
     * @param  array<string, mixed>  $inboundMeta
     */
    public function handleCustomerMessage(
        Conversation $conversation,
        string $content,
        string $source = 'chat_api',
        array $inboundMeta = [],
    ): Message {
        $business = $this->requireConversationBusiness($conversation);

        $customerMessage = $conversation->messages()->create([
            'role' => 'customer',
            'visibility' => MessageVisibility::Customer,
            'content' => $content,
            'provider_message_id' => isset($inboundMeta['provider_message_id'])
                ? (string) $inboundMeta['provider_message_id']
                : null,
            'metadata' => array_merge([
                'source' => $source,
            ], $inboundMeta),
        ]);

        $conversation->forceFill(['last_message_at' => now()])->save();

        if ($this->customerRequestedHuman($content) && $conversation->allowsAutomaticAiReplies()) {
            $this->handover->requestHandover(
                $conversation,
                HandoverReason::CustomerRequested,
                note: 'Deterministic phrase detection on customer message.',
            );
            $conversation->refresh();
        }

        if (! $conversation->fresh()->allowsAutomaticAiReplies()) {
            return $conversation->messages()->create([
                'role' => 'system',
                'visibility' => MessageVisibility::Customer,
                'content' => 'A human teammate will continue this conversation. Automated AI replies are paused.',
                'metadata' => [
                    'ai_suppressed' => true,
                    'in_reply_to_message_id' => $customerMessage->id,
                    'conversation_status' => $conversation->fresh()->status?->value,
                ],
            ]);
        }

        $history = $conversation->messages()
            ->where('visibility', MessageVisibility::Customer->value)
            ->where('id', '<', $customerMessage->id)
            ->whereIn('role', ['customer', 'assistant', 'human'])
            ->orderBy('id')
            ->get();

        $geminiHistory = $this->mapHistoryForGemini($history);

        try {
            $result = $this->salesAssistant->generateReplyOrFail(
                $business,
                $content,
                $geminiHistory,
                (int) $conversation->id,
            );
        } catch (Throwable $e) {
            $customerMessage->update([
                'metadata' => array_merge($customerMessage->metadata ?? [], [
                    'ai_error' => true,
                    'ai_error_message' => $this->safeErrorMessage($e),
                ]),
            ]);

            $this->handover->requestHandover(
                $conversation->fresh(),
                HandoverReason::ProviderFailure,
                note: 'AI provider failure triggered deterministic human attention.',
            );

            throw new RuntimeException(
                'Failed to generate assistant response: '.$this->safeErrorMessage($e),
                previous: $e
            );
        }

        $assistant = $conversation->messages()->create([
            'role' => 'assistant',
            'visibility' => MessageVisibility::Customer,
            'content' => $result->reply,
            'metadata' => [
                'provider' => $result->attribution['provider'],
                'model' => $result->attribution['model'],
                'request_id' => $result->attribution['request_id'],
                'outcome' => $result->attribution['outcome'],
                'provider_usage' => $result->attribution['provider_usage'],
                'in_reply_to_message_id' => $customerMessage->id,
            ],
        ]);

        $conversation->forceFill(['last_message_at' => now()])->save();

        return $assistant;
    }

    private function customerRequestedHuman(string $content): bool
    {
        $normalized = mb_strtolower($content);

        $phrases = [
            'speak to a human',
            'talk to a human',
            'human agent',
            'real person',
            'customer service',
            'speak to someone',
            'talk to someone',
            'human please',
            'agent please',
            'කතා කරන්න',
        ];

        foreach ($phrases as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return false;
    }

    private function requireConversationBusiness(Conversation $conversation): Business
    {
        $business = $conversation->business;

        if ($business === null && $conversation->business_id !== null) {
            $business = Business::query()->whereKey($conversation->business_id)->first();
        }

        if ($business === null) {
            throw new RuntimeException('Conversation is missing a trusted business ownership record.');
        }

        return $business;
    }

    private function safeErrorMessage(Throwable $e): string
    {
        $message = $e->getMessage();
        $message = preg_replace('/([?&]key=)[^&\s]+/i', '$1[REDACTED]', $message) ?? $message;
        $message = preg_replace('/(AIza[0-9A-Za-z_-]{10,})/', '[REDACTED]', $message) ?? $message;

        return $message;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Message>  $history
     * @return list<array{role: string, text: string}>
     */
    private function mapHistoryForGemini($history): array
    {
        $mapped = [];

        foreach ($history as $message) {
            $role = match ($message->role) {
                'customer' => 'user',
                'assistant', 'human' => 'model',
                default => null,
            };

            if ($role === null) {
                continue;
            }

            $mapped[] = [
                'role' => $role,
                'text' => $message->content,
            ];
        }

        return $mapped;
    }
}

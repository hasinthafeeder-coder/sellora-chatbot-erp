<?php

namespace App\Domain\Media\Services;

use App\Domain\AI\Contracts\AiGatewayInterface;
use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiGatewayRequest;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Support\AiReplyKey;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Services\SalesContextService;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Services\HumanHandoverService;
use App\Domain\Media\Contracts\AudioTranscriptionInterface;
use App\Domain\Media\Contracts\ProviderMediaDownloaderInterface;
use App\Domain\Media\Data\StoredMediaAsset;
use App\Domain\Media\Exceptions\MediaException;
use App\Domain\Media\Support\InboundMediaPrompts;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Orchestrates inbound image/audio: secure download → analyze/transcribe → text for ConversationManager.
 */
class InboundMediaMessageService
{
    public function __construct(
        private readonly ProviderMediaDownloaderInterface $downloader,
        private readonly InboundMediaStorageService $storage,
        private readonly AudioTranscriptionInterface $transcription,
        private readonly AiGatewayInterface $gateway,
        private readonly AIProviderInterface $provider,
        private readonly SalesContextService $salesContext,
        private readonly HumanHandoverService $handover,
    ) {}

    /**
     * Download and convert an inbound image into a catalog-grounded customer text turn.
     *
     * @return array{text: string, media: StoredMediaAsset, meta: array<string, mixed>, handover: bool}
     */
    public function processInboundImage(
        PlatformConnection $connection,
        Conversation $conversation,
        Business $business,
        string $providerMediaId,
        ?string $caption = null,
        ?string $providerMessageId = null,
    ): array {
        $asset = $this->downloader->downloadInboundMedia($connection, $providerMediaId, 'image');

        $meta = [
            'inbound_media' => array_merge($asset->toMetadata(), [
                'kind' => 'image',
                'provider_media_id' => $providerMediaId,
            ]),
        ];

        $supportsVision = (bool) config('ai.vision_enabled', false)
            && $this->provider->supportsVision();

        if (! $supportsVision) {
            $this->safeHandover(
                $conversation,
                HandoverReason::AiUncertain,
                'Customer sent an image; configured AI provider cannot process vision inputs.'
            );

            $text = 'Thanks for the photo. I cannot analyse images automatically right now, '
                .'so a teammate will review it shortly'
                .($caption ? ' (your note: '.mb_substr(trim($caption), 0, 200).').' : '.');

            return [
                'text' => $text,
                'media' => $asset,
                'meta' => array_merge($meta, [
                    'vision_unsupported' => true,
                    'customer_safe_limitation' => true,
                ]),
                'handover' => true,
            ];
        }

        try {
            $bytes = $this->storage->readBytes($asset);
            $context = $this->salesContext->buildForBusiness($business);
            $systemPrompt = InboundMediaPrompts::visionSystemPrompt($this->salesContext->renderPromptContext($context));
            $captionTrimmed = trim((string) $caption);
            $userMessage = InboundMediaPrompts::visionUserMessage($captionTrimmed);

            $result = $this->gateway->generate(new AiGatewayRequest(
                systemPrompt: $systemPrompt,
                userMessage: $userMessage,
                businessId: (int) $business->id,
                conversationId: (int) $conversation->id,
                options: [
                    'attachments' => [[
                        'type' => 'image',
                        'mime_type' => $asset->mimeType,
                        'base64' => base64_encode($bytes),
                    ]],
                ],
                replyKey: AiReplyKey::for($providerMessageId),
                purpose: 'vision',
            ));

            $interpretation = trim($result->text);
            if ($interpretation === '') {
                throw new AiGatewayException(
                    message: 'Vision interpretation was empty.',
                    outcome: AiRequestOutcome::InvalidResponse,
                    retryable: false,
                );
            }

            // Structured customer-facing text for ConversationManager — not a final reply.
            $text = InboundMediaPrompts::imageCustomerText($captionTrimmed !== '' ? $captionTrimmed : null, $interpretation);

            return [
                'text' => $text,
                'media' => $asset,
                'meta' => array_merge($meta, [
                    'vision_processed' => true,
                    'from_image_vision' => true,
                    'original_caption' => $captionTrimmed !== '' ? $captionTrimmed : null,
                    'image_interpretation' => $interpretation,
                    'ai_outcome' => 'success',
                ]),
                'handover' => false,
            ];
        } catch (MediaException|AiGatewayException $e) {
            if ($this->billingBlockCode($e) !== null) {
                return $this->billingBlocked($asset, $meta, $this->billingBlockCode($e));
            }

            Log::warning('inbound_image_analysis_failed', [
                'business_id' => $business->id,
                'conversation_id' => $conversation->id,
                'reason' => $e instanceof MediaException ? $e->reasonCode : $e->outcome->value,
                'error_class' => class_basename($e),
            ]);

            $this->safeHandover(
                $conversation,
                HandoverReason::ProviderFailure,
                'Inbound image analysis failed; staff review required.'
            );

            return [
                'text' => 'Thanks for the photo. I could not analyse it confidently, so a teammate will follow up shortly.',
                'media' => $asset,
                'meta' => array_merge($meta, [
                    'vision_failed' => true,
                    'failure_reason' => $e instanceof MediaException ? $e->reasonCode : $e->outcome->value,
                ]),
                'handover' => true,
            ];
        }
    }

    /**
     * @return array{text: string, media: StoredMediaAsset, meta: array<string, mixed>, handover: bool}
     */
    public function processInboundAudio(
        PlatformConnection $connection,
        Conversation $conversation,
        Business $business,
        string $providerMediaId,
        ?string $providerMessageId = null,
    ): array {
        $asset = $this->downloader->downloadInboundMedia($connection, $providerMediaId, 'audio');

        $meta = [
            'inbound_media' => array_merge($asset->toMetadata(), [
                'kind' => 'audio',
                'provider_media_id' => $providerMediaId,
            ]),
        ];

        if (! $this->transcription->isAvailable()) {
            $this->safeHandover(
                $conversation,
                HandoverReason::AiUncertain,
                'Customer sent a voice message; transcription is not configured.'
            );

            return [
                'text' => 'Thanks for the voice message. Automatic transcription is not available right now, so a teammate will listen and reply shortly.',
                'media' => $asset,
                'meta' => array_merge($meta, [
                    'transcription_unavailable' => true,
                ]),
                'handover' => true,
            ];
        }

        try {
            $result = $this->transcription->transcribe(
                $asset,
                (int) $business->id,
                (int) $conversation->id,
                AiReplyKey::for($providerMessageId),
            );
            if (! $result->success || trim($result->text) === '') {
                $this->safeHandover(
                    $conversation,
                    HandoverReason::AiUncertain,
                    'Voice message could not be transcribed intelligibly.'
                );

                return [
                    'text' => 'I could not understand the voice message clearly. A teammate will follow up shortly.',
                    'media' => $asset,
                    'meta' => array_merge($meta, [
                        'transcription_failed' => true,
                        'failure_reason' => $result->failureReason ?? 'empty',
                    ]),
                    'handover' => true,
                ];
            }

            return [
                'text' => trim($result->text),
                'media' => $asset,
                'meta' => array_merge($meta, [
                    'transcription' => [
                        'provider' => $result->provider,
                        'language' => $result->language,
                        'confidence' => $result->confidence,
                    ],
                    'from_audio_transcription' => true,
                ]),
                'handover' => false,
            ];
        } catch (MediaException $e) {
            if ($this->billingBlockCode($e) !== null) {
                return $this->billingBlocked($asset, $meta, $this->billingBlockCode($e));
            }

            $this->safeHandover(
                $conversation,
                HandoverReason::ProviderFailure,
                'Audio transcription failed.'
            );

            return [
                'text' => 'I could not process the voice message. A teammate will follow up shortly.',
                'media' => $asset,
                'meta' => array_merge($meta, [
                    'transcription_failed' => true,
                    'failure_reason' => $e->reasonCode,
                ]),
                'handover' => true,
            ];
        }
    }

    private function billingBlockCode(Throwable $e): ?string
    {
        $cause = $e instanceof AiGatewayException ? $e : $e->getPrevious();

        return $cause instanceof AiGatewayException ? $cause->billingBlockCode : null;
    }

    /**
     * Billing stopped the AI call: save the message quietly, with no reply and no handover.
     *
     * @param  array<string, mixed>  $meta
     * @return array{text: string, media: StoredMediaAsset, meta: array<string, mixed>, handover: bool}
     */
    private function billingBlocked(StoredMediaAsset $asset, array $meta, string $code): array
    {
        return [
            'text' => '',
            'media' => $asset,
            'meta' => array_merge($meta, [
                'ai_suppressed' => true,
                'ai_eligibility_blocked' => true,
                'ai_eligibility_code' => $code,
            ]),
            'handover' => false,
        ];
    }

    private function safeHandover(Conversation $conversation, HandoverReason $reason, string $note): void
    {
        try {
            if ($conversation->fresh()?->allowsAutomaticAiReplies()) {
                $this->handover->requestHandover($conversation->fresh(), $reason, note: $note);
            }
        } catch (Throwable) {
            // Handover failure must not break inbound persistence.
        }
    }
}

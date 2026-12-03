<?php

namespace App\Domain\Media\Services;

use App\Domain\AI\Contracts\AiGatewayInterface;
use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiGatewayRequest;
use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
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
            $systemPrompt = $this->visionSystemPrompt($this->salesContext->renderPromptContext($context));
            $userMessage = trim((string) $caption) !== ''
                ? 'Customer caption: '.trim((string) $caption)."\n\nPlease identify whether this matches any product in the business catalog and answer helpfully."
                : 'The customer sent a product photo. Identify whether it matches catalog items and answer helpfully. Never claim stock availability from the image alone.';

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
            ));

            $reply = trim($result->text);
            if ($reply === '') {
                throw new AiGatewayException(
                    message: 'Vision reply was empty.',
                    outcome: AiRequestOutcome::InvalidResponse,
                    retryable: false,
                );
            }

            return [
                'text' => $reply,
                'media' => $asset,
                'meta' => array_merge($meta, [
                    'vision_processed' => true,
                    'ai_outcome' => 'success',
                ]),
                'handover' => false,
            ];
        } catch (MediaException|AiGatewayException $e) {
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
            $result = $this->transcription->transcribe($asset, (int) $business->id);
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

    private function visionSystemPrompt(string $catalogBlock): string
    {
        return <<<PROMPT
You are Sellora's tenant sales assistant analysing a customer-sent product photo.

Rules:
- Ground answers only in the approved business catalog and knowledge below.
- Never invent products, prices, or stock levels.
- Never claim the image proves identity or availability when evidence is insufficient.
- If unsure, say so clearly and suggest a staff follow-up.
- Keep replies concise and customer-friendly.

{$catalogBlock}
PROMPT;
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

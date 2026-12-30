<?php

namespace App\Domain\Media\Services;

use App\Domain\AI\Contracts\AiGatewayInterface;
use App\Domain\AI\Data\AiGatewayRequest;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\AI\Services\PromptLoader;
use App\Domain\Media\Contracts\AudioTranscriptionInterface;
use App\Domain\Media\Data\StoredMediaAsset;
use App\Domain\Media\Data\TranscriptionResult;
use App\Domain\Media\Exceptions\MediaException;
use App\Domain\Media\Support\InboundMediaPrompts;

/**
 * Voice-note transcription through the shared AI gateway (telemetry, retries, metering).
 * Off by default; enable with AI_TRANSCRIPTION_DRIVER=gemini.
 */
class GeminiAudioTranscriptionService implements AudioTranscriptionInterface
{
    public function __construct(
        private readonly AiGatewayInterface $gateway,
        private readonly InboundMediaStorageService $storage,
        private readonly PromptLoader $prompts,
    ) {}

    public function name(): string
    {
        return 'gemini';
    }

    public function isAvailable(): bool
    {
        return filled(config('ai.gemini.api_key'));
    }

    public function transcribe(
        StoredMediaAsset $asset,
        ?int $businessId = null,
        ?int $conversationId = null,
        ?string $replyKey = null,
    ): TranscriptionResult {
        $mime = InboundMediaPrompts::geminiAudioMime($asset->mimeType);
        if ($mime === null) {
            return TranscriptionResult::failed($this->name(), 'unsupported_audio_format');
        }

        $maxDuration = (int) config('sellora.media.inbound_audio_max_duration_seconds', 120);
        if ($asset->durationSeconds !== null && $asset->durationSeconds > $maxDuration) {
            return TranscriptionResult::failed($this->name(), 'audio_too_long');
        }

        try {
            $result = $this->gateway->generate(new AiGatewayRequest(
                systemPrompt: $this->prompts->load('transcription', 'voice_note_v1'),
                userMessage: InboundMediaPrompts::TRANSCRIPTION_USER_MESSAGE,
                businessId: $businessId,
                conversationId: $conversationId,
                options: [
                    'attachments' => [[
                        'type' => 'audio',
                        'mime_type' => $mime,
                        'base64' => base64_encode($this->storage->readBytes($asset)),
                    ]],
                ],
                replyKey: $replyKey,
                purpose: 'transcription',
            ));
        } catch (AiGatewayException $e) {
            throw new MediaException(
                'Audio transcription failed.',
                reasonCode: 'transcription_'.$e->outcome->value,
                retryable: $e->isRetryable(),
                previous: $e,
            );
        }

        $transcript = InboundMediaPrompts::parseTranscript($result->text);

        return $transcript === null
            ? TranscriptionResult::failed($this->name(), 'unintelligible')
            : new TranscriptionResult(success: true, text: $transcript, provider: $this->name());
    }
}

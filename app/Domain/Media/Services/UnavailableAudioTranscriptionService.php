<?php

namespace App\Domain\Media\Services;

use App\Domain\Media\Contracts\AudioTranscriptionInterface;
use App\Domain\Media\Data\StoredMediaAsset;
use App\Domain\Media\Data\TranscriptionResult;
use App\Domain\Media\Exceptions\MediaException;

/**
 * Default production binding when no real transcription provider is configured.
 */
class UnavailableAudioTranscriptionService implements AudioTranscriptionInterface
{
    public function name(): string
    {
        return 'unavailable';
    }

    public function isAvailable(): bool
    {
        return false;
    }

    public function transcribe(
        StoredMediaAsset $asset,
        ?int $businessId = null,
        ?int $conversationId = null,
        ?string $replyKey = null,
    ): TranscriptionResult {
        throw new MediaException(
            'Audio transcription is not configured on this server.',
            reasonCode: 'transcription_unavailable',
            retryable: false,
        );
    }
}

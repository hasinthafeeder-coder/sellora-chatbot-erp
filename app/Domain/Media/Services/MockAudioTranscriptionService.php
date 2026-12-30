<?php

namespace App\Domain\Media\Services;

use App\Domain\Media\Contracts\AudioTranscriptionInterface;
use App\Domain\Media\Data\StoredMediaAsset;
use App\Domain\Media\Data\TranscriptionResult;
use App\Domain\Media\Exceptions\MediaException;

/**
 * Deterministic transcription stub for automated tests and local development.
 * Does not call external APIs. Configure via AI_TRANSCRIPTION_DRIVER=mock.
 */
class MockAudioTranscriptionService implements AudioTranscriptionInterface
{
    public function name(): string
    {
        return 'mock';
    }

    public function isAvailable(): bool
    {
        return true;
    }

    public function transcribe(
        StoredMediaAsset $asset,
        ?int $businessId = null,
        ?int $conversationId = null,
        ?string $replyKey = null,
    ): TranscriptionResult {
        if (! str_starts_with($asset->mimeType, 'audio/')) {
            throw MediaException::unsupportedMime($asset->mimeType);
        }

        $maxDuration = (int) config('sellora.media.inbound_audio_max_duration_seconds', 120);
        if ($asset->durationSeconds !== null && $asset->durationSeconds > $maxDuration) {
            return TranscriptionResult::failed($this->name(), 'audio_too_long');
        }

        // Deterministic content for tests: inspect a short sentinel in the stored path hash.
        $seed = $asset->sha256 ?? hash('sha256', $asset->path);
        if (str_starts_with($seed, '00')) {
            return TranscriptionResult::failed($this->name(), 'unintelligible');
        }

        return new TranscriptionResult(
            success: true,
            text: 'Do you have this product available?',
            provider: $this->name(),
            language: 'en',
            confidence: 0.92,
        );
    }
}

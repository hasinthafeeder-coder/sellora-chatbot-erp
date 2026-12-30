<?php

namespace App\Domain\Media\Contracts;

use App\Domain\Media\Data\StoredMediaAsset;
use App\Domain\Media\Data\TranscriptionResult;
use App\Domain\Media\Exceptions\MediaException;

/**
 * Speech-to-text abstraction. Production providers may be unavailable;
 * tests bind a deterministic mock. Never claim live transcription without config.
 */
interface AudioTranscriptionInterface
{
    public function name(): string;

    public function isAvailable(): bool;

    /**
     * @throws MediaException
     */
    public function transcribe(
        StoredMediaAsset $asset,
        ?int $businessId = null,
        ?int $conversationId = null,
        ?string $replyKey = null,
    ): TranscriptionResult;
}

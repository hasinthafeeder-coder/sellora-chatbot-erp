<?php

namespace App\Domain\Media\Data;

/**
 * Tenant-scoped media stored on a private disk.
 * Never log binary content or signed delivery URLs.
 */
final class StoredMediaAsset
{
    public function __construct(
        public readonly string $disk,
        public readonly string $path,
        public readonly string $mimeType,
        public readonly int $sizeBytes,
        public readonly ?string $originalExtension = null,
        public readonly ?string $sha256 = null,
        public readonly ?int $durationSeconds = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toMetadata(): array
    {
        return array_filter([
            'disk' => $this->disk,
            'path' => $this->path,
            'mime_type' => $this->mimeType,
            'size_bytes' => $this->sizeBytes,
            'extension' => $this->originalExtension,
            'sha256' => $this->sha256,
            'duration_seconds' => $this->durationSeconds,
        ], static fn ($value) => $value !== null && $value !== '');
    }
}

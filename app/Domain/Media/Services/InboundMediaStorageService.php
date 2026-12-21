<?php

namespace App\Domain\Media\Services;

use App\Domain\Media\Data\StoredMediaAsset;
use App\Domain\Media\Exceptions\MediaException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Private temporary storage for inbound chatbot media (images/audio).
 * Retention cleanup is intentional and path-only — never logs bytes.
 */
class InboundMediaStorageService
{
    public const DISK = 'inbound_chat_media';

    /**
     * @param  array{business_id: int, platform_connection_id: int, provider_media_id: string, mime: string, bytes: string, duration_seconds?: ?int}  $payload
     */
    /**
     * Normalize provider MIME types before allow-list checks.
     * Trims whitespace and strips parameters (e.g. `audio/ogg; codecs=opus` → `audio/ogg`).
     */
    public function normalizeMimeType(string $mime): string
    {
        $mime = strtolower(trim($mime));
        if ($mime === '') {
            return '';
        }

        $semicolon = strpos($mime, ';');
        if ($semicolon !== false) {
            $mime = trim(substr($mime, 0, $semicolon));
        }

        return $mime;
    }

    public function storeDownloaded(array $payload): StoredMediaAsset
    {
        $mime = $this->normalizeMimeType((string) ($payload['mime'] ?? ''));
        $bytes = (string) ($payload['bytes'] ?? '');
        $businessId = (int) ($payload['business_id'] ?? 0);
        $connectionId = (int) ($payload['platform_connection_id'] ?? 0);

        if ($businessId < 1 || $connectionId < 1) {
            throw MediaException::unauthorized();
        }

        if ($bytes === '') {
            throw MediaException::malformed();
        }

        $this->assertMimeAndSize($mime, strlen($bytes));

        $extension = $this->extensionForMime($mime);
        $path = sprintf(
            '%d/%d/%s.%s',
            $businessId,
            $connectionId,
            Str::uuid()->toString(),
            $extension,
        );

        Storage::disk(self::DISK)->put($path, $bytes);

        return new StoredMediaAsset(
            disk: self::DISK,
            path: $path,
            mimeType: $mime,
            sizeBytes: strlen($bytes),
            originalExtension: $extension,
            sha256: hash('sha256', $bytes),
            durationSeconds: isset($payload['duration_seconds']) ? (int) $payload['duration_seconds'] : null,
        );
    }

    public function readBytes(StoredMediaAsset $asset): string
    {
        if (! Storage::disk($asset->disk)->exists($asset->path)) {
            throw MediaException::unavailable('Stored media file is missing.');
        }

        $bytes = Storage::disk($asset->disk)->get($asset->path);
        if (! is_string($bytes) || $bytes === '') {
            throw MediaException::malformed();
        }

        return $bytes;
    }

    public function delete(StoredMediaAsset $asset): void
    {
        if (Storage::disk($asset->disk)->exists($asset->path)) {
            Storage::disk($asset->disk)->delete($asset->path);
        }
    }

    /**
     * Delete inbound media older than configured retention (hours).
     */
    public function purgeExpired(): int
    {
        $hours = max(1, (int) config('sellora.media.inbound_retention_hours', 72));
        $cutoff = now()->subHours($hours)->getTimestamp();
        $disk = Storage::disk(self::DISK);
        $deleted = 0;

        foreach ($disk->allFiles() as $path) {
            $modified = $disk->lastModified($path);
            if ($modified !== false && $modified < $cutoff) {
                $disk->delete($path);
                $deleted++;
            }
        }

        return $deleted;
    }

    public function assertMimeAndSize(string $mime, int $sizeBytes, string $kind = 'any'): void
    {
        $mime = $this->normalizeMimeType($mime);

        $allowed = match ($kind) {
            'image' => (array) config('sellora.media.inbound_image_mimes', []),
            'audio' => (array) config('sellora.media.inbound_audio_mimes', []),
            default => array_merge(
                (array) config('sellora.media.inbound_image_mimes', []),
                (array) config('sellora.media.inbound_audio_mimes', []),
            ),
        };

        if ($mime === '' || ! in_array($mime, $allowed, true)) {
            throw MediaException::unsupportedMime($mime);
        }

        $max = match ($kind) {
            'image' => (int) config('sellora.media.inbound_image_max_bytes', 5_242_880),
            'audio' => (int) config('sellora.media.inbound_audio_max_bytes', 16_777_216),
            default => max(
                (int) config('sellora.media.inbound_image_max_bytes', 5_242_880),
                (int) config('sellora.media.inbound_audio_max_bytes', 16_777_216),
            ),
        };

        if ($sizeBytes < 1 || $sizeBytes > $max) {
            throw MediaException::oversized($max);
        }
    }

    public function kindForMime(string $mime): ?string
    {
        $mime = $this->normalizeMimeType($mime);
        if (in_array($mime, (array) config('sellora.media.inbound_image_mimes', []), true)) {
            return 'image';
        }
        if (in_array($mime, (array) config('sellora.media.inbound_audio_mimes', []), true)) {
            return 'audio';
        }

        return null;
    }

    private function extensionForMime(string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'audio/ogg' => 'ogg',
            'audio/mpeg' => 'mp3',
            'audio/mp4', 'audio/aac' => 'm4a',
            'audio/amr' => 'amr',
            'audio/wav', 'audio/x-wav' => 'wav',
            default => 'bin',
        };
    }
}

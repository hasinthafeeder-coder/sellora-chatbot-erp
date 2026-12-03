<?php

namespace App\Domain\Media\Contracts;

use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Media\Data\StoredMediaAsset;
use App\Domain\Media\Exceptions\MediaException;

/**
 * Downloads inbound provider media using authenticated connection credentials.
 * Never fetch arbitrary customer-supplied URLs.
 */
interface ProviderMediaDownloaderInterface
{
    /**
     * @throws MediaException
     */
    public function downloadInboundMedia(
        PlatformConnection $connection,
        string $providerMediaId,
        string $expectedKind,
    ): StoredMediaAsset;
}

<?php

namespace App\Console\Commands;

use App\Domain\Media\Services\InboundMediaStorageService;
use Illuminate\Console\Command;

/**
 * Deletes expired inbound chatbot media from the private disk.
 */
class PurgeInboundChatMediaCommand extends Command
{
    protected $signature = 'sellora:purge-inbound-chat-media';

    protected $description = 'Purge expired inbound chatbot media from private storage';

    public function handle(InboundMediaStorageService $storage): int
    {
        $deleted = $storage->purgeExpired();
        $this->info("Purged {$deleted} inbound media file(s).");

        return self::SUCCESS;
    }
}

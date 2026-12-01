<?php

namespace App\Domain\Chatbot\Jobs;

use App\Domain\Chatbot\Integrations\Meta\PageMessaging\MetaPageMessagingOutboundDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Async Messenger/Instagram Page Messaging outbound send.
 */
class DispatchMetaPageOutboundMessage implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $messageId) {}

    public function handle(MetaPageMessagingOutboundDispatcher $dispatcher): void
    {
        $dispatcher->dispatchNow($this->messageId);
    }

    public function failed(?\Throwable $e): void
    {
        Log::warning('meta_page_outbound_job_failed', [
            'message_id' => $this->messageId,
            'error' => $e ? mb_substr($e->getMessage(), 0, 200) : null,
        ]);
    }
}

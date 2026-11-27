<?php

namespace App\Domain\Chatbot\Jobs;

use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppOutboundDispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;

/**
 * Async WhatsApp outbound send. Never runs inside the public webhook HTTP request.
 */
class DispatchWhatsAppOutboundMessage implements ShouldQueue
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * Single attempt after queued → submitted. Ambiguous provider failures become
     * action_required rather than blind automatic resends.
     */
    public int $tries = 1;

    public function __construct(public readonly int $messageId) {}

    public function handle(WhatsAppOutboundDispatcher $dispatcher): void
    {
        $dispatcher->dispatchNow($this->messageId);
    }

    public function failed(?\Throwable $e): void
    {
        Log::warning('whatsapp_outbound_job_failed', [
            'message_id' => $this->messageId,
            'error' => $e ? mb_substr($e->getMessage(), 0, 200) : null,
        ]);
    }
}

<?php

/**
 * Concurrent WhatsApp inbound AI recovery worker for PostgreSQL tests.
 *
 * Args: webhook_event_id, reply_text, sleep_ms
 *
 * Binds a deterministic AI provider and fakes WhatsApp Cloud API HTTP.
 * Does not require live Gemini or Meta credentials.
 */

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\Chatbot\Integrations\Services\MetaWebhookIngestService;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppInboundProcessor;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$webhookEventId = (int) ($argv[1] ?? 0);
$replyText = (string) ($argv[2] ?? 'Concurrent recovered reply');
$sleepMs = max(0, (int) ($argv[3] ?? 150));

if ($webhookEventId < 1) {
    fwrite(STDERR, "usage: whatsapp_inbound_ai_recovery_concurrency_worker.php <webhook_event_id> [reply_text] [sleep_ms]\n");
    exit(2);
}

Http::fake([
    'graph.facebook.com/*' => Http::response([
        'messaging_product' => 'whatsapp',
        'messages' => [['id' => 'wamid.OUT_CONC_'.getmypid()]],
    ], 200),
]);

$app->instance(AIProviderInterface::class, new class($replyText, $sleepMs) implements AIProviderInterface
{
    public function __construct(
        private readonly string $replyText,
        private readonly int $sleepMs,
    ) {}

    public function name(): string
    {
        return 'gemini';
    }

    public function generate(string $systemPrompt, string $userMessage, array $options = []): string
    {
        return $this->complete($systemPrompt, $userMessage, $options)->text;
    }

    public function complete(string $systemPrompt, string $userMessage, array $options = []): AiProviderResponse
    {
        if ($this->sleepMs > 0) {
            usleep($this->sleepMs * 1000);
        }

        return new AiProviderResponse(
            text: $this->replyText,
            provider: 'gemini',
            model: (string) config('ai.gemini.model', 'gemini-3.6-flash'),
            usage: AiTokenUsage::unavailable(),
        );
    }
});

$app->call([new ProcessPlatformWebhookEvent($webhookEventId), 'handle']);

fwrite(STDOUT, "ok webhook_event_id={$webhookEventId} pid=".getmypid()."\n");
exit(0);

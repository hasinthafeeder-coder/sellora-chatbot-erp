<?php

namespace App\Http\Controllers\Integrations;

use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\MetaWebhookVerifier;
use App\Domain\Chatbot\Integrations\Services\MetaWebhookIngestService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Official Meta webhook verification + durable ingest endpoint.
 *
 * GET: hub challenge verification.
 * POST: signature validation on raw body, then durable accept before 200.
 */
class MetaWebhookController extends Controller
{
    public function __construct(
        private readonly MetaWebhookVerifier $verifier,
        private readonly MetaWebhookIngestService $ingest,
    ) {}

    public function verify(Request $request): Response
    {
        $challenge = $this->verifier->verifyChallenge(
            $request->query('hub_mode') ?? $request->query('hub.mode'),
            $request->query('hub_verify_token') ?? $request->query('hub.verify_token'),
            $request->query('hub_challenge') ?? $request->query('hub.challenge'),
        );

        if ($challenge === null) {
            return response('Forbidden', 403);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request): Response
    {
        $rawBody = $request->getContent();
        $signature = $request->header('X-Hub-Signature-256');

        if (! $this->verifier->signatureIsValid($signature, $rawBody)) {
            return response('Invalid signature', 403);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            return response('Malformed JSON', 400);
        }

        $platform = $this->detectPlatform($payload);

        try {
            $this->ingest->accept($platform, $payload, [
                'x-hub-signature-256' => $signature ? 'present' : 'missing',
                'user-agent' => substr((string) $request->userAgent(), 0, 120),
            ]);
        } catch (Throwable $e) {
            Log::warning('meta_webhook_accept_failed', [
                'platform' => $platform->value,
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);

            // Do not ack — Meta should retry until durable accept succeeds.
            return response('Accept failed', 503);
        }

        return response('EVENT_RECEIVED', 200);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function detectPlatform(array $payload): PlatformIdentifier
    {
        $object = (string) ($payload['object'] ?? '');

        return match ($object) {
            'whatsapp_business_account' => PlatformIdentifier::WhatsappBusiness,
            'page' => PlatformIdentifier::FacebookMessenger,
            'instagram' => PlatformIdentifier::Instagram,
            default => PlatformIdentifier::WhatsappBusiness,
        };
    }
}

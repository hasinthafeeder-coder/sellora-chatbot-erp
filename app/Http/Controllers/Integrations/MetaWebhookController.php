<?php

namespace App\Http\Controllers\Integrations;

use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\MetaWebhookVerifier;
use App\Domain\Chatbot\Integrations\Services\MetaWebhookIngestService;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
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
        $correlationId = (string) Str::uuid();
        $mode = $request->query('hub_mode') ?? $request->query('hub.mode');
        $tokenPresent = filled($request->query('hub_verify_token') ?? $request->query('hub.verify_token'));

        Log::info('meta_webhook_verify_received', [
            'correlation_id' => $correlationId,
            'hub_mode' => is_string($mode) ? $mode : null,
            'verify_token_present' => $tokenPresent,
            'challenge_present' => filled($request->query('hub_challenge') ?? $request->query('hub.challenge')),
            'verify_token_configured' => filled(config('meta.webhook_verify_token')),
        ]);

        $challenge = $this->verifier->verifyChallenge(
            is_string($mode) ? $mode : null,
            $request->query('hub_verify_token') ?? $request->query('hub.verify_token'),
            $request->query('hub_challenge') ?? $request->query('hub.challenge'),
        );

        if ($challenge === null) {
            Log::warning('meta_webhook_verify_rejected', [
                'correlation_id' => $correlationId,
                'hub_mode' => is_string($mode) ? $mode : null,
                'verify_token_present' => $tokenPresent,
                'verify_token_configured' => filled(config('meta.webhook_verify_token')),
            ]);

            return response('Forbidden', 403);
        }

        Log::info('meta_webhook_verify_accepted', [
            'correlation_id' => $correlationId,
        ]);

        return response($challenge, 200)->header('Content-Type', 'text/plain');
    }

    public function receive(Request $request): Response
    {
        $correlationId = (string) Str::uuid();
        $rawBody = $request->getContent();
        $signature = $request->header('X-Hub-Signature-256');
        $bodyBytes = strlen($rawBody);

        Log::info('meta_webhook_received', [
            'correlation_id' => $correlationId,
            'content_length' => $bodyBytes,
            'signature_header' => filled($signature) ? 'present' : 'missing',
            'user_agent' => substr((string) $request->userAgent(), 0, 120),
        ]);

        $signatureResult = $this->verifier->validateSignature($signature, $rawBody);

        Log::info('meta_webhook_signature_result', [
            'correlation_id' => $correlationId,
            'ok' => $signatureResult['ok'],
            'reason' => $signatureResult['reason'],
            'content_length' => $bodyBytes,
        ]);

        if (! $signatureResult['ok']) {
            Log::warning('meta_webhook_signature_rejected', [
                'correlation_id' => $correlationId,
                'reason' => $signatureResult['reason'],
            ]);

            return response('Invalid signature', 403);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload)) {
            Log::warning('meta_webhook_malformed_json', [
                'correlation_id' => $correlationId,
                'content_length' => $bodyBytes,
            ]);

            return response('Malformed JSON', 400);
        }

        $platform = $this->detectPlatform($payload);
        if ($platform === null) {
            // Signed by Meta but not a messaging object we handle (e.g. permissions, user).
            // Acknowledge so Meta does not retry or disable the subscription; never persist
            // or route it to a messaging processor.
            Log::info('meta_webhook_unsupported_object_ignored', [
                'correlation_id' => $correlationId,
                'object' => mb_substr((string) (is_scalar($payload['object'] ?? null) ? $payload['object'] : ''), 0, 64),
            ]);

            return response('EVENT_IGNORED', 200);
        }

        $phoneNumberId = $this->extractPhoneNumberId($payload);
        $hasMessages = $this->payloadHasWhatsAppMessages($payload);
        $hasStatuses = $this->payloadHasWhatsAppStatuses($payload);

        Log::info('meta_webhook_payload_classified', [
            'correlation_id' => $correlationId,
            'platform' => $platform->value,
            'object' => (string) ($payload['object'] ?? ''),
            'phone_number_id' => $phoneNumberId,
            'has_messages' => $hasMessages,
            'has_statuses' => $hasStatuses,
            'entry_count' => is_array($payload['entry'] ?? null) ? count($payload['entry']) : 0,
        ]);

        try {
            $result = $this->ingest->accept($platform, $payload, [
                'x-hub-signature-256' => $signature ? 'present' : 'missing',
                'user-agent' => substr((string) $request->userAgent(), 0, 120),
                'correlation_id' => $correlationId,
            ]);
        } catch (Throwable $e) {
            Log::warning('meta_webhook_accept_failed', [
                'correlation_id' => $correlationId,
                'platform' => $platform->value,
                'phone_number_id' => $phoneNumberId,
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);

            // Do not ack — Meta should retry until durable accept succeeds.
            return response('Accept failed', 503);
        }

        Log::info('meta_webhook_accepted', [
            'correlation_id' => $correlationId,
            'platform' => $platform->value,
            'phone_number_id' => $phoneNumberId,
            'webhook_event_id' => $result['event']->id,
            'business_id' => $result['event']->business_id,
            'platform_connection_id' => $result['event']->platform_connection_id,
            'duplicate' => $result['duplicate'],
            'dedupe_key' => $result['event']->dedupe_key,
            'has_messages' => $hasMessages,
            'has_statuses' => $hasStatuses,
        ]);

        return response('EVENT_RECEIVED', 200);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function detectPlatform(array $payload): ?PlatformIdentifier
    {
        $object = $payload['object'] ?? null;

        return is_string($object) ? PlatformIdentifier::fromMetaWebhookObject($object) : null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function extractPhoneNumberId(array $payload): ?string
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change)) {
                    continue;
                }
                $phoneNumberId = data_get($change, 'value.metadata.phone_number_id');
                if (filled($phoneNumberId)) {
                    return (string) $phoneNumberId;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadHasWhatsAppMessages(array $payload): bool
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change)) {
                    continue;
                }
                $messages = data_get($change, 'value.messages');
                if (is_array($messages) && $messages !== []) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadHasWhatsAppStatuses(array $payload): bool
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change)) {
                    continue;
                }
                $statuses = data_get($change, 'value.statuses');
                if (is_array($statuses) && $statuses !== []) {
                    return true;
                }
            }
        }

        return false;
    }
}

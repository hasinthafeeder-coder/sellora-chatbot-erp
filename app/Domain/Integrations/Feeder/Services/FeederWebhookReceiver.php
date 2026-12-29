<?php

namespace App\Domain\Integrations\Feeder\Services;

use App\Domain\Integrations\Feeder\Enums\FeederWebhookEventStatus;
use App\Domain\Integrations\Feeder\Enums\FeederWebhookEventType;
use App\Domain\Integrations\Feeder\Jobs\ProcessFeederWebhookEvent;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Integrations\Feeder\Models\FeederWebhookEvent;
use App\Domain\Integrations\Feeder\Support\FeederCanonicalRequest;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Authenticates and durably stores inbound Feeder webhook events, then queues
 * processing. Contract: SELLORA_STAGE_4_DELIVERY_OUTCOMES_SPEC_V1 §5.4.
 *
 * The business is resolved only from the verified connection (grant uuid +
 * grant token); business identifiers in the body are ignored. Unauthenticated
 * requests are never persisted. Logs carry ids and reason codes only.
 */
class FeederWebhookReceiver
{
    private const ISO_8601_WITH_OFFSET = '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d{1,6})?)?(Z|[+-]\d{2}:\d{2})$/';

    /**
     * @param  array<string, ?string>  $headers  lower-case header name => value
     * @return array{status: int, body: array<string, mixed>}
     */
    public function receive(string $method, string $pathWithQuery, string $rawBody, array $headers): array
    {
        $clientId = (string) config('feeder.client_id');
        $secret = $this->signingSecret();

        if (! config('feeder.webhook_enabled') || $clientId === '' || $secret === null) {
            return ['status' => 404, 'body' => ['error' => 'not_found']];
        }

        $failure = $this->authenticate($method, $pathWithQuery, $rawBody, $headers, $clientId, $secret);
        if ($failure !== null) {
            return $this->unauthorized($failure);
        }

        $payload = json_decode($rawBody, true);
        if (! is_array($payload) || array_is_list($payload)) {
            return ['status' => 422, 'body' => ['error' => 'invalid_payload', 'fields' => ['body']]];
        }

        $validator = Validator::make($payload, [
            'event_id' => ['required', 'string', 'max:191', 'regex:/^[A-Za-z0-9._:\-]+$/'],
            'event_type' => ['required', 'string', Rule::in(FeederWebhookEventType::values())],
            'grant_uuid' => ['required', 'string', 'max:64'],
            'occurred_at' => ['required', 'string', 'regex:'.self::ISO_8601_WITH_OFFSET, 'date'],
            'order_reference' => ['required', 'string', 'regex:/^#?[1-9][0-9]{0,17}$/'],
            'lines' => ['sometimes', 'array', 'min:1', 'max:200'],
            'lines.*.order_item_id' => ['required', 'integer', 'min:1'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:1000000'],
            'reason' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        if ($validator->fails()) {
            return ['status' => 422, 'body' => ['error' => 'invalid_payload', 'fields' => array_keys($validator->errors()->messages())]];
        }

        $connection = FeederConnection::query()->where('grant_uuid', (string) $payload['grant_uuid'])->first();
        $grantHeader = (string) ($headers['x-feeder-grant'] ?? '');

        if ($connection === null
            || ! $connection->isTechnicallyConnected()
            || $grantHeader === ''
            || ! hash_equals((string) $connection->grant_token, $grantHeader)) {
            return $this->unauthorized('grant_invalid');
        }

        if (! $connection->isGrantUsable()) {
            return $this->unauthorized('grant_expired');
        }

        return $this->store($connection, $payload, hash('sha256', $rawBody));
    }

    /**
     * Production requires a dedicated FEEDER_WEBHOOK_SECRET that differs from the
     * outbound client secret; there is no fallback. Other environments may fall
     * back to the client secret for local development.
     */
    private function signingSecret(): ?string
    {
        $webhookSecret = (string) config('feeder.webhook_secret');
        $clientSecret = (string) config('feeder.client_secret');

        if (app()->environment('production')) {
            if ($webhookSecret === '' || ($clientSecret !== '' && hash_equals($clientSecret, $webhookSecret))) {
                if (config('feeder.webhook_enabled')) {
                    Log::error('feeder.webhook.misconfigured', ['reason' => 'dedicated_secret_required']);
                }

                return null;
            }

            return $webhookSecret;
        }

        $secret = $webhookSecret !== '' ? $webhookSecret : $clientSecret;

        return $secret === '' ? null : $secret;
    }

    /**
     * @param  array<string, ?string>  $headers
     */
    private function authenticate(string $method, string $pathWithQuery, string $rawBody, array $headers, string $clientId, string $secret): ?string
    {
        $providedClient = (string) ($headers['x-feeder-client-id'] ?? '');
        $timestamp = (string) ($headers['x-feeder-timestamp'] ?? '');
        $nonce = (string) ($headers['x-feeder-nonce'] ?? '');
        $signature = strtolower((string) ($headers['x-feeder-signature'] ?? ''));

        if ($providedClient === '' || ! hash_equals($clientId, $providedClient)) {
            return 'client_mismatch';
        }

        $tolerance = (int) config('feeder.webhook_timestamp_tolerance_seconds', 300);
        if (! ctype_digit($timestamp) || abs(now()->getTimestamp() - (int) $timestamp) > $tolerance) {
            return 'timestamp_out_of_window';
        }

        if (preg_match('/^[A-Za-z0-9_\-]{16,128}$/', $nonce) !== 1) {
            return 'nonce_invalid';
        }

        if (preg_match('/^[a-f0-9]{64}$/', $signature) !== 1) {
            return 'signature_invalid';
        }

        $expected = FeederCanonicalRequest::sign(
            $secret,
            FeederCanonicalRequest::build($timestamp, $nonce, $method, $pathWithQuery, $rawBody),
        );

        if (! FeederCanonicalRequest::signaturesMatch($expected, $signature)) {
            return 'signature_invalid';
        }

        $inserted = DB::table('feeder_webhook_nonces')->insertOrIgnore([
            'nonce_hash' => hash('sha256', $clientId.'|'.$nonce),
            'expires_at' => now()->addSeconds($tolerance * 2),
            'created_at' => now(),
        ]);

        if ($inserted === 0) {
            return 'nonce_replayed';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{status: int, body: array<string, mixed>}
     */
    private function store(FeederConnection $connection, array $payload, string $payloadHash): array
    {
        $eventId = (string) $payload['event_id'];

        $existing = $this->find($connection, $eventId);
        if ($existing !== null) {
            return $this->duplicate($existing, $payloadHash);
        }

        try {
            $event = FeederWebhookEvent::query()->create([
                'feeder_connection_id' => $connection->id,
                'business_id' => $connection->business_id,
                'external_event_id' => $eventId,
                'event_type' => (string) $payload['event_type'],
                'status' => FeederWebhookEventStatus::Accepted->value,
                'order_reference' => ltrim((string) $payload['order_reference'], '#'),
                'payload' => $this->allowListed($payload),
                'payload_hash' => $payloadHash,
                'received_at' => now(),
            ]);
        } catch (UniqueConstraintViolationException) {
            $existing = $this->find($connection, $eventId);

            return $existing !== null
                ? $this->duplicate($existing, $payloadHash)
                : ['status' => 503, 'body' => ['error' => 'retry_later']];
        }

        Log::info('feeder.webhook.accepted', [
            'feeder_webhook_event_id' => $event->id,
            'feeder_connection_id' => $connection->id,
            'business_id' => $connection->business_id,
            'event_type' => $event->event_type,
        ]);

        ProcessFeederWebhookEvent::dispatch((int) $event->id);

        return ['status' => 202, 'body' => ['status' => 'accepted']];
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function duplicate(FeederWebhookEvent $existing, string $payloadHash): array
    {
        if (! hash_equals((string) $existing->payload_hash, $payloadHash)) {
            Log::warning('feeder.webhook.event_id_conflict', [
                'feeder_webhook_event_id' => $existing->id,
                'feeder_connection_id' => $existing->feeder_connection_id,
            ]);

            return ['status' => 409, 'body' => ['error' => 'event_id_conflict']];
        }

        return ['status' => 202, 'body' => ['status' => 'duplicate']];
    }

    private function find(FeederConnection $connection, string $eventId): ?FeederWebhookEvent
    {
        return FeederWebhookEvent::query()
            ->where('feeder_connection_id', $connection->id)
            ->where('external_event_id', $eventId)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function allowListed(array $payload): array
    {
        $safe = [
            'event_id' => (string) $payload['event_id'],
            'event_type' => (string) $payload['event_type'],
            'occurred_at' => (string) $payload['occurred_at'],
            'order_reference' => (string) $payload['order_reference'],
        ];

        if (isset($payload['lines']) && is_array($payload['lines'])) {
            $safe['lines'] = array_map(static fn (array $line): array => [
                'order_item_id' => (int) $line['order_item_id'],
                'quantity' => (int) $line['quantity'],
            ], array_values($payload['lines']));
        }

        foreach (['reason', 'note'] as $field) {
            if (isset($payload[$field]) && is_string($payload[$field]) && trim($payload[$field]) !== '') {
                $safe[$field] = trim($payload[$field]);
            }
        }

        return $safe;
    }

    /**
     * @return array{status: int, body: array<string, mixed>}
     */
    private function unauthorized(string $reason): array
    {
        Log::warning('feeder.webhook.unauthorized', ['reason' => $reason]);

        return ['status' => 401, 'body' => ['error' => 'unauthorized']];
    }
}

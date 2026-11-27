<?php

namespace App\Domain\Chatbot\Integrations\Meta;

/**
 * Official Meta webhook verification helpers.
 *
 * GET: hub.verify_token challenge.
 * POST: HMAC-SHA256 of raw body with app secret vs X-Hub-Signature-256.
 */
class MetaWebhookVerifier
{
    public function verifyChallenge(?string $mode, ?string $token, ?string $challenge): ?string
    {
        $expected = (string) config('meta.webhook_verify_token');

        if ($expected === '' || $mode !== 'subscribe' || ! is_string($token) || $token === '') {
            return null;
        }

        if (! hash_equals($expected, $token)) {
            return null;
        }

        return is_string($challenge) ? $challenge : null;
    }

    public function signatureIsValid(?string $signatureHeader, string $rawBody): bool
    {
        $appSecret = (string) config('meta.app_secret');

        if ($appSecret === '' || ! is_string($signatureHeader) || $signatureHeader === '') {
            return false;
        }

        if (! str_starts_with($signatureHeader, 'sha256=')) {
            return false;
        }

        $provided = substr($signatureHeader, strlen('sha256='));
        $expected = hash_hmac('sha256', $rawBody, $appSecret);

        return hash_equals($expected, $provided);
    }
}

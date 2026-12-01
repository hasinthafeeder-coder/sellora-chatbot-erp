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
    public const SIGNATURE_VALID = 'valid';

    public const SIGNATURE_SECRET_MISSING = 'app_secret_not_configured';

    public const SIGNATURE_HEADER_MISSING = 'signature_header_missing';

    public const SIGNATURE_HEADER_MALFORMED = 'signature_header_malformed';

    public const SIGNATURE_MISMATCH = 'signature_mismatch';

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

    /**
     * @return array{ok: bool, reason: string}
     */
    public function validateSignature(?string $signatureHeader, string $rawBody): array
    {
        $appSecret = (string) config('meta.app_secret');

        if ($appSecret === '') {
            return ['ok' => false, 'reason' => self::SIGNATURE_SECRET_MISSING];
        }

        if (! is_string($signatureHeader) || $signatureHeader === '') {
            return ['ok' => false, 'reason' => self::SIGNATURE_HEADER_MISSING];
        }

        if (! str_starts_with($signatureHeader, 'sha256=')) {
            return ['ok' => false, 'reason' => self::SIGNATURE_HEADER_MALFORMED];
        }

        $provided = substr($signatureHeader, strlen('sha256='));
        $expected = hash_hmac('sha256', $rawBody, $appSecret);

        if (! hash_equals($expected, $provided)) {
            return ['ok' => false, 'reason' => self::SIGNATURE_MISMATCH];
        }

        return ['ok' => true, 'reason' => self::SIGNATURE_VALID];
    }

    public function signatureIsValid(?string $signatureHeader, string $rawBody): bool
    {
        return $this->validateSignature($signatureHeader, $rawBody)['ok'];
    }

    /**
     * Platform-level readiness for Meta inbound webhooks (no secret values exposed).
     *
     * @return array{
     *     ready: bool,
     *     app_secret_configured: bool,
     *     verify_token_configured: bool,
     *     callback_path: string
     * }
     */
    public function inboundReadiness(): array
    {
        $secretConfigured = filled(config('meta.app_secret'));
        $verifyConfigured = filled(config('meta.webhook_verify_token'));

        return [
            'ready' => $secretConfigured && $verifyConfigured,
            'app_secret_configured' => $secretConfigured,
            'verify_token_configured' => $verifyConfigured,
            'callback_path' => '/integrations/meta/webhook',
        ];
    }
}

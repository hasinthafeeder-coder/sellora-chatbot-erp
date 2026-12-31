<?php

namespace App\Domain\Chatbot\Integrations\Meta;

/**
 * Parses Meta signed_request payloads used by deauthorize and data-deletion callbacks.
 *
 * Official format: base64url(signature) + "." + base64url(payload JSON).
 * HMAC-SHA256 is computed over the encoded payload with the app secret.
 *
 * @see https://developers.facebook.com/documentation/development/create-an-app/app-dashboard/data-deletion-callback
 */
class MetaSignedRequestVerifier
{
    public const REASON_VALID = 'valid';

    public const REASON_SECRET_MISSING = 'app_secret_not_configured';

    public const REASON_MISSING = 'signed_request_missing';

    public const REASON_MALFORMED = 'signed_request_malformed';

    public const REASON_ALGORITHM = 'algorithm_unsupported';

    public const REASON_SIGNATURE = 'signature_mismatch';

    public const REASON_EXPIRED = 'signed_request_expired';

    public const REASON_USER_MISSING = 'user_id_missing';

    /**
     * @return array{ok: bool, reason: string, user_id: ?string, payload: ?array<string, mixed>}
     */
    public function parse(?string $signedRequest): array
    {
        $appSecret = (string) config('meta.app_secret');

        if ($appSecret === '') {
            return $this->fail(self::REASON_SECRET_MISSING);
        }

        if (! is_string($signedRequest) || trim($signedRequest) === '') {
            return $this->fail(self::REASON_MISSING);
        }

        $parts = explode('.', $signedRequest, 2);
        if (count($parts) !== 2 || $parts[0] === '' || $parts[1] === '') {
            return $this->fail(self::REASON_MALFORMED);
        }

        [$encodedSignature, $encodedPayload] = $parts;
        $signature = $this->base64UrlDecode($encodedSignature);
        $payloadJson = $this->base64UrlDecode($encodedPayload);

        if ($signature === null || $payloadJson === null) {
            return $this->fail(self::REASON_MALFORMED);
        }

        $payload = json_decode($payloadJson, true);
        if (! is_array($payload)) {
            return $this->fail(self::REASON_MALFORMED);
        }

        $algorithm = strtoupper((string) ($payload['algorithm'] ?? ''));
        if ($algorithm !== 'HMAC-SHA256') {
            return $this->fail(self::REASON_ALGORITHM);
        }

        $expected = hash_hmac('sha256', $encodedPayload, $appSecret, true);
        if (! hash_equals($expected, $signature)) {
            return $this->fail(self::REASON_SIGNATURE);
        }

        if (isset($payload['expires']) && is_numeric($payload['expires']) && (int) $payload['expires'] < time()) {
            return $this->fail(self::REASON_EXPIRED);
        }

        $userId = trim((string) ($payload['user_id'] ?? ''));
        if ($userId === '' || ! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $userId)) {
            return $this->fail(self::REASON_USER_MISSING);
        }

        return [
            'ok' => true,
            'reason' => self::REASON_VALID,
            'user_id' => $userId,
            'payload' => $payload,
        ];
    }

    /**
     * @return array{ok: bool, reason: string, user_id: ?string, payload: ?array<string, mixed>}
     */
    private function fail(string $reason): array
    {
        return [
            'ok' => false,
            'reason' => $reason,
            'user_id' => null,
            'payload' => null,
        ];
    }

    private function base64UrlDecode(string $input): ?string
    {
        $remainder = strlen($input) % 4;
        if ($remainder > 0) {
            $input .= str_repeat('=', 4 - $remainder);
        }

        $decoded = base64_decode(strtr($input, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}

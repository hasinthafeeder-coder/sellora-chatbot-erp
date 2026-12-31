<?php

namespace Tests\Unit\Integrations;

use App\Domain\Chatbot\Integrations\Meta\MetaSignedRequestVerifier;
use Tests\TestCase;

class MetaSignedRequestVerifierTest extends TestCase
{
    private const SECRET = 'test-app-secret';

    protected function setUp(): void
    {
        parent::setUp();

        config(['meta.app_secret' => self::SECRET]);
    }

    public function test_valid_signed_request_returns_user_id(): void
    {
        $parsed = app(MetaSignedRequestVerifier::class)->parse($this->sign([
            'algorithm' => 'HMAC-SHA256',
            'issued_at' => time(),
            'user_id' => '218471',
        ]));

        $this->assertTrue($parsed['ok']);
        $this->assertSame('218471', $parsed['user_id']);
    }

    public function test_tampered_payload_is_rejected(): void
    {
        $signed = $this->sign([
            'algorithm' => 'HMAC-SHA256',
            'user_id' => '218471',
        ]);
        [$sig, $payload] = explode('.', $signed, 2);
        $tampered = $sig.'.'.$this->base64UrlEncode(json_encode([
            'algorithm' => 'HMAC-SHA256',
            'user_id' => '999999',
        ], JSON_THROW_ON_ERROR));

        $parsed = app(MetaSignedRequestVerifier::class)->parse($tampered);

        $this->assertFalse($parsed['ok']);
        $this->assertSame(MetaSignedRequestVerifier::REASON_SIGNATURE, $parsed['reason']);
        unset($payload);
    }

    public function test_missing_secret_fails_closed(): void
    {
        config(['meta.app_secret' => '']);

        $parsed = app(MetaSignedRequestVerifier::class)->parse($this->sign([
            'algorithm' => 'HMAC-SHA256',
            'user_id' => '218471',
        ]));

        $this->assertFalse($parsed['ok']);
        $this->assertSame(MetaSignedRequestVerifier::REASON_SECRET_MISSING, $parsed['reason']);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function sign(array $payload): string
    {
        $encodedPayload = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = hash_hmac('sha256', $encodedPayload, self::SECRET, true);

        return $this->base64UrlEncode($signature).'.'.$encodedPayload;
    }

    private function base64UrlEncode(string $input): string
    {
        return rtrim(strtr(base64_encode($input), '+/', '-_'), '=');
    }
}

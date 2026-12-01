<?php

namespace Tests\Unit\Integrations;

use App\Domain\Integrations\Feeder\Support\FeederCanonicalRequest;
use PHPUnit\Framework\TestCase;

/**
 * Independent oracle for Feeder HMAC canonicalization (DESIGN §21.3).
 */
class FeederCanonicalRequestTest extends TestCase
{
    public function test_canonical_string_matches_verified_feeder_format(): void
    {
        $canonical = FeederCanonicalRequest::build(
            '1732780800',
            '4f3c2b1a0d9e8f77',
            'get',
            '/api/integration/v1/company',
            '',
        );

        $expectedBodyHash = hash('sha256', '');

        $this->assertSame(
            "1732780800\n4f3c2b1a0d9e8f77\nGET\n/api/integration/v1/company\n{$expectedBodyHash}",
            $canonical
        );
    }

    public function test_hmac_signature_is_hex_hmac_sha256_of_canonical(): void
    {
        $secret = 'iks_'.str_repeat('ab', 32);
        $canonical = FeederCanonicalRequest::build(
            '1732780800',
            'nonce-1',
            'POST',
            '/api/integration/v1/grants/revoke',
            '{"reason":"offboard"}',
        );

        $expected = hash_hmac('sha256', $canonical, $secret);

        $this->assertSame($expected, FeederCanonicalRequest::sign($secret, $canonical));
        $this->assertTrue(FeederCanonicalRequest::signaturesMatch($expected, $expected));
        $this->assertFalse(FeederCanonicalRequest::signaturesMatch($expected, 'deadbeef'));
    }

    public function test_query_string_is_included_in_path(): void
    {
        $canonical = FeederCanonicalRequest::build(
            '1',
            'n',
            'GET',
            '/api/integration/v1/company?x=1',
            '',
        );

        $this->assertStringContainsString("/api/integration/v1/company?x=1\n", $canonical."\n");
    }
}

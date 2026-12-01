<?php

namespace App\Domain\Integrations\Feeder\Support;

/**
 * Canonical request string for Feeder Integration HMAC-SHA256 signatures.
 *
 * Must match Feeder's IntegrationCanonicalRequest (DESIGN §21.3):
 *   {timestamp}\n{nonce}\n{METHOD}\n{path_with_query}\n{sha256_hex(raw_body)}
 */
final class FeederCanonicalRequest
{
    public static function build(
        string $timestamp,
        string $nonce,
        string $method,
        string $pathWithQuery,
        string $rawBody,
    ): string {
        $method = strtoupper($method);
        $pathWithQuery = $pathWithQuery === '' ? '/' : $pathWithQuery;
        $bodyHash = hash('sha256', $rawBody);

        return implode("\n", [
            $timestamp,
            $nonce,
            $method,
            $pathWithQuery,
            $bodyHash,
        ]);
    }

    public static function sign(string $secret, string $canonical): string
    {
        return hash_hmac('sha256', $canonical, $secret);
    }

    public static function signaturesMatch(string $expected, string $provided): bool
    {
        if ($expected === '' || $provided === '') {
            return false;
        }

        return hash_equals($expected, $provided);
    }
}

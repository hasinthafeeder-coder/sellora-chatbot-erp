<?php

namespace App\Domain\Integrations\Feeder\Client;

use App\Domain\Integrations\Feeder\Support\FeederCanonicalRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Authenticated HTTP client for Feeder /api/integration/v1.
 *
 * Uses the same raw client secret for Bearer auth and HMAC signing
 * (FEEDER_SELLORA_INTEGRATION_DESIGN §20.4 / §21).
 * Never logs Authorization, grant tokens, or signatures.
 */
class FeederIntegrationClient
{
    private const API_PREFIX = '/api/integration/v1';

    public function health(): array
    {
        return $this->requestUnsigned('GET', '/health');
    }

    public function ready(): array
    {
        return $this->requestSigned('GET', '/ready');
    }

    public function company(string $grantToken): array
    {
        return $this->requestSigned('GET', '/company', grantToken: $grantToken);
    }

    public function currentGrant(string $grantToken): array
    {
        return $this->requestSigned('GET', '/grants/current', grantToken: $grantToken);
    }

    public function eligibility(string $grantToken): array
    {
        return $this->requestSigned('GET', '/eligibility', grantToken: $grantToken);
    }

    /**
     * Read-only paginated Feeder catalog for the authenticated grant.
     *
     * @param  array{
     *     page?: int,
     *     per_page?: int,
     *     search?: string,
     *     updated_since?: string
     * }  $query
     * @return array<string, mixed>
     */
    public function products(string $grantToken, array $query = []): array
    {
        return $this->requestSigned('GET', '/products', grantToken: $grantToken, query: $query);
    }

    /**
     * @return array<string, mixed>
     */
    public function product(string $grantToken, string $productUuid): array
    {
        $productUuid = trim($productUuid);
        if ($productUuid === '' || ! preg_match('/^[A-Za-z0-9\\-]{8,64}$/', $productUuid)) {
            throw new FeederApiException(
                'Product identifier is invalid.',
                errorCode: 'VALIDATION_FAILED',
                httpStatus: 0,
                retryable: false,
            );
        }

        return $this->requestSigned(
            'GET',
            '/products/'.rawurlencode($productUuid),
            grantToken: $grantToken,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function revokeGrant(string $grantToken, ?string $reason = null): array
    {
        $body = [];
        if ($reason !== null && trim($reason) !== '') {
            $body['reason'] = trim($reason);
        }

        return $this->requestSigned('POST', '/grants/revoke', grantToken: $grantToken, body: $body);
    }

    public function isConfigured(): bool
    {
        return $this->baseUrl() !== ''
            && $this->clientId() !== ''
            && $this->clientSecret() !== '';
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, scalar|null>  $query
     * @return array<string, mixed>
     */
    private function requestSigned(
        string $method,
        string $relativePath,
        ?string $grantToken = null,
        array $body = [],
        array $query = [],
    ): array {
        $this->assertConfigured();

        $pathWithQuery = self::API_PREFIX.$relativePath.$this->encodeQuery($query);
        $rawBody = $body === [] ? '' : json_encode($body, JSON_THROW_ON_ERROR);
        $timestamp = (string) time();
        $nonce = bin2hex(random_bytes(16));
        $secret = $this->clientSecret();

        $canonical = FeederCanonicalRequest::build(
            $timestamp,
            $nonce,
            $method,
            $pathWithQuery,
            $rawBody,
        );
        $signature = FeederCanonicalRequest::sign($secret, $canonical);

        $headers = [
            'Authorization' => 'Bearer '.$secret,
            'X-Feeder-Client-Id' => $this->clientId(),
            'X-Feeder-Timestamp' => $timestamp,
            'X-Feeder-Nonce' => $nonce,
            'X-Feeder-Signature' => $signature,
            'Accept' => 'application/json',
        ];

        if ($grantToken !== null && $grantToken !== '') {
            $headers['X-Feeder-Grant'] = $grantToken;
        }

        if ($rawBody !== '') {
            $headers['Content-Type'] = 'application/json';
        }

        return $this->send($method, $pathWithQuery, $headers, $rawBody);
    }

    /**
     * @param  array<string, scalar|null>  $query
     */
    private function encodeQuery(array $query): string
    {
        $filtered = [];
        foreach ($query as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            $filtered[$key] = $value;
        }

        if ($filtered === []) {
            return '';
        }

        return '?'.http_build_query($filtered, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * @return array<string, mixed>
     */
    private function requestUnsigned(string $method, string $relativePath): array
    {
        $this->assertBaseUrl();

        return $this->send(
            $method,
            self::API_PREFIX.$relativePath,
            ['Accept' => 'application/json'],
            '',
        );
    }

    /**
     * @param  array<string, string>  $headers
     * @return array<string, mixed>
     */
    private function send(string $method, string $pathWithQuery, array $headers, string $rawBody): array
    {
        $url = $this->baseUrl().$pathWithQuery;

        try {
            $pending = Http::acceptJson()
                ->timeout($this->timeout())
                ->withHeaders($headers);

            $response = match (strtoupper($method)) {
                'GET' => $pending->get($url),
                'POST' => $rawBody === ''
                    ? $pending->post($url)
                    : $pending->withBody($rawBody, 'application/json')->post($url),
                default => throw new RuntimeException('Unsupported Feeder integration HTTP method.'),
            };
        } catch (ConnectionException $e) {
            throw new FeederApiException(
                'Unable to reach the Feeder integration API.',
                errorCode: 'NOT_READY',
                httpStatus: 0,
                retryable: true,
                previous: $e,
            );
        } catch (FeederApiException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new FeederApiException(
                'Feeder integration request failed.',
                errorCode: 'INTERNAL_ERROR',
                retryable: true,
                previous: $e,
            );
        }

        return $this->decode($response);
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(Response $response): array
    {
        $json = $response->json();
        $payload = is_array($json) ? $json : [];

        if ($response->successful()) {
            return $payload;
        }

        $error = is_array($payload['error'] ?? null) ? $payload['error'] : [];
        $code = (string) ($error['code'] ?? 'INTERNAL_ERROR');
        $message = (string) ($error['message'] ?? 'Feeder integration request was rejected.');
        $details = is_array($error['details'] ?? null) ? $error['details'] : [];

        $status = $response->status();
        $retryable = $status === 429 || $status >= 500;

        throw new FeederApiException(
            $message,
            errorCode: $code,
            httpStatus: $status,
            details: $details,
            retryable: $retryable,
        );
    }

    private function assertConfigured(): void
    {
        $this->assertBaseUrl();

        if ($this->clientId() === '' || $this->clientSecret() === '') {
            throw new FeederApiException(
                'Feeder integration client credentials are not configured.',
                errorCode: 'SERVICE_UNAUTHORIZED',
                httpStatus: 0,
                retryable: false,
            );
        }
    }

    private function assertBaseUrl(): void
    {
        if ($this->baseUrl() === '') {
            throw new FeederApiException(
                'Feeder integration base URL is not configured.',
                errorCode: 'NOT_READY',
                httpStatus: 0,
                retryable: false,
            );
        }
    }

    private function baseUrl(): string
    {
        return rtrim((string) config('feeder.base_url', ''), '/');
    }

    private function clientId(): string
    {
        return (string) config('feeder.client_id', '');
    }

    private function clientSecret(): string
    {
        return (string) config('feeder.client_secret', '');
    }

    private function timeout(): int
    {
        return max(1, (int) config('feeder.http_timeout', 20));
    }
}

<?php

namespace App\Domain\Attribution\Services;

use App\Domain\Attribution\Exceptions\MetaConversionSendException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Conversions API transport. The token travels only in the Authorization
 * header (never the URL) and is never logged or echoed in errors.
 *
 * Failure classes:
 * - retryable: Meta refused before processing (429, 502/503/504, transient
 *   Graph errors, connection never established).
 * - permanent: auth, permission and validation rejections.
 * - ambiguous: the request may have been processed (read timeout, 500,
 *   unexpected success body). Meta does not deduplicate business-messaging
 *   events, so these are never auto-retried.
 */
class MetaConversionsApiClient
{
    private const RATE_LIMIT_CODES = [4, 17, 32, 613, 80004];

    private const PERMISSION_CODES = [10, 200, 294];

    /**
     * @param  array<string, mixed>  $event
     * @return array{events_received: int, fbtrace_id: ?string}
     *
     * @throws MetaConversionSendException
     */
    public function send(string $datasetId, string $accessToken, array $event): array
    {
        $body = ['data' => [$event]];
        $testCode = (string) config('meta.capi.test_event_code', '');
        if ($testCode !== '') {
            $body['test_event_code'] = $testCode;
        }

        $sensitive = array_values(array_filter([
            $accessToken,
            (string) data_get($event, 'user_data.ctwa_clid', ''),
        ]));

        try {
            $response = $this->request($accessToken)->asJson()->post($this->url($datasetId.'/events'), $body);
        } catch (ConnectionException $e) {
            throw $this->fromConnectionFailure($e);
        } catch (Throwable $e) {
            throw new MetaConversionSendException(
                'Conversions API request failed before a response was received.',
                MetaConversionSendException::AMBIGUOUS,
                'transport_error',
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw $this->fromFailedResponse($response, $sensitive);
        }

        $received = $response->json('events_received');
        if (! is_numeric($received) || (int) $received < 1) {
            throw new MetaConversionSendException(
                'Conversions API returned success without events_received.',
                MetaConversionSendException::AMBIGUOUS,
                'unexpected_response',
                $response->status(),
            );
        }

        $trace = $response->json('fbtrace_id');

        return [
            'events_received' => (int) $received,
            'fbtrace_id' => is_string($trace) ? mb_substr($trace, 0, 64) : null,
        ];
    }

    /**
     * Dataset linked to a WhatsApp Business Account, as reported by Meta.
     *
     * @throws MetaConversionSendException
     */
    public function datasetForWhatsAppBusinessAccount(string $wabaId, string $accessToken): ?string
    {
        try {
            $response = $this->request($accessToken)->get($this->url($wabaId.'/dataset'));
        } catch (ConnectionException $e) {
            throw $this->fromConnectionFailure($e);
        }

        if ($response->failed()) {
            throw $this->fromFailedResponse($response, [$accessToken]);
        }

        $id = $response->json('id') ?? $response->json('data.0.id');

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    private function request(string $accessToken): PendingRequest
    {
        return Http::acceptJson()
            ->withToken($accessToken)
            ->connectTimeout((int) config('meta.capi.connect_timeout', 5))
            ->timeout((int) config('meta.capi.http_timeout', 15));
    }

    private function url(string $path): string
    {
        $version = (string) config('meta.graph_version', 'v21.0');

        return "https://graph.facebook.com/{$version}/".ltrim($path, '/');
    }

    private function fromConnectionFailure(ConnectionException $e): MetaConversionSendException
    {
        $neverSent = (bool) preg_match(
            '/Could not resolve|Resolving timed out|Failed to connect|Connection refused|Connection timed out/i',
            $e->getMessage(),
        );

        return $neverSent
            ? new MetaConversionSendException(
                'Meta is unreachable (connection not established).',
                MetaConversionSendException::RETRYABLE,
                'network_unreachable',
                previous: $e,
            )
            : new MetaConversionSendException(
                'Conversions API timed out after the request was sent; delivery is unknown.',
                MetaConversionSendException::AMBIGUOUS,
                'network_timeout',
                previous: $e,
            );
    }

    /**
     * @param  list<string>  $sensitive
     */
    private function fromFailedResponse(Response $response, array $sensitive): MetaConversionSendException
    {
        $status = $response->status();
        $json = $response->json();
        $code = is_array($json) && isset($json['error']['code']) ? (int) $json['error']['code'] : null;
        $transient = is_array($json) && ($json['error']['is_transient'] ?? false) === true;
        $providerMessage = is_array($json) && isset($json['error']['message'])
            ? $this->redact((string) $json['error']['message'], $sensitive)
            : '';

        [$classification, $errorCode, $hint] = match (true) {
            $status === 429 || in_array($code, self::RATE_LIMIT_CODES, true) => [
                MetaConversionSendException::RETRYABLE, 'rate_limited', 'Meta rate limit reached.',
            ],
            in_array($status, [502, 503, 504], true) => [
                MetaConversionSendException::RETRYABLE, 'provider_unavailable', 'Meta is temporarily unavailable.',
            ],
            $status >= 500 => [
                MetaConversionSendException::AMBIGUOUS, 'provider_error', 'Meta returned a server error; the event may have been processed.',
            ],
            $transient => [
                MetaConversionSendException::RETRYABLE, 'provider_transient', 'Meta reported a transient error.',
            ],
            $status === 401 || $code === 190 => [
                MetaConversionSendException::PERMANENT, 'invalid_token', 'Access token is invalid or expired.',
            ],
            $status === 403 || in_array($code, self::PERMISSION_CODES, true) => [
                MetaConversionSendException::PERMANENT, 'permission_denied', 'Token lacks permission for this dataset (needs whatsapp_business_manage_events).',
            ],
            default => [
                MetaConversionSendException::PERMANENT, 'rejected', 'Meta rejected the event.',
            ],
        };

        $message = $providerMessage !== '' && $errorCode === 'rejected'
            ? $hint.' '.$providerMessage
            : $hint;

        return new MetaConversionSendException(
            mb_substr($message.' (HTTP '.$status.($code !== null ? ', code '.$code : '').')', 0, 500),
            $classification,
            $errorCode,
            $status,
        );
    }

    /**
     * @param  list<string>  $sensitive
     */
    private function redact(string $message, array $sensitive): string
    {
        foreach ($sensitive as $value) {
            if ($value !== '') {
                $message = str_replace($value, '[redacted]', $message);
            }
        }

        $message = preg_replace('/\bEAA[A-Za-z0-9]+/', '[redacted-token]', $message) ?? $message;
        $message = preg_replace('/access_token=[^&\s]+/i', 'access_token=[redacted]', $message) ?? $message;

        return mb_substr($message, 0, 300);
    }
}

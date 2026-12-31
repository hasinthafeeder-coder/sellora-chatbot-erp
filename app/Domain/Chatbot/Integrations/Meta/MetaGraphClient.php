<?php

namespace App\Domain\Chatbot\Integrations\Meta;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Minimal Graph API client. Never logs access tokens or app secrets.
 */
class MetaGraphClient
{
    public function exchangeAuthorizationCode(string $code, string $redirectUri): array
    {
        $appId = (string) config('meta.app_id');
        $appSecret = (string) config('meta.app_secret');
        $version = (string) config('meta.graph_version', 'v21.0');

        if ($appId === '' || $appSecret === '') {
            throw new RuntimeException('Meta app credentials are not configured.');
        }

        try {
            $response = Http::acceptJson()
                ->timeout((int) config('meta.http_timeout', 20))
                ->get("https://graph.facebook.com/{$version}/oauth/access_token", [
                    'client_id' => $appId,
                    'client_secret' => $appSecret,
                    'redirect_uri' => $redirectUri,
                    'code' => $code,
                ]);
        } catch (ConnectionException $e) {
            throw new MetaGraphException(
                'Meta token exchange network error.',
                retryable: true,
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new MetaGraphException(
                'Meta token exchange failed.',
                retryable: true,
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw $this->failureFromResponse(
                $response->status(),
                is_array($response->json()) ? $response->json() : null,
                'Meta token exchange rejected'
            );
        }

        $json = $response->json();
        if (! is_array($json) || blank($json['access_token'] ?? null)) {
            throw new MetaGraphException('Meta token exchange returned no access_token.', retryable: false);
        }

        return $json;
    }

    /**
     * Exchange a short-lived User token for a long-lived User token.
     *
     * Call this from the server only. Long-lived Page tokens are then read from /me/accounts.
     *
     * @see https://developers.facebook.com/documentation/facebook-login/guides/access-tokens/get-long-lived
     *
     * @return array<string, mixed>
     */
    public function exchangeLongLivedUserToken(string $shortLivedUserToken): array
    {
        $appId = (string) config('meta.app_id');
        $appSecret = (string) config('meta.app_secret');
        $version = (string) config('meta.graph_version', 'v21.0');
        $shortLivedUserToken = trim($shortLivedUserToken);

        if ($appId === '' || $appSecret === '') {
            throw new RuntimeException('Meta app credentials are not configured.');
        }

        if ($shortLivedUserToken === '') {
            throw new MetaGraphException('Meta long-lived token exchange requires a user access token.', retryable: false);
        }

        try {
            $response = Http::acceptJson()
                ->timeout((int) config('meta.http_timeout', 20))
                ->get("https://graph.facebook.com/{$version}/oauth/access_token", [
                    'grant_type' => 'fb_exchange_token',
                    'client_id' => $appId,
                    'client_secret' => $appSecret,
                    'fb_exchange_token' => $shortLivedUserToken,
                ]);
        } catch (ConnectionException $e) {
            throw new MetaGraphException(
                'Meta long-lived token exchange network error.',
                retryable: true,
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new MetaGraphException(
                'Meta long-lived token exchange failed.',
                retryable: true,
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw $this->failureFromResponse(
                $response->status(),
                is_array($response->json()) ? $response->json() : null,
                'Meta long-lived token exchange rejected'
            );
        }

        $json = $response->json();
        if (! is_array($json) || blank($json['access_token'] ?? null)) {
            throw new MetaGraphException('Meta long-lived token exchange returned no access_token.', retryable: false);
        }

        return $json;
    }

    /**
     * Exchange an Embedded Signup code for a business token.
     *
     * Official Tech Provider onboarding uses client_id, client_secret and code only.
     * Do not send redirect_uri for this exchange.
     *
     * @see https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-customers-as-a-tech-provider
     *
     * @return array<string, mixed>
     */
    public function exchangeEmbeddedSignupCode(string $code): array
    {
        $appId = (string) config('meta.app_id');
        $appSecret = (string) config('meta.app_secret');
        $version = (string) config('meta.graph_version', 'v21.0');

        if ($appId === '' || $appSecret === '') {
            throw new RuntimeException('Meta app credentials are not configured.');
        }

        try {
            $response = Http::acceptJson()
                ->timeout((int) config('meta.http_timeout', 20))
                ->get("https://graph.facebook.com/{$version}/oauth/access_token", [
                    'client_id' => $appId,
                    'client_secret' => $appSecret,
                    'code' => $code,
                ]);
        } catch (ConnectionException $e) {
            throw new MetaGraphException(
                'Meta token exchange network error.',
                retryable: true,
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new MetaGraphException(
                'Meta token exchange failed.',
                retryable: true,
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw $this->failureFromResponse(
                $response->status(),
                is_array($response->json()) ? $response->json() : null,
                'Meta token exchange rejected'
            );
        }

        $json = $response->json();
        if (! is_array($json) || blank($json['access_token'] ?? null)) {
            throw new MetaGraphException('Meta token exchange returned no access_token.', retryable: false);
        }

        return $json;
    }

    /**
     * App-scoped Facebook user ID for the current user access token.
     *
     * @see https://developers.facebook.com/docs/graph-api/reference/user/
     */
    public function currentAppScopedUserId(string $accessToken): string
    {
        $payload = $this->get('me', $accessToken, ['fields' => 'id']);
        $id = trim((string) ($payload['id'] ?? ''));

        if ($id === '' || ! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $id)) {
            throw new MetaGraphException('Meta Graph did not return an app-scoped user ID.', retryable: false);
        }

        return $id;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function get(string $path, string $accessToken, array $query = []): array
    {
        $version = (string) config('meta.graph_version', 'v21.0');
        $path = ltrim($path, '/');

        try {
            $response = Http::acceptJson()
                ->timeout((int) config('meta.http_timeout', 20))
                ->withToken($accessToken)
                ->get("https://graph.facebook.com/{$version}/{$path}", $query);
        } catch (ConnectionException $e) {
            throw new MetaGraphException(
                'Meta Graph network error. Check connectivity and try again.',
                retryable: true,
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new MetaGraphException(
                'Meta Graph request failed.',
                retryable: true,
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw $this->failureFromResponse(
                $response->status(),
                is_array($response->json()) ? $response->json() : null,
                'Meta Graph request rejected'
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new MetaGraphException('Meta Graph returned malformed JSON.', retryable: false);
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function post(string $path, string $accessToken, array $payload = [], array $query = []): array
    {
        $version = (string) config('meta.graph_version', 'v21.0');
        $path = ltrim($path, '/');
        $url = "https://graph.facebook.com/{$version}/{$path}";
        if ($query !== []) {
            $url .= '?'.http_build_query($query);
        }

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout((int) config('meta.http_timeout', 20))
                ->withToken($accessToken)
                ->post($url, $payload);
        } catch (ConnectionException $e) {
            throw new MetaGraphException(
                'Meta Graph network error. Check connectivity and try again.',
                retryable: true,
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new MetaGraphException(
                'Meta Graph request failed.',
                retryable: true,
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw $this->failureFromResponse(
                $response->status(),
                is_array($response->json()) ? $response->json() : null,
                'Meta Graph request rejected'
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new MetaGraphException('Meta Graph returned malformed JSON.', retryable: false);
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function delete(string $path, string $accessToken, array $query = []): array
    {
        $version = (string) config('meta.graph_version', 'v21.0');
        $path = ltrim($path, '/');

        try {
            $response = Http::acceptJson()
                ->timeout((int) config('meta.http_timeout', 20))
                ->withToken($accessToken)
                ->delete("https://graph.facebook.com/{$version}/{$path}", $query);
        } catch (ConnectionException $e) {
            throw new MetaGraphException(
                'Meta Graph network error. Check connectivity and try again.',
                retryable: true,
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new MetaGraphException(
                'Meta Graph request failed.',
                retryable: true,
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw $this->failureFromResponse(
                $response->status(),
                is_array($response->json()) ? $response->json() : null,
                'Meta Graph request rejected'
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new MetaGraphException('Meta Graph returned malformed JSON.', retryable: false);
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>|null  $json
     */
    private function failureFromResponse(int $status, ?array $json, string $prefix): MetaGraphException
    {
        $code = isset($json['error']['code']) ? (int) $json['error']['code'] : null;
        $providerMessage = isset($json['error']['message'])
            ? $this->redact((string) $json['error']['message'])
            : null;

        $retryable = $status === 429 || $status >= 500;

        $hint = match (true) {
            $status === 401 || $code === 190 => 'Access token is invalid or revoked. Generate a new token in Meta and try again.',
            $status === 403 || in_array($code, [10, 200, 230, 294], true) => 'Token lacks permission for this WhatsApp asset. Confirm WhatsApp permissions on the token.',
            $status === 429 => 'Meta rate limit reached. Wait briefly and retry.',
            $status >= 500 => 'Meta is temporarily unavailable. Retry shortly.',
            default => $providerMessage !== null && $providerMessage !== ''
                ? $providerMessage
                : 'HTTP '.$status,
        };

        return new MetaGraphException(
            $prefix.': '.$hint,
            retryable: $retryable,
            httpStatus: $status,
            providerErrorCode: $code,
        );
    }

    private function redact(string $message): string
    {
        $message = preg_replace('/\bEAAG[A-Za-z0-9]+/', '[redacted-token]', $message) ?? $message;
        $message = preg_replace('/access_token=[^&\s]+/i', 'access_token=[redacted]', $message) ?? $message;
        $message = preg_replace('/client_secret=[^&\s]+/i', 'client_secret=[redacted]', $message) ?? $message;

        return mb_substr($message, 0, 300);
    }
}

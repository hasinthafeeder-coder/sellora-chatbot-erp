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
            throw new RuntimeException('Meta token exchange network error.', previous: $e);
        } catch (Throwable $e) {
            throw new RuntimeException('Meta token exchange failed.', previous: $e);
        }

        if ($response->failed()) {
            throw new RuntimeException(
                'Meta token exchange rejected (HTTP '.$response->status().').'
            );
        }

        $json = $response->json();
        if (! is_array($json) || blank($json['access_token'] ?? null)) {
            throw new RuntimeException('Meta token exchange returned no access_token.');
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $query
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
            throw new RuntimeException('Meta Graph network error.', previous: $e);
        } catch (Throwable $e) {
            throw new RuntimeException('Meta Graph request failed.', previous: $e);
        }

        if ($response->failed()) {
            throw new RuntimeException(
                'Meta Graph request rejected (HTTP '.$response->status().').'
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('Meta Graph returned malformed JSON.');
        }

        return $json;
    }

    public function post(string $path, string $accessToken, array $payload = []): array
    {
        $version = (string) config('meta.graph_version', 'v21.0');
        $path = ltrim($path, '/');

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout((int) config('meta.http_timeout', 20))
                ->withToken($accessToken)
                ->post("https://graph.facebook.com/{$version}/{$path}", $payload);
        } catch (ConnectionException $e) {
            throw new RuntimeException('Meta Graph network error.', previous: $e);
        } catch (Throwable $e) {
            throw new RuntimeException('Meta Graph request failed.', previous: $e);
        }

        if ($response->failed()) {
            throw new RuntimeException(
                'Meta Graph request rejected (HTTP '.$response->status().').'
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new RuntimeException('Meta Graph returned malformed JSON.');
        }

        return $json;
    }
}

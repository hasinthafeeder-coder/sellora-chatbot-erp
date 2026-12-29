<?php

namespace App\Domain\Billing\PayHere;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * PayHere Subscription Manager API (documented operations only):
 * OAuth client-credentials token, list payments of a subscription,
 * cancel a subscription, retry a failed subscription.
 *
 * Requires PAYHERE_APP_ID / PAYHERE_APP_SECRET with the "Automated Charging API"
 * permission; live use additionally needs the server IP whitelisted by PayHere.
 */
class PayHereSubscriptionApi
{
    public function __construct(
        private readonly PayHereConfig $config,
    ) {}

    public function configured(): bool
    {
        return $this->config->apiConfigured();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function subscriptionPayments(string $subscriptionId): array
    {
        $this->assertSubscriptionId($subscriptionId);

        $body = $this->decode(fn () => $this->authorized()
            ->get($this->config->apiBaseUrl().'/subscription/'.rawurlencode($subscriptionId).'/payments'));

        if ((int) ($body['status'] ?? 0) !== 1) {
            throw new PayHereApiException('PayHere did not return payments for the subscription: '.$this->message($body));
        }

        $data = $body['data'] ?? [];

        return is_array($data) ? array_values(array_filter($data, 'is_array')) : [];
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function cancel(string $subscriptionId): array
    {
        return $this->postSubscriptionAction('/subscription/cancel', $subscriptionId);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    public function retry(string $subscriptionId): array
    {
        return $this->postSubscriptionAction('/subscription/retry', $subscriptionId);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function postSubscriptionAction(string $path, string $subscriptionId): array
    {
        $this->assertSubscriptionId($subscriptionId);

        $body = $this->decode(fn () => $this->authorized()->asJson()->post($this->config->apiBaseUrl().$path, [
            'subscription_id' => ctype_digit($subscriptionId) ? (int) $subscriptionId : $subscriptionId,
        ]));

        return [
            'ok' => (int) ($body['status'] ?? 0) === 1,
            'message' => $this->message($body),
        ];
    }

    private function authorized(): PendingRequest
    {
        return Http::timeout($this->config->apiTimeoutSeconds())
            ->acceptJson()
            ->withToken($this->accessToken());
    }

    private function accessToken(): string
    {
        if (! $this->configured()) {
            throw new PayHereApiException('PayHere Subscription Manager API credentials are not configured.');
        }

        $cacheKey = $this->tokenCacheKey();
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        try {
            $response = Http::timeout($this->config->apiTimeoutSeconds())
                ->acceptJson()
                ->withHeaders(['Authorization' => 'Basic '.$this->config->apiBasicCredentials()])
                ->asForm()
                ->post($this->config->apiBaseUrl().'/oauth/token', ['grant_type' => 'client_credentials']);
        } catch (ConnectionException) {
            throw new PayHereApiException('Could not reach the PayHere API to obtain an access token.');
        }

        $token = $response->json('access_token');
        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new PayHereApiException('PayHere API authentication failed (HTTP '.$response->status().').');
        }

        $ttl = max(30, ((int) $response->json('expires_in', 300)) - 30);
        Cache::put($cacheKey, $token, $ttl);

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(callable $request): array
    {
        try {
            $response = $request();
        } catch (ConnectionException) {
            throw new PayHereApiException('Could not reach the PayHere API.');
        }

        if (! $response instanceof Response) {
            throw new PayHereApiException('PayHere API request failed.');
        }

        if ($response->status() === 401) {
            Cache::forget($this->tokenCacheKey());
        }

        if (! $response->successful()) {
            throw new PayHereApiException('PayHere API returned HTTP '.$response->status().'.');
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new PayHereApiException('PayHere API returned an unexpected response (HTTP '.$response->status().').');
        }

        return $json;
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function message(array $body): string
    {
        return mb_substr((string) ($body['msg'] ?? $body['error_description'] ?? 'No message'), 0, 200);
    }

    private function tokenCacheKey(): string
    {
        return 'payhere:api_token:'.$this->config->environment().':'.hash('sha256', $this->config->apiBasicCredentials());
    }

    private function assertSubscriptionId(string $subscriptionId): void
    {
        if (preg_match('/^[0-9A-Za-z_-]{1,64}$/', $subscriptionId) !== 1) {
            throw new PayHereApiException('Invalid PayHere subscription id.');
        }
    }
}

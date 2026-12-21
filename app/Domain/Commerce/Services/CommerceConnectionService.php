<?php

namespace App\Domain\Commerce\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Commerce\Enums\CommerceProvider;
use App\Domain\Commerce\Models\CommerceConnection;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Secure connect/disconnect for Shopify and WooCommerce store adapters.
 *
 * Credentials are encrypted at rest. Live provider API calls require operator
 * credentials; this service never fabricates successful remote syncs.
 */
class CommerceConnectionService
{
    public function find(Business $business, CommerceProvider $provider): ?CommerceConnection
    {
        return CommerceConnection::query()
            ->where('business_id', $business->id)
            ->where('provider', $provider->value)
            ->first();
    }

    /**
     * @param  array{
     *     shop_domain: string,
     *     access_token?: string,
     *     consumer_key?: string,
     *     consumer_secret?: string
     * }  $input
     */
    public function connect(Business $business, CommerceProvider $provider, array $input): CommerceConnection
    {
        $domain = $this->normalizeDomain((string) ($input['shop_domain'] ?? ''));
        if ($domain === '') {
            throw new InvalidArgumentException('Shop domain is required.');
        }

        $credentials = match ($provider) {
            CommerceProvider::Shopify => $this->shopifyCredentials($input),
            CommerceProvider::WooCommerce => $this->wooCredentials($input),
        };

        $connection = $this->find($business, $provider)
            ?? new CommerceConnection([
                'business_id' => $business->id,
                'provider' => $provider->value,
            ]);

        $connection->shop_domain = $domain;
        $connection->status = 'connected';
        $connection->last_error = null;
        $connection->webhook_secret = $connection->webhook_secret ?: Str::random(40);
        $connection->webhook_endpoint_token = $connection->webhook_endpoint_token ?: Str::random(48);
        $connection->storeCredentials($credentials);
        $connection->metadata = array_merge($connection->metadata ?? [], [
            'connected_at' => now()->toIso8601String(),
            'provider_label' => $provider->label(),
        ]);
        $connection->save();

        return $connection->refresh();
    }

    public function disconnect(Business $business, CommerceProvider $provider): CommerceConnection
    {
        $connection = $this->find($business, $provider);
        if ($connection === null) {
            throw new InvalidArgumentException($provider->label().' is not connected.');
        }

        $connection->status = 'disconnected';
        $connection->credentials_encrypted = null;
        $connection->last_error = null;
        $connection->metadata = array_merge($connection->metadata ?? [], [
            'disconnected_at' => now()->toIso8601String(),
        ]);
        $connection->save();

        return $connection->refresh();
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    private function shopifyCredentials(array $input): array
    {
        $token = trim((string) ($input['access_token'] ?? ''));
        if ($token === '') {
            throw new InvalidArgumentException('Shopify Admin API access token is required.');
        }

        return ['access_token' => $token];
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    private function wooCredentials(array $input): array
    {
        $key = trim((string) ($input['consumer_key'] ?? ''));
        $secret = trim((string) ($input['consumer_secret'] ?? ''));
        if ($key === '' || $secret === '') {
            throw new InvalidArgumentException('WooCommerce consumer key and secret are required.');
        }

        return [
            'consumer_key' => $key,
            'consumer_secret' => $secret,
        ];
    }

    private function normalizeDomain(string $domain): string
    {
        $domain = strtolower(trim($domain));
        $domain = preg_replace('#^https?://#', '', $domain) ?? $domain;
        $domain = rtrim($domain, '/');

        return $domain;
    }
}

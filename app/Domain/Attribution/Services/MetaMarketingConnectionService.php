<?php

namespace App\Domain\Attribution\Services;

use App\Domain\Attribution\Models\MetaMarketingConnection;
use App\Domain\Businesses\Models\Business;
use InvalidArgumentException;

class MetaMarketingConnectionService
{
    public function forBusiness(Business $business): ?MetaMarketingConnection
    {
        return MetaMarketingConnection::query()
            ->where('business_id', $business->id)
            ->first();
    }

    /**
     * @param  array{
     *     access_token: string,
     *     ad_account_id: string,
     *     ad_account_name?: ?string,
     *     token_expires_at?: ?string
     * }  $input
     */
    public function connect(Business $business, array $input): MetaMarketingConnection
    {
        $token = trim((string) ($input['access_token'] ?? ''));
        $adAccountId = trim((string) ($input['ad_account_id'] ?? ''));

        if ($token === '') {
            throw new InvalidArgumentException('Meta Marketing API access token is required.');
        }

        if ($adAccountId === '' || ! preg_match('/^act_\d+$/', $adAccountId)) {
            throw new InvalidArgumentException('Ad account id must look like act_123456789.');
        }

        $connection = $this->forBusiness($business) ?? new MetaMarketingConnection([
            'business_id' => $business->id,
        ]);

        $connection->ad_account_id = $adAccountId;
        $connection->ad_account_name = isset($input['ad_account_name'])
            ? trim((string) $input['ad_account_name']) ?: null
            : $connection->ad_account_name;
        $connection->status = 'connected';
        $connection->last_error = null;
        $connection->token_expires_at = filled($input['token_expires_at'] ?? null)
            ? $input['token_expires_at']
            : null;
        $connection->storeCredentials(['access_token' => $token]);
        // A new token may not reach the dataset; re-verify before any CAPI send.
        $connection->capi_dataset_verified_at = null;
        $connection->metadata = array_merge($connection->metadata ?? [], [
            'connected_at' => now()->toIso8601String(),
        ]);
        $connection->save();

        return $connection->refresh();
    }

    public function disconnect(Business $business): MetaMarketingConnection
    {
        $connection = $this->forBusiness($business);
        if ($connection === null) {
            throw new InvalidArgumentException('Meta Marketing is not connected.');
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
}

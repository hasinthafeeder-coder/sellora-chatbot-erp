<?php

namespace App\Domain\Attribution\Services;

use App\Domain\Attribution\Models\MetaAdEntity;
use App\Domain\Attribution\Models\MetaAdInsightDay;
use App\Domain\Attribution\Models\MetaMarketingConnection;
use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Orders\Support\Money;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Throwable;

/**
 * Incremental Meta Marketing API entity + daily spend synchronization.
 *
 * Never invents spend. Null spend means the API did not provide a value.
 * Rate-limit / auth failures are recorded on the connection honestly.
 */
class MetaAdsSpendSyncService
{
    public function __construct(
        private readonly MetaMarketingConnectionService $connections,
        private readonly ModuleEntitlementService $entitlements,
    ) {}

    /**
     * @return array{entities: int, insight_days: int, error: ?string}
     */
    public function syncBusiness(Business $business, ?CarbonImmutable $since = null, ?CarbonImmutable $until = null): array
    {
        $this->entitlements->assertEnabled($business, BusinessModule::MetaAdsManager);

        $connection = $this->connections->forBusiness($business);
        if ($connection === null || $connection->status !== 'connected') {
            throw new InvalidArgumentException('Meta Marketing is not connected for this business.');
        }

        $timezone = $business->timezone ?: 'Asia/Colombo';
        $until ??= CarbonImmutable::now($timezone)->startOfDay();
        $since ??= $until->subDays(6);

        try {
            $entities = $this->syncAdEntities($connection);
            $insights = $this->syncInsightDays($connection, $since, $until);

            $connection->last_sync_at = now();
            $connection->last_error = null;
            $connection->status = 'connected';
            $connection->save();

            return [
                'entities' => $entities,
                'insight_days' => $insights,
                'error' => null,
            ];
        } catch (Throwable $exception) {
            Log::warning('meta_ads_spend_sync_failed', [
                'business_id' => $business->id,
                'error' => $exception->getMessage(),
            ]);

            $connection->status = 'error';
            $connection->last_error = $exception->getMessage();
            $connection->save();

            return [
                'entities' => 0,
                'insight_days' => 0,
                'error' => $exception->getMessage(),
            ];
        }
    }

    private function syncAdEntities(MetaMarketingConnection $connection): int
    {
        $token = (string) ($connection->credentials()['access_token'] ?? '');
        $accountId = (string) $connection->ad_account_id;
        $count = 0;

        foreach (['campaigns' => 'campaign', 'adsets' => 'adset', 'ads' => 'ad'] as $edge => $type) {
            $url = sprintf('https://graph.facebook.com/v21.0/%s/%s', $accountId, $edge);
            $response = Http::timeout(30)
                ->withToken($token)
                ->get($url, [
                    'fields' => 'id,name,status'.($type === 'ad' ? ',adset_id,campaign_id' : ($type === 'adset' ? ',campaign_id' : '')),
                    'limit' => 100,
                ]);

            if ($response->status() === 429) {
                throw new InvalidArgumentException('Meta Marketing API rate-limited while syncing '.$edge.'.');
            }

            if (! $response->successful()) {
                throw new InvalidArgumentException(
                    'Meta '.$edge.' sync failed (HTTP '.$response->status().').'
                );
            }

            $data = $response->json('data');
            if (! is_array($data)) {
                continue;
            }

            foreach ($data as $row) {
                if (! is_array($row) || blank($row['id'] ?? null)) {
                    continue;
                }

                $parent = null;
                if ($type === 'adset') {
                    $parent = isset($row['campaign_id']) ? (string) $row['campaign_id'] : null;
                } elseif ($type === 'ad') {
                    $parent = isset($row['adset_id']) ? (string) $row['adset_id'] : null;
                }

                MetaAdEntity::query()->updateOrCreate(
                    [
                        'meta_marketing_connection_id' => $connection->id,
                        'entity_type' => $type,
                        'external_id' => (string) $row['id'],
                    ],
                    [
                        'business_id' => $connection->business_id,
                        'parent_external_id' => $parent,
                        'name' => isset($row['name']) ? mb_substr((string) $row['name'], 0, 500) : null,
                        'status' => isset($row['status']) ? (string) $row['status'] : null,
                        'raw' => $row,
                        'synced_at' => now(),
                    ]
                );
                $count++;
            }
        }

        return $count;
    }

    private function syncInsightDays(
        MetaMarketingConnection $connection,
        CarbonImmutable $since,
        CarbonImmutable $until,
    ): int {
        $token = (string) ($connection->credentials()['access_token'] ?? '');
        $accountId = (string) $connection->ad_account_id;

        $response = Http::timeout(45)
            ->withToken($token)
            ->get('https://graph.facebook.com/v21.0/'.$accountId.'/insights', [
                'fields' => 'spend,impressions,clicks,campaign_id,adset_id,ad_id,date_start,date_stop',
                'level' => 'ad',
                'time_increment' => 1,
                'time_range' => json_encode([
                    'since' => $since->toDateString(),
                    'until' => $until->toDateString(),
                ]),
                'limit' => 500,
            ]);

        if ($response->status() === 429) {
            throw new InvalidArgumentException('Meta Marketing API rate-limited while syncing insights.');
        }

        if (! $response->successful()) {
            throw new InvalidArgumentException(
                'Meta insights sync failed (HTTP '.$response->status().').'
            );
        }

        $data = $response->json('data');
        if (! is_array($data)) {
            return 0;
        }

        $count = 0;
        foreach ($data as $row) {
            if (! is_array($row)) {
                continue;
            }

            $adId = isset($row['ad_id']) ? (string) $row['ad_id'] : null;
            $date = isset($row['date_start']) ? (string) $row['date_start'] : null;
            if ($adId === null || $date === null) {
                continue;
            }

            $spend = array_key_exists('spend', $row) && $row['spend'] !== null && $row['spend'] !== ''
                ? Money::of($row['spend'], 'Meta ad spend')
                : null;

            MetaAdInsightDay::query()->updateOrCreate(
                [
                    'meta_marketing_connection_id' => $connection->id,
                    'insight_date' => $date,
                    'level' => 'ad',
                    'external_id' => $adId,
                ],
                [
                    'business_id' => $connection->business_id,
                    'campaign_id' => isset($row['campaign_id']) ? (string) $row['campaign_id'] : null,
                    'adset_id' => isset($row['adset_id']) ? (string) $row['adset_id'] : null,
                    'ad_id' => $adId,
                    'spend' => $spend,
                    'impressions' => isset($row['impressions']) ? (int) $row['impressions'] : null,
                    'clicks' => isset($row['clicks']) ? (int) $row['clicks'] : null,
                    'currency' => 'LKR',
                    'raw' => $row,
                    'synced_at' => now(),
                ]
            );
            $count++;
        }

        return $count;
    }
}

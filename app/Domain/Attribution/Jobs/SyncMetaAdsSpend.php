<?php

namespace App\Domain\Attribution\Jobs;

use App\Domain\Attribution\Models\MetaMarketingConnection;
use App\Domain\Attribution\Services\MetaAdsSpendSyncService;
use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SyncMetaAdsSpend implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public function __construct(
        public readonly ?int $businessId = null,
    ) {}

    public function handle(MetaAdsSpendSyncService $sync, ModuleEntitlementService $entitlements): void
    {
        $query = MetaMarketingConnection::query()
            ->where('status', 'connected')
            ->orderBy('id');

        if ($this->businessId !== null) {
            $query->where('business_id', $this->businessId);
        }

        $query->chunkById(50, function ($connections) use ($sync, $entitlements): void {
            foreach ($connections as $connection) {
                $business = Business::query()->find($connection->business_id);
                if ($business === null) {
                    continue;
                }

                // Connection stays intact; sync resumes once the module is re-enabled.
                if (! $entitlements->isEnabled($business, BusinessModule::MetaAdsManager)) {
                    continue;
                }

                $sync->syncBusiness($business);
            }
        });
    }
}

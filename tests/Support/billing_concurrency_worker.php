<?php

/**
 * Concurrent AI usage billing worker for PostgreSQL tests.
 *
 * Args: business_id, idempotency_key
 */

use App\Domain\Billing\Enums\BillingUnit;
use App\Domain\Billing\Services\AiUsageBillingService;
use App\Domain\Businesses\Models\Business;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$businessId = (int) ($argv[1] ?? 0);
$idempotencyKey = (string) ($argv[2] ?? '');

if ($businessId < 1 || $idempotencyKey === '') {
    fwrite(STDERR, "usage: billing_concurrency_worker.php <business_id> <idempotency_key>\n");
    exit(2);
}

$business = Business::query()->findOrFail($businessId);

app(AiUsageBillingService::class)->recordUsageEvent(
    business: $business,
    idempotencyKey: $idempotencyKey,
    billingUnit: BillingUnit::SuccessfulAiReply,
    sourceEventType: 'assistant_message',
    quantity: 1,
    usageAt: now(),
);

echo "ok\n";
exit(0);

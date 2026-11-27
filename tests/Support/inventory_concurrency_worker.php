<?php

declare(strict_types=1);

use App\Domain\Businesses\Models\Business;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Products\Models\ProductVariant;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$businessId = (int) ($argv[1] ?? 0);
$variantId = (int) ($argv[2] ?? 0);
$worker = (int) ($argv[3] ?? 0);

if ($businessId < 1 || $variantId < 1 || $worker < 1) {
    fwrite(STDERR, "Invalid worker arguments\n");
    exit(1);
}

$business = Business::query()->findOrFail($businessId);
$variant = ProductVariant::query()->findOrFail($variantId);

app(StockMovementService::class)->receive($business, $variant, [
    'quantity' => 1,
    'reason' => 'Concurrent worker '.$worker,
    'idempotency_key' => 'conc-worker-'.$variantId.'-'.$worker,
]);

fwrite(STDOUT, "ok worker={$worker}\n");
exit(0);

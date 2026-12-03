<?php

declare(strict_types=1);

use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Products\Models\ProductVariant;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$businessId = (int) ($argv[1] ?? 0);
$variantId = (int) ($argv[2] ?? 0);
$worker = (int) ($argv[3] ?? 0);
$idempotencyKey = (string) ($argv[4] ?? '');
$quantity = (int) ($argv[5] ?? 1);

if ($businessId < 1 || $variantId < 1 || $worker < 1 || $idempotencyKey === '') {
    fwrite(STDERR, "Invalid worker arguments\n");
    exit(1);
}

$business = Business::query()->findOrFail($businessId);
$variant = ProductVariant::query()->findOrFail($variantId);

try {
    $order = app(OrderService::class)->createDraft($business, [
        'items' => [
            ['product_variant_id' => $variant->id, 'quantity' => $quantity],
        ],
        'customer_name' => 'Concurrency Customer',
        'idempotency_key' => $idempotencyKey,
    ]);
} catch (OrderException $exception) {
    fwrite(STDOUT, 'mismatch worker='.$worker.' message='.$exception->getMessage()."\n");
    exit(2);
}

fwrite(STDOUT, sprintf("ok worker=%d order=%d\n", $worker, $order->id));
exit(0);

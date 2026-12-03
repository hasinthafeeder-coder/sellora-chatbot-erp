<?php

declare(strict_types=1);

use App\Domain\Businesses\Models\Business;
use App\Domain\Fulfilment\Exceptions\FulfilmentException;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Orders\Models\Order;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$businessId = (int) ($argv[1] ?? 0);
$orderId = (int) ($argv[2] ?? 0);
$orderItemId = (int) ($argv[3] ?? 0);
$userId = (int) ($argv[4] ?? 0);
$worker = (int) ($argv[5] ?? 0);
$quantity = (int) ($argv[6] ?? 1);

if ($businessId < 1 || $orderId < 1 || $orderItemId < 1 || $userId < 1 || $worker < 1 || $quantity < 1) {
    fwrite(STDERR, "Invalid worker arguments\n");
    exit(1);
}

$business = Business::query()->findOrFail($businessId);
$order = Order::query()->findOrFail($orderId);
$user = User::query()->findOrFail($userId);

try {
    $batch = app(FulfilmentService::class)->fulfil($business, $order, $user, [
        'lines' => [
            ['order_item_id' => $orderItemId, 'quantity' => $quantity],
        ],
        // Intentionally omit idempotency_key: concurrent callers must still
        // be serialised by lockForUpdate so stock cannot be issued twice.
    ]);

    fwrite(STDOUT, sprintf("ok worker=%d batch=%d\n", $worker, $batch->id));
    exit(0);
} catch (FulfilmentException $exception) {
    fwrite(STDOUT, sprintf("rejected worker=%d message=%s\n", $worker, $exception->getMessage()));
    exit(0);
}

<?php

declare(strict_types=1);

use App\Domain\Attribution\Services\DeliveredOrderConversionRecorder;
use App\Domain\Attribution\Services\MetaConversionDispatcher;
use App\Domain\Businesses\Models\Business;
use App\Domain\Orders\Models\Order;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = (string) ($argv[1] ?? '');
$id = (int) ($argv[2] ?? 0);
$worker = (int) ($argv[3] ?? 0);

config([
    'meta.graph_version' => 'v21.0',
    'meta.capi.enabled' => true,
    'meta.capi.lease_seconds' => 300,
]);

if ($mode === 'record') {
    // Only the outbox row is under test; the send job is not run here.
    Queue::fake();
    $order = Order::query()->findOrFail($id);
    $business = Business::query()->findOrFail($order->business_id);

    $event = app(DeliveredOrderConversionRecorder::class)->recordDeliveredOrder($business, $order, now());
    fwrite(STDOUT, sprintf("event worker=%d id=%s\n", $worker, $event?->id ?? 'null'));
    exit($event === null ? 1 : 0);
}

if ($mode === 'dispatch') {
    $sends = 0;
    Http::fake(function () use (&$sends) {
        $sends++;
        usleep(400_000);

        return Http::response(['events_received' => 1], 200);
    });

    $event = app(MetaConversionDispatcher::class)->dispatch($id);
    fwrite(STDOUT, sprintf("dispatch worker=%d sends=%d status=%s\n", $worker, $sends, $event?->status?->value ?? 'null'));
    exit(0);
}

fwrite(STDERR, "Invalid worker arguments\n");
exit(1);

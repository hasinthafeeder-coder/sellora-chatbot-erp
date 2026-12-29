<?php

declare(strict_types=1);

use App\Domain\Businesses\Models\Business;
use App\Domain\Delivery\Enums\DeliverySource;
use App\Domain\Delivery\Exceptions\DeliveryOutcomeException;
use App\Domain\Delivery\Models\OrderDeliveryOutcome;
use App\Domain\Delivery\Services\OrderDeliveryService;
use App\Domain\Delivery\Services\OrderQuantityResolutionService;
use App\Domain\Integrations\Feeder\Services\FeederWebhookEventProcessor;
use App\Domain\Orders\Models\Order;
use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Queue;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = (string) ($argv[1] ?? '');
$id = (int) ($argv[2] ?? 0);
$worker = (int) ($argv[3] ?? 0);

// Only delivery state and the outbox row are under test; send jobs are not run.
Queue::fake();

if ($mode === 'deliver') {
    $userId = (int) ($argv[4] ?? 0);
    $quantity = (int) ($argv[5] ?? 1);
    $order = Order::query()->findOrFail($id);
    $business = Business::query()->findOrFail($order->business_id);
    $item = $order->items()->orderBy('id')->firstOrFail();

    try {
        $outcome = app(OrderDeliveryService::class)->recordOutcome($business, $order, [
            'outcome' => 'delivered',
            'source' => DeliverySource::Staff,
            'actor' => User::query()->findOrFail($userId),
            'lines' => [['order_item_id' => $item->id, 'quantity' => $quantity]],
            'occurred_at' => now(),
            'idempotency_key' => 'concurrency-worker-'.$worker,
        ]);
        fwrite(STDOUT, sprintf("deliver worker=%d result=ok id=%d\n", $worker, $outcome->id));
    } catch (DeliveryOutcomeException $e) {
        fwrite(STDOUT, sprintf("deliver worker=%d result=rejected code=%s\n", $worker, $e->errorCode));
    }
    exit(0);
}

if ($mode === 'void' || $mode === 'redeliver') {
    $userId = (int) ($argv[4] ?? 0);
    $quantity = (int) ($argv[5] ?? 1);
    $target = OrderDeliveryOutcome::query()->with('lines')->findOrFail($id);
    $order = Order::query()->findOrFail($target->order_id);
    $business = Business::query()->findOrFail($order->business_id);
    $actor = User::query()->findOrFail($userId);

    try {
        $result = $mode === 'void'
            ? app(OrderDeliveryService::class)->voidOutcome($business, $order, $actor, (int) $target->id, [
                'reason' => 'Concurrency void',
                'idempotency_key' => 'concurrency-void-'.$worker,
            ])
            : app(OrderDeliveryService::class)->recordRedelivery($business, $order, $actor, (int) $target->id, [
                'lines' => [['order_item_id' => (int) $target->lines->first()->order_item_id, 'quantity' => $quantity]],
                'occurred_at' => now(),
                'reason' => 'Concurrency redelivery',
                'idempotency_key' => 'concurrency-redeliver-'.$worker,
            ]);
        fwrite(STDOUT, sprintf("%s worker=%d result=ok id=%d conversion=%s\n", $mode, $worker, $result->outcome->id, $result->conversion ?? 'none'));
    } catch (DeliveryOutcomeException $e) {
        fwrite(STDOUT, sprintf("%s worker=%d result=rejected code=%s\n", $mode, $worker, $e->errorCode));
    }
    exit(0);
}

if ($mode === 'resolve') {
    $userId = (int) ($argv[4] ?? 0);
    $quantity = (int) ($argv[5] ?? 1);
    $order = Order::query()->findOrFail($id);
    $business = Business::query()->findOrFail($order->business_id);
    $item = $order->items()->orderBy('id')->firstOrFail();

    try {
        $resolution = app(OrderQuantityResolutionService::class)->resolve($business, $order, User::query()->findOrFail($userId), [
            'lines' => [['order_item_id' => $item->id, 'quantity' => $quantity]],
            'reason' => 'Concurrency resolution',
            'idempotency_key' => 'concurrency-resolve-'.$worker,
        ]);
        fwrite(STDOUT, sprintf("resolve worker=%d result=ok id=%d\n", $worker, $resolution->id));
    } catch (DeliveryOutcomeException $e) {
        fwrite(STDOUT, sprintf("resolve worker=%d result=rejected code=%s\n", $worker, $e->errorCode));
    }
    exit(0);
}

if ($mode === 'feeder-process') {
    $status = app(FeederWebhookEventProcessor::class)->process($id);
    fwrite(STDOUT, sprintf("feeder worker=%d status=%s\n", $worker, $status?->value ?? 'null'));
    exit(0);
}

fwrite(STDERR, "Invalid worker arguments\n");
exit(1);

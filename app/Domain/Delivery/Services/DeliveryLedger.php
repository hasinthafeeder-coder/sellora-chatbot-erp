<?php

namespace App\Domain\Delivery\Services;

use App\Domain\Delivery\Enums\DeliveryOutcome;
use App\Domain\Delivery\Exceptions\DeliveryOutcomeException;
use App\Domain\Delivery\Models\OrderDeliveryOutcome;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Recomputes per-line delivery, resolution and issue quantities from the
 * append-only records and compares them with the order_items counters.
 * Corrections are only applied when everything reconciles.
 */
class DeliveryLedger
{
    /**
     * @param  Collection<int, OrderItem>  $items  locked items keyed by id
     *
     * @throws DeliveryOutcomeException
     */
    public function assertReconciled(Order $order, Collection $items): void
    {
        $expected = $this->fromRecords($order, $items);

        foreach ($items as $itemId => $item) {
            $row = $expected[(int) $itemId];

            if ($row['delivered'] !== (int) $item->delivered_quantity
                || $row['failed'] !== (int) $item->failed_delivery_quantity
                || $row['resolved'] !== (int) $item->resolved_unfulfilled_quantity
                || $row['returned'] !== (int) $item->returned_quantity
                || $row['sellable_returned'] !== (int) $item->sellable_returned_quantity
                || $row['returned'] > $row['failed']
                || $row['issued_batches'] !== (int) $item->fulfilled_quantity
                || $row['issued_stock'] !== (int) $item->fulfilled_quantity
                || $row['restocked'] !== $row['sellable_returned']) {
                throw new DeliveryOutcomeException(
                    'ledger_mismatch',
                    'Delivery, fulfilment and stock records for line #'.$itemId.' do not reconcile. Staff review is required before any correction.',
                );
            }
        }
    }

    /**
     * @param  Collection<int, OrderItem>  $items
     * @return array<int, array{delivered: int, failed: int, resolved: int, returned: int, sellable_returned: int, restocked: int, issued_batches: int, issued_stock: int}>
     */
    private function fromRecords(Order $order, Collection $items): array
    {
        $result = [];
        foreach ($items as $itemId => $item) {
            $result[(int) $itemId] = [
                'delivered' => 0,
                'failed' => 0,
                'resolved' => 0,
                'returned' => 0,
                'sellable_returned' => 0,
                'restocked' => 0,
                'issued_batches' => 0,
                'issued_stock' => 0,
            ];
        }

        $outcomes = OrderDeliveryOutcome::query()
            ->where('business_id', $order->business_id)
            ->where('order_id', $order->id)
            ->with('lines')
            ->get()
            ->keyBy('id');

        foreach ($outcomes as $outcome) {
            $sign = 1;
            $effect = $outcome->outcome;

            if ($outcome->outcome === DeliveryOutcome::Voided) {
                $target = $outcomes->get((int) $outcome->corrects_outcome_id);
                if ($target === null) {
                    throw new DeliveryOutcomeException('ledger_mismatch', 'A void refers to an outcome outside this order.');
                }
                $sign = -1;
                $effect = $target->outcome;
                $lines = $target->lines;
            } else {
                $lines = $outcome->lines;
            }

            [$deliveredDelta, $failedDelta] = $effect->counterEffect();

            foreach ($lines as $line) {
                $itemId = (int) $line->order_item_id;
                if (! isset($result[$itemId])) {
                    throw new DeliveryOutcomeException('ledger_mismatch', 'A delivery record refers to a line outside this order.');
                }
                $result[$itemId]['delivered'] += $sign * $deliveredDelta * (int) $line->quantity;
                $result[$itemId]['failed'] += $sign * $failedDelta * (int) $line->quantity;
            }
        }

        $resolved = DB::table('order_quantity_resolution_lines')
            ->join('order_quantity_resolutions', 'order_quantity_resolutions.id', '=', 'order_quantity_resolution_lines.order_quantity_resolution_id')
            ->where('order_quantity_resolutions.business_id', $order->business_id)
            ->where('order_quantity_resolutions.order_id', $order->id)
            ->groupBy('order_quantity_resolution_lines.order_item_id')
            ->selectRaw('order_quantity_resolution_lines.order_item_id as item_id, SUM(order_quantity_resolution_lines.quantity) as qty')
            ->pluck('qty', 'item_id');

        $batches = DB::table('fulfilment_batch_lines')
            ->join('fulfilment_batches', 'fulfilment_batches.id', '=', 'fulfilment_batch_lines.fulfilment_batch_id')
            ->leftJoin('stock_movements', 'stock_movements.id', '=', 'fulfilment_batch_lines.stock_movement_id')
            ->where('fulfilment_batches.business_id', $order->business_id)
            ->where('fulfilment_batches.order_id', $order->id)
            ->groupBy('fulfilment_batch_lines.order_item_id')
            ->selectRaw('fulfilment_batch_lines.order_item_id as item_id, SUM(fulfilment_batch_lines.quantity) as batch_qty, SUM(-COALESCE(stock_movements.quantity_delta, 0)) as stock_qty')
            ->get();

        $returned = DB::table('order_return_receipt_lines')
            ->join('order_return_receipts', 'order_return_receipts.id', '=', 'order_return_receipt_lines.order_return_receipt_id')
            ->leftJoin('stock_movements', 'stock_movements.id', '=', 'order_return_receipt_lines.stock_movement_id')
            ->where('order_return_receipts.business_id', $order->business_id)
            ->where('order_return_receipts.order_id', $order->id)
            ->groupBy('order_return_receipt_lines.order_item_id')
            ->selectRaw('order_return_receipt_lines.order_item_id as item_id, SUM(order_return_receipt_lines.received_quantity) as received_qty, SUM(order_return_receipt_lines.sellable_quantity) as sellable_qty, SUM(COALESCE(stock_movements.quantity_delta, 0)) as restock_qty')
            ->get();

        foreach ($result as $itemId => $_) {
            $result[$itemId]['resolved'] = (int) ($resolved[$itemId] ?? 0);
        }

        foreach ($returned as $row) {
            $itemId = (int) $row->item_id;
            if (isset($result[$itemId])) {
                $result[$itemId]['returned'] = (int) $row->received_qty;
                $result[$itemId]['sellable_returned'] = (int) $row->sellable_qty;
                $result[$itemId]['restocked'] = (int) $row->restock_qty;
            }
        }

        foreach ($batches as $row) {
            $itemId = (int) $row->item_id;
            if (isset($result[$itemId])) {
                $result[$itemId]['issued_batches'] = (int) $row->batch_qty;
                $result[$itemId]['issued_stock'] = (int) $row->stock_qty;
            }
        }

        return $result;
    }
}

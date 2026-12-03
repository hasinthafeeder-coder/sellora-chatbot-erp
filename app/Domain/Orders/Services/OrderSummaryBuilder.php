<?php

namespace App\Domain\Orders\Services;

use App\Domain\Chatbot\Services\BusinessKnowledgeService;
use App\Domain\Chatbot\Support\BankAccountMask;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Models\OrderItem;
use App\Domain\Orders\Support\Money;

/**
 * REQ-DELIV-Q - customer-facing order summaries built ONLY from persisted snapshots.
 *
 * Lines, unit prices, delivery fee, subtotal and total are read from the order
 * and its items. The live catalog is never consulted, so a later catalog price
 * change cannot alter a summary. Delivery fees are never invented: when no fee
 * was snapshotted, the summary says it is still to be confirmed and does not
 * present a fabricated grand total (Task 32 §6.2).
 *
 * The summary never states that an order is confirmed, paid, dispatched or
 * delivered. Bank details are the current tenant's only (via the order's
 * business) and appear only for bank-transfer orders.
 */
class OrderSummaryBuilder
{
    public const PAYMENT_COD = 'cod';

    public const PAYMENT_BANK_TRANSFER = 'bank_transfer';

    public const PAYMENT_OTHER = 'other';

    public function __construct(
        private readonly BusinessKnowledgeService $knowledge,
    ) {}

    /**
     * Structured summary from persisted snapshots.
     *
     * @param  bool  $maskBank  Mask the account number (use for logs / message metadata).
     * @return array{
     *     order_id: int,
     *     status: string,
     *     currency: string,
     *     lines: list<array{
     *         product_name: string,
     *         variant_name: ?string,
     *         sku: string,
     *         quantity: int,
     *         unit_price: string,
     *         list_unit_price: ?string,
     *         is_negotiated: bool,
     *         line_total: string
     *     }>,
     *     subtotal: string,
     *     delivery_fee: ?string,
     *     total: ?string,
     *     payment_method: ?string,
     *     payment_kind: ?string,
     *     cod_available: ?bool,
     *     bank: array<string, ?string>|null
     * }
     */
    public function build(Order $order, bool $maskBank = false): array
    {
        $order->loadMissing(['items', 'business']);

        $lines = $order->items->map(fn (OrderItem $item): array => [
            'product_name' => (string) $item->product_name,
            'variant_name' => $item->variant_name !== null ? (string) $item->variant_name : null,
            'sku' => (string) $item->sku,
            'quantity' => (int) $item->quantity,
            'unit_price' => Money::of($item->unit_price, 'Unit price'),
            'list_unit_price' => $item->is_negotiated && $item->list_unit_price !== null
                ? Money::of($item->list_unit_price, 'List unit price')
                : null,
            'is_negotiated' => (bool) $item->is_negotiated,
            'line_total' => Money::of($item->line_total, 'Line total'),
        ])->values()->all();

        $deliveryFee = $order->hasSnapshottedDeliveryFee()
            ? Money::of($order->delivery_fee_amount, 'Delivery fee')
            : null;

        $paymentMethod = $this->nullableString($order->payment_method);
        $kind = $this->classifyPayment($paymentMethod);

        $record = null;
        $bank = null;
        $codAvailable = null;

        if ($order->business !== null) {
            $record = $this->knowledge->findForBusiness($order->business);
            $codAvailable = $record?->cod_available;

            if ($kind === self::PAYMENT_BANK_TRANSFER) {
                $bank = $this->knowledge->customerSafeBankDetails($order->business, $record);

                if ($bank !== null && $maskBank) {
                    $bank['account_number'] = BankAccountMask::mask($bank['account_number']);
                }
            }
        }

        return [
            'order_id' => (int) $order->id,
            'status' => $order->status?->value ?? 'proposed',
            'currency' => (string) ($order->currency ?: 'LKR'),
            'lines' => $lines,
            'subtotal' => Money::of($order->subtotal, 'Subtotal'),
            'delivery_fee' => $deliveryFee,
            // Grand total is only meaningful once a delivery fee has been snapshotted.
            'total' => $deliveryFee !== null ? Money::of($order->total, 'Total') : null,
            'payment_method' => $paymentMethod,
            'payment_kind' => $kind,
            'cod_available' => $codAvailable,
            'bank' => $bank,
        ];
    }

    /**
     * Customer-facing plain-text summary (full bank details when bank transfer).
     */
    public function render(Order $order): string
    {
        return $this->renderSummary($this->build($order));
    }

    /**
     * @param  array<string, mixed>  $summary  Output of build().
     */
    public function renderSummary(array $summary): string
    {
        $currency = (string) $summary['currency'];
        $money = static fn (string $amount): string => $currency.' '.$amount;

        $lines = [
            sprintf('Order summary (reference #%d) - recorded for staff review, not yet confirmed:', $summary['order_id']),
        ];

        foreach ($summary['lines'] as $line) {
            $label = $line['product_name'];
            if ($line['variant_name'] !== null && $line['variant_name'] !== '' && $line['variant_name'] !== $line['product_name']) {
                $label .= ' ('.$line['variant_name'].')';
            }

            $entry = sprintf(
                '- %d x %s @ %s = %s',
                $line['quantity'],
                $label,
                $money($line['unit_price']),
                $money($line['line_total']),
            );

            if ($line['is_negotiated'] && $line['list_unit_price'] !== null) {
                $entry .= sprintf(' (agreed price; list price %s)', $money($line['list_unit_price']));
            }

            $lines[] = $entry;
        }

        $lines[] = 'Items subtotal: '.$money($summary['subtotal']);

        if ($summary['delivery_fee'] !== null) {
            $lines[] = 'Delivery fee: '.$money($summary['delivery_fee']);
            $lines[] = 'Order total: '.$money((string) $summary['total']);
        } else {
            $lines[] = 'Delivery fee: to be confirmed by our team';
            $lines[] = 'Order total: to be confirmed once the delivery fee is known';
        }

        foreach ($this->paymentLines($summary) as $paymentLine) {
            $lines[] = $paymentLine;
        }

        $lines[] = 'Our team will review this order and confirm it. Nothing is confirmed, paid or dispatched until then.';

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $summary
     * @return list<string>
     */
    private function paymentLines(array $summary): array
    {
        $kind = $summary['payment_kind'] ?? null;

        if ($kind === self::PAYMENT_COD) {
            $lines = ['Payment: Cash on delivery - payment is collected by our team on delivery and recorded then.'];

            if (($summary['cod_available'] ?? null) !== true) {
                $lines[] = 'Our team will confirm that cash on delivery is available for your order.';
            }

            return $lines;
        }

        if ($kind === self::PAYMENT_BANK_TRANSFER) {
            $bank = $summary['bank'] ?? null;

            if ($bank === null) {
                return [
                    'Payment: Bank transfer - bank details are not configured yet; our team will share them with you.',
                    'Payment is only marked as received after our team verifies it.',
                ];
            }

            $lines = ['Payment: Bank transfer'];

            foreach ([
                'Bank' => $bank['bank_name'] ?? null,
                'Account name' => $bank['account_name'] ?? null,
                'Account number' => $bank['account_number'] ?? null,
                'Branch' => $bank['branch'] ?? null,
                'Instructions' => $bank['instructions'] ?? null,
            ] as $label => $value) {
                if (is_string($value) && $value !== '') {
                    $lines[] = '  '.$label.': '.$value;
                }
            }

            $lines[] = 'Payment is only marked as received after our team verifies it; sending proof does not confirm payment.';

            return $lines;
        }

        if (is_string($summary['payment_method'] ?? null) && $summary['payment_method'] !== '') {
            return ['Payment method: '.$summary['payment_method'].' - our team will confirm payment details.'];
        }

        return ['Payment method: not specified yet - our team will confirm it with you.'];
    }

    public function classifyPayment(?string $method): ?string
    {
        if ($method === null) {
            return null;
        }

        $normalized = strtolower(trim((string) preg_replace('/[^a-z]+/i', ' ', $method)));

        if ($normalized === 'cod' || str_contains($normalized, 'cash on delivery')) {
            return self::PAYMENT_COD;
        }

        if (str_contains($normalized, 'bank') || str_contains($normalized, 'transfer')) {
            return self::PAYMENT_BANK_TRANSFER;
        }

        return self::PAYMENT_OTHER;
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}

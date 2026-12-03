<?php

namespace App\Domain\Orders\Services;

/**
 * Normalizes structured order-proposal payloads into the validation boundary shape.
 *
 * Foundation for Task 36 chat wiring — this service does not call the AI provider
 * and does not persist orders. AI proposals must pass OrderProposalValidator
 * before OrderService may create a `proposed` draft.
 */
class OrderExtractionService
{
    /**
     * Allow-list fields from an untrusted structured extraction payload.
     *
     * Unknown keys are dropped. Commercial/auth fields that must never authorize
     * or price an order are retained only so the validator can reject tampering.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function fromStructuredPayload(array $payload): array
    {
        $items = [];

        if (isset($payload['items']) && is_array($payload['items'])) {
            foreach ($payload['items'] as $item) {
                if (! is_array($item)) {
                    continue;
                }

                $normalized = [
                    'product_variant_id' => $item['product_variant_id'] ?? null,
                    'quantity' => $item['quantity'] ?? null,
                ];

                // Preserve claimed commercial fields for tamper detection only.
                // `negotiated_unit_price` / `is_negotiated` are REQ-NEG candidates only: the
                // validator enforces the variant's minimum selling price server-side.
                foreach ([
                    'unit_price',
                    'line_total',
                    'product_name',
                    'sku',
                    'variant_name',
                    'negotiated_unit_price',
                    'is_negotiated',
                ] as $field) {
                    if (array_key_exists($field, $item)) {
                        $normalized[$field] = $item[$field];
                    }
                }

                $items[] = $normalized;
            }
        }

        $proposal = [
            'items' => $items,
        ];

        foreach ([
            'customer_id',
            'customer_name',
            'customer_phone',
            'customer_phone_secondary',
            'delivery_address',
            'postal_code',
            'payment_method',
            'idempotency_key',
            'conversation_id',
            'customer_confirmed',
            'replace_existing_proposal',
            // Retained for validator rejection — never used as authorization/pricing.
            'business_id',
            'status',
            'subtotal',
            'total',
            'currency',
        ] as $field) {
            if (array_key_exists($field, $payload)) {
                $proposal[$field] = $payload[$field];
            }
        }

        return $proposal;
    }
}

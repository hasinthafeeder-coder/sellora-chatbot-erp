# Order extraction

## Purpose

Turn a sales conversation into a structured order **proposal**.

## Allowed proposal fields

The AI may propose:

- intent (dropped at extraction boundary; not persisted)
- product / variant reference as `product_variant_id`
- quantity
- customer name / phone / optional `customer_id`
- payment method
- delivery address
- conversation / idempotency metadata

## Required validation before persistence

`OrderProposalValidator` independently verifies against the active business catalog:

- product / variant exists in the resolved business
- product is active and variant is available
- quantity is a positive integer
- selling price and totals come from catalog (`DECIMAL` money helpers)
- optional customer / conversation belong to the same business
- proposal-supplied `business_id`, `status`, and mismatched commercial fields are rejected

Invalid proposals are not persisted. Valid proposals may be stored only as `proposed` via `OrderService::createProposed` — never as a confirmed sale.

## Safety rule

```text
proposal → validation → business rules → application service → database
```

The AI is not the source of truth and must not create orders directly.

## Status

- `OrderExtractionService::fromStructuredPayload` — allow-lists structured payloads (Task 29)
- `OrderProposalValidator` — catalog validation boundary (Task 29)
- Chat turn → extraction → persistence wiring remains Task 36

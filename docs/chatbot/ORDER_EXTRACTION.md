# Order extraction

## Purpose

Turn a sales conversation into a structured order **proposal**.

## Allowed proposal fields

The AI may propose:

- intent (dropped at extraction boundary; not persisted)
- product / variant reference as `product_variant_id`
- quantity
- customer full name
- primary + secondary contact numbers
- delivery address + postal code
- optional `customer_id`
- payment method
- `customer_confirmed` (chat gate only — not ERP confirmation)
- `replace_existing_proposal` (accepted for extraction compatibility; see contract below)
- conversation / idempotency metadata

## Chat persistence gate (Task 36)

`ChatOrderProposalPipeline` persists a `proposed` order only when extraction is ready **and**:

1. `customer_confirmed` is true (explicit customer confirmation of an itemized summary)
2. All five customer detail fields are present and non-empty
3. Primary and secondary phones are distinct
4. Catalog validation succeeds

Missing details or missing confirmation soft-skip persistence without breaking the customer reply.
A second confirmation in the same conversation **always reuses** the existing open `proposed` order.

### `replace_existing_proposal` contract (Phase 4B)

| Input | Behavior |
| --- | --- |
| `false` / omitted | Skip create; return existing open `proposed` for the conversation |
| `true` | **Same as false today.** Flag is recorded in assistant metadata (`replace_existing_proposal_requested=true`, `replace_existing_proposal_applied=false`) but does **not** close, supersede, or replace the prior proposal |

Rationale: there is no approved supersede/close status or soft-close rule for proposals (Task 32 / business rules still blocked). Creating a second open `proposed` row without closing the first was the prior unsafe implication and is disabled until a business rule is approved. Do not invent a superseded status or migration for this.

This chat gate is **not** authorized business-member ERP confirmation (LD-1). Task 32 remains blocked.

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
- `ChatOrderProposalPipeline` — chat/WhatsApp/Messenger/IG turn → extraction → customer-confirm + detail gate → validate → `CreateProposedOrderAction` (`proposed` only; Task 36)
- Invalid / not-ready / unconfirmed extractions do not persist orders and do not break customer-visible replies
- ERP confirmation / stock deduction remain Task 32 (blocked)

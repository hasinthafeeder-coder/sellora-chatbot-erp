# Sellora — Stage 4 Delivery Outcomes Specification V1

**Status:** **APPROVED for local implementation** (decisions in §11 confirmed 2026-12-25). Not deployed. No production migration, cron or infrastructure change is authorised by this document.
**Authority:** Subordinate to `SELLORA_BUSINESS_RULES_V1.md`, `SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` (LD-1 – LD-17) and `SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1.md`. Where this document conflicts with them, they govern.

---

## 1. Scope

1. Tenant staff record delivery outcomes (delivered / failed, per line and quantity) on the Sellora order page.
2. Feeder resellers report outcomes to Sellora through a signed webhook (`order.delivered`, `order.delivery_failed`, `order.cancelled`).
3. Both paths converge on one domain service, `OrderDeliveryService`. It invokes the Stage 3 `DeliveredOrderConversionRecorder` only when the order-level completion condition (§6) is met.

Audit baseline (2026-12-25, HEAD `da64d2b` + uncommitted Stages 1–3): no delivery recording existed in Sellora (no route, table, status or UI), and the Feeder integration was outbound-only (Sellora → Feeder `/api/integration/v1`). There was no inbound Feeder contract to stay compatible with; the inbound contract in §5.4 is new and leaves the outbound client untouched.

---

## 2. Conformance

| Rule | Implementation |
|---|---|
| LD-3 distinct states | `orders.status` stays `confirmed`. Delivery is tracked in its own tables and per-line counters. |
| LD-6 / LD-7 stock | Delivery never moves stock. Only already issued (fulfilled) quantity can be delivered or failed. |
| LD-9 COD | Unchanged: COD collection still requires ≥ 1 fulfilled unit. Delivery never marks payment. |
| LD-12 | Each outcome stores outcome, line quantities, `occurred_at`, source and actor (staff user or Feeder connection). Evidence attachments are deferred. |
| LD-13 | Failed outcomes never restore stock. Return receipt is out of scope. |
| LD-14 / LD-16 / LD-17 | No refunds, reversals, returns, COGS or revenue recognition. |
| LD-15 | Business-scoped rows; append-only history; existing `SecurityAuditLogger`, lifecycle events and staff inbox only. |
| Roles (§32) | Existing boundary (`belongsToCurrentBusiness`), as for confirm / fulfil / payment. No new role. |
| AI boundary | AI and customers cannot record delivery. |
| Shopify / WooCommerce | Untouched. |

---

## 3. Delivery model

Per order line:

```text
delivered_quantity + failed_delivery_quantity <= fulfilled_quantity <= quantity
```

- **Outcome kinds:** `delivered`, `failed`. Persisted on `order_delivery_outcomes.outcome`.
- **Sources:** `staff`, `feeder`.
- **Line terminal:** `delivered_quantity + failed_delivery_quantity = quantity` (ordered). Terminal state is never inferred from missing records.
- **Order delivery complete:** every line is terminal **and** total delivered quantity > 0.
- Failed quantity is terminal for that quantity. Re-delivery of failed goods needs the (future) return-receipt / correction workflow.
- Unfulfilled quantity can never become terminal: LD-5 resolution of remaining quantity is not implemented, so an order with unfulfilled quantity never completes (§12).

---

## 4. Data model (implemented)

| Table / column | Purpose |
|---|---|
| `order_items.delivered_quantity`, `order_items.failed_delivery_quantity` | Unsigned counters maintained only by `OrderDeliveryService` under the order row lock. PostgreSQL CHECK enforces the §3 inequality. |
| `order_delivery_outcomes` | `business_id`, `order_id`, `outcome`, `source`, `recorded_by_user_id`, `feeder_connection_id`, `feeder_webhook_event_id`, `idempotency_key`, `occurred_at`, `reason`, `notes`. Unique `(business_id, idempotency_key)`. Append-only. |
| `order_delivery_outcome_lines` | `order_delivery_outcome_id`, `order_item_id`, `quantity` (> 0). Unique per outcome and item. |
| `feeder_webhook_events` | Inbound inbox: `feeder_connection_id`, `business_id`, `external_event_id`, `event_type`, `status`, `error_code`, `order_reference`, `order_id`, allow-listed `payload`, `payload_hash`, `attempts`, `received_at`, `processed_at`. Unique `(feeder_connection_id, external_event_id)`. |

---

## 5. Workflows

### 5.1 `OrderDeliveryService::recordOutcome()`

One transaction:

1. Order must belong to the business; lock the order (`FOR UPDATE`, business-scoped) and its items.
2. Idempotency: an existing `(business_id, idempotency_key)` returns the original outcome when order, outcome and lines match; any mismatch is rejected (`idempotency_conflict`).
3. Validate: order `confirmed`; outcome kind; lines belong to the order; positive integer quantities; per line `delivered + failed + qty <= fulfilled`; failed outcomes need a reason; timestamp rules (§5.3). When a Feeder event omits lines, every line's issued-but-unaccounted quantity is used; nothing eligible is rejected (`nothing_eligible`).
4. Insert outcome and lines; increment the counters.
5. If the order is now delivery-complete (§3), call `DeliveredOrderConversionRecorder::recordDeliveredOrder($business, $order, $eventTime)` with `$eventTime` = latest `occurred_at` among the order's delivered outcomes. The recorder inserts in a savepoint and queues the send job only after the outermost commit.
6. After commit (best-effort): `order.delivery_recorded` lifecycle event.

Meta availability never affects these steps.

### 5.2 Staff path

| Item | Implementation |
|---|---|
| Route | `POST /orders/{order}/deliveries` → `orders.deliveries.store` (auth + business context; shared core, not module-gated) |
| Authorization | `OrderPolicy::recordDelivery` = `belongsToCurrentBusiness`; controller also asserts business ownership |
| Form | Per-line quantity (defaults to issued-but-unaccounted), outcome, delivered-at (business timezone, default now), reason (required for failed), optional note (≤ 500), hidden idempotency key |
| Audit | `SecurityAuditLogger` `order.delivery_recorded` + lifecycle event |

### 5.3 Timestamp rules (both paths)

- `occurred_at` must not be later than **now + 5 minutes** (clock-skew tolerance). Later is rejected (`occurred_at_in_future`).
- `occurred_at` must not be earlier than **now − 7 days**. Earlier is rejected (`occurred_at_too_old`).

### 5.4 Feeder webhook contract V1 (inbound, new)

> **Superseded by contract V1.1** in `SELLORA_STAGE_4_2_DELIVERY_LIFECYCLE_V1.md` §6. The main changes are: omitted `lines` are accepted only for a fully issued order with no prior outcome and no other unresolved event; expired grants are rejected; production requires a dedicated `FEEDER_WEBHOOK_SECRET`; nonces are stored durably; and the sweep is scheduled every 10 minutes. The V1 text below is kept for history.

**Endpoint:** `POST /integrations/feeder/webhook`. Disabled (`404`) unless `FEEDER_WEBHOOK_ENABLED=true` and a signing secret is configured. CSRF-exempt, rate-limited (`FEEDER_WEBHOOK_RATE_LIMIT_PER_MINUTE`, default 120 per IP).

**Signing** — the existing Feeder integration scheme (`FeederCanonicalRequest`):

```text
canonical = {timestamp}\n{nonce}\n{METHOD}\n{path_with_query}\n{sha256_hex(raw_body)}
signature = hex(HMAC-SHA256(secret, canonical))
```

Secret: `FEEDER_WEBHOOK_SECRET`, falling back to `FEEDER_INTEGRATION_CLIENT_SECRET` when unset.

| Header | Rule |
|---|---|
| `X-Feeder-Client-Id` | Must equal `FEEDER_INTEGRATION_CLIENT_ID` |
| `X-Feeder-Timestamp` | Unix seconds; within ±300 s |
| `X-Feeder-Nonce` | 16–128 chars `[A-Za-z0-9_-]`; single use within the window |
| `X-Feeder-Signature` | Lower-case hex HMAC, constant-time compared |
| `X-Feeder-Grant` | Raw grant token of the reseller's connection (as Sellora sends outbound); must match the stored token of the connection named by `grant_uuid` |

**Body (JSON):**

| Field | Required | Rule |
|---|---|---|
| `event_id` | yes | ≤ 191 chars `[A-Za-z0-9._:-]`; unique per connection |
| `event_type` | yes | `order.delivered` · `order.delivery_failed` · `order.cancelled` |
| `grant_uuid` | yes | Active, non-revoked Feeder connection |
| `occurred_at` | yes | ISO-8601 with offset |
| `order_reference` | yes | Sellora order number as shown on the order page (`Order #123` → `123`; optional leading `#`) |
| `lines` | no | `[{order_item_id, quantity}]`; omitted = all issued-but-unaccounted quantity |
| `reason` | no | ≤ 120 chars (failed outcomes default to `reported_by_feeder`) |
| `note` | no | ≤ 500 chars |

Any business or tenant id in the body is ignored. The business comes only from the verified connection.

**Responses:** `202 {"status":"accepted"}` after the durable insert; `202 {"status":"duplicate"}` for a repeated `event_id` with an identical body; `409` for a repeated `event_id` with a different body; `401` for any authentication failure (same body for every cause); `422` for a malformed body after successful authentication; `404` when disabled.

**Processing** (queued job, re-entrant, row-locked):

| Condition | Status | Effect |
|---|---|---|
| Connection revoked / not connected at processing time | `ignored` (`connection_inactive`) | Nothing applied |
| `feeder_integration` module disabled | `held` (`module_disabled`) | Nothing applied; retained for reprocessing |
| Order reference not found in the connection's business | `review_required` (`order_not_found`) | Staff inbox item |
| `order.cancelled` | `review_required` (`cancellation_reported`) | Staff inbox item only. Order, stock and delivery records unchanged |
| `order.delivered` / `order.delivery_failed` valid | `processed` | `OrderDeliveryService` outcome, source `feeder` |
| Domain validation failure (quantity, timestamp, state, conflict) | `review_required` (error code) | Staff inbox item |
| Unexpected error | `failed` (`processing_error`) | Retained for reprocessing |

Events are applied in arrival order. A later event that conflicts with what is already recorded (for example a second delivery of the same quantity) fails validation and goes to staff review. Re-processing is safe: the outcome idempotency key is `feeder:{connection_id}:{event_id}`.

`sellora:feeder-webhooks:process-pending` re-queues stale `accepted` events, and with `--include-held` / `--include-failed` re-checks entitlement and retries those.

---

## 6. Meta Purchase conversion

- At most one `Purchase` per order (existing unique key and stable `event_id`).
- Recorded only when the order is delivery-complete (§3); the recorder re-checks completion itself.
- **Value** = Σ over lines of `unit_price × delivered_quantity` (frozen confirmed prices; negotiated prices are already the line unit price; no discounts or taxes exist). Failed quantities and the delivery fee are excluded. Currency = order currency (default LKR).
- No event for an order with no delivered goods.
- `event_time` = latest delivered `occurred_at`; the recorder rejects a time later than now + 5 minutes.
- All Stage 3 policies are unchanged: observed `ctwa_clid` first-touch attribution and skip when absent; business dataset / token / WABA checks; opt-in and module gates at record time; kill switch, opt-in and module re-checked before every send (blocked or cancelled, never sent); after-commit dispatch; leasing; retry classification; `action_required` for ambiguous outcomes.
- A `2xx` from Meta confirms acceptance only, not attributed revenue. Sent events are never retracted (§12).

---

## 7. Idempotency and concurrency

| Scenario | Guard | Result |
|---|---|---|
| Staff double submit | Hidden idempotency key, unique per business | One outcome |
| Concurrent staff / Feeder submissions | Order row lock; quantity check | Never exceeds issued quantity; loser gets a validation error |
| Feeder retry of same event | Unique `(connection, event_id)` + body hash | `202 duplicate`; applied once |
| Feeder job runs twice | Event row lock + status check | Applied once |
| Many partial deliveries / repeated events | Recorder unique key + completion gate | At most one Purchase, only at completion |
| Delivery transaction rolls back | Recorder savepoint + after-commit dispatch | No outcome, event or job |
| Cross-tenant order reference | Business from session / verified connection | Not found → staff review in the sender's business only |

---

## 8. Security

Staff: session auth, business context, policy and ownership assertion; client business/order/status fields are prohibited. Webhook: HMAC with constant-time comparison, timestamp window, single-use nonce, per-connection grant-token binding, allow-listed payload storage, logs with ids and codes only. Unauthenticated requests are never persisted.

---

## 9. Migrations

- `2026_12_25_000001_create_feeder_webhook_events_table`
- `2026_12_25_000002_create_order_delivery_outcomes_tables` (adds the two `order_items` counters, the outcome tables and the PostgreSQL CHECK)

Rollback drops the tables and counters. In any environment with real data, rolling back destroys delivery history and Feeder event audit records irreversibly; take a backup first.

---

## 10. Out of scope

Return receipt and restock after failed delivery, corrections / voids of recorded outcomes, LD-5 resolution of remaining quantity, refunds and returns, delivery evidence attachments, courier integrations, outbound order sync to Feeder, live customer notifications, Shopify / WooCommerce.

---

## 11. Decisions (confirmed)

| # | Decision |
|---|---|
| D-1 | Names as in §4; outcomes `delivered` / `failed`; lifecycle event `order.delivery_recorded`; staff inbox type `delivery_review` |
| D-2 | Any active business member (existing boundary) |
| D-3 | Partial delivery by line and quantity; one Purchase only when every line is terminal and ≥ 1 unit delivered |
| D-4 | Value = delivered quantity × line unit price; delivery fee excluded until allocation is approved |
| D-5 | Append-only; no correction workflow yet |
| D-6 | Feeder `cancelled` → staff review item only; explicit `order.delivery_failed` records a failed outcome |
| D-7 | Maximum backdate 7 days; future tolerance 5 minutes; both paths |
| D-8 | Contract in §5.4 |
| D-9 | Feeder supplies the Sellora order number; no outbound order sync |
| D-10 | COD gate unchanged |
| D-11 | Module disabled → event retained as `held`; entitlement re-checked before applying |
| D-12 | No retraction of sent Purchase events |
| D-13 – D-15 | Stage 3 gating, ambiguous-outcome and attribution policies unchanged |

## 12. Open items

- Orders with unfulfilled remaining quantity can never complete delivery (and never send a Purchase) until an LD-5 resolution workflow exists.
- Correction of a mistaken outcome, and re-delivery after a failed delivery, need an approved correction / return-receipt design.
- Feeder must implement the §5.4 sender side; no real Feeder webhook has been received.
- Real Meta acceptance remains unverified (Stage 3).

## 13. Versioning

**SELLORA_STAGE_4_DELIVERY_OUTCOMES_SPEC_V1.** Changes to locked decisions require a new version of the lifecycle addendum.

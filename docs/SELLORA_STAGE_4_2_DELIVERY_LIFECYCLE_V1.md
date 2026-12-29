# Sellora — Stage 4.2 Delivery Lifecycle Decisions V1 (implementation, Feeder contract V1.1, runbook)

**Status:** Implemented locally (2026-12-25). Not committed, pushed or deployed. No production migration, cron or infrastructure change is authorised by this document.
**Authority:** Subordinate to `SELLORA_BUSINESS_RULES_V1.md`, `SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` (LD-1 – LD-17), `SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1.md` and `SELLORA_STAGE_4_DELIVERY_OUTCOMES_SPEC_V1.md`. Implements approved Stage 4.2 Decisions 1–6.

---

## 1. Conformance summary

- No order status, stock, payment, order total or amount-due change from any Stage 4.2 workflow.
- Every change is a new row (append-only) with actor, timestamp, reason and quantities, plus a lifecycle event and a security-audit entry.
- No new roles. Corrections and resolutions use the same boundary as recording delivery: an authenticated member of the order's business.
- Business isolation comes from the business context and the connection; client-supplied business ids are rejected or ignored.
- AI has no path to any of these workflows.

## 2. Data model (migrations `2026_12_25_000003`, `2026_12_25_000004`)

| Change | Purpose |
|---|---|
| `order_items.resolved_unfulfilled_quantity` (unsigned, default 0) | Units resolved as never issued (Decision 1). PostgreSQL CHECK: `fulfilled + resolved ≤ quantity` |
| `order_quantity_resolutions` + `order_quantity_resolution_lines` | Append-only resolution records (actor, `occurred_at`, reason ≤120, notes ≤500, idempotency key unique per business) |
| `order_delivery_outcomes.corrects_outcome_id` (nullable self-FK) | Links a `voided` / `redelivered` outcome to the outcome it corrects |
| Partial unique index `order_delivery_outcomes_single_void` on `corrects_outcome_id WHERE outcome='voided'` | At most one void per outcome, enforced by the database |
| `feeder_webhook_nonces` (`nonce_hash` unique, `expires_at`) | Durable single-use webhook nonces (Decision 5) |

New outcome kinds: `voided` (counter effect = negation of the target outcome) and `redelivered` (failed −q, delivered +q). `recordOutcome()` still accepts only `delivered` / `failed`.

## 3. Decision 1 — resolution of never-issued quantity

`OrderQuantityResolutionService::resolve()`; route `POST /orders/{order}/quantity-resolutions`, under "Resolve quantity that will not be issued" on the order page.

- Locks order → items, requires `confirmed`, and requires the delivery ledger to reconcile (§5.3).
- Quantity per line must not exceed `quantity − fulfilled − resolved`. Over-resolution and concurrent over-resolution are rejected (`quantity_exceeds_unissued`).
- Idempotent per key: a replay returns the same record, and the same key with a different payload returns `idempotency_conflict`.
- Resolved units are terminal **for delivery completion only**: `hasTerminalDeliveryOutcome()` = delivered + failed + resolved = quantity. They are not delivered and add nothing to the Purchase value.
- Fulfilment can no longer issue resolved units (`fulfillableQuantity()`).
- If the order becomes delivery-complete with at least one delivered unit, the Purchase is recorded through the normal guards. If nothing was delivered, no Purchase is recorded.
- Rejected, not represented: `amount`, `adjustment_amount`, `refund`, `refund_amount`, `total`, `subtotal`, `unit_price`, `line_total`, `status`, `payment_status`, `cancel_order` and `restock`. The form request prohibits them and the service throws `financial_adjustment_not_supported`.

**Limitation (reported, not changed):** fulfilment state and the completed-sales report are unchanged. An order with resolved units stays "partially fulfilled" and is not listed as a completed sale, because that report shows the full `orders.total`. Counting resolved units as fulfilled would report revenue for goods never issued, which is an accounting decision that has not been approved.

## 4. Decision 2 — append-only corrections and re-delivery

`OrderDeliveryService::voidOutcome()` and `::recordRedelivery()`; routes `POST /orders/{order}/deliveries/{outcome}/void` and `/redeliver`, under "Correct this outcome" in the delivery history.

| Rule | Error code |
|---|---|
| Reason required | `reason_required` |
| Target must belong to the same business and order | `outcome_not_found` |
| A void cannot be voided; an outcome is voided at most once | `cannot_void_void`, `already_voided`, `already_corrected` (database race) |
| A failed outcome with active re-deliveries cannot be voided until they are voided | `void_redeliveries_first` |
| Re-delivery only from an un-voided `failed` outcome, only its lines, at most the failed quantity not yet re-delivered (and the line's failed counter) | `not_a_failed_outcome`, `line_not_in_outcome`, `quantity_exceeds_failed` |
| Re-delivery time within the normal window and not before the failed attempt (minute precision) | `occurred_at_*`, `occurred_before_failure` |
| Counters, outcome rows, resolution rows, fulfilment batch lines and their stock movements must reconcile | `ledger_mismatch` (rejected and a staff review item opened) |
| The same idempotency key used for a different correction | `idempotency_conflict` |

Corrections never move stock, never receive returns and never change order status. The original outcome row is never modified. Duplicate submissions replay; concurrent submissions are serialised by the order row lock and the void unique index.

## 5. Decision 3 — Meta Purchase after corrections

`DeliveredOrderConversionRecorder::reconcileAfterCorrection()` runs inside the correction transaction, in its own savepoint, with the outbox row locked. It never throws into the correction.

| Event state when the correction commits | Result |
|---|---|
| No event; order now delivery-complete with delivered units | Purchase recorded (normal guards) |
| Still complete with the same value | Unchanged |
| `pending`, `retry_scheduled`, `blocked`, `failed` | `cancelled`, `status_reason=delivery_corrected`. No replacement (one event per order) |
| `sent`, `processing`, `action_required` | Unchanged and never resent; staff review item `conversion_already_sent` |
| `skipped`, `cancelled`, `expired` | Unchanged |
| Reconciliation error | Staff review item `conversion_reconcile_failed` |

Because the dispatcher's `claim()` locks the same row, a correction racing a send either cancels the event before the claim (never sent) or sees `processing` / `sent` and opens a review. This is covered by a PostgreSQL multi-process test.

## 6. Feeder webhook contract V1.1

This replaces V1 (`SELLORA_STAGE_4_DELIVERY_OUTCOMES_SPEC_V1.md` §5.4) where they differ. Valid V1 payloads with explicit `lines` behave exactly as before.

**Signing (unchanged).** `canonical = {timestamp}\n{nonce}\n{METHOD}\n{path_with_query}\n{sha256_hex(raw_body)}`, `signature = hex(HMAC-SHA256(secret, canonical))`. The path and query string are signed exactly as received.

Known-answer vector:

| Input | Value |
|---|---|
| secret | `feeder-webhook-test-secret` |
| timestamp | `1798185600` |
| nonce | `nonce_0123456789abcdef` |
| method / path | `POST` / `/integrations/feeder/webhook` |
| body | `{"event_id":"evt-kat-1","event_type":"order.delivered","grant_uuid":"00000000-0000-4000-8000-000000000001","occurred_at":"2026-12-25T10:00:00+05:30","order_reference":"123"}` |
| sha256(body) | `1de51873616c828e4ae2670b18fb123fe237ab7088f5b29f1719f87a8ccc8fb7` |
| signature | `07617c57b6cd79b1d14cdcf402c816f4b8fe9df6cd7a9e31f661514d0dc458bb` |

**Secret.**
- Production requires `FEEDER_WEBHOOK_SECRET`, and it must differ from `FEEDER_INTEGRATION_CLIENT_SECRET`. Otherwise the endpoint returns `404` and logs `feeder.webhook.misconfigured`.
- Outside production, an empty webhook secret falls back to the client secret for local development.

**Replay protection.**
- Timestamp must be within ±`FEEDER_WEBHOOK_TIMESTAMP_TOLERANCE_SECONDS` (default 300).
- The nonce is stored in `feeder_webhook_nonces` only after the signature verifies, and is kept for 2× the tolerance. Reuse returns `401`, including after a cache flush or restart.
- Byte-identical replays are rejected.

**Grant.** The `X-Feeder-Grant` token must match the connection named by `grant_uuid`. That connection must be connected, not revoked, and not past its `expires_at`; otherwise `401`. A grant that expires or is revoked between receipt and processing results in `ignored` (`connection_inactive`).

**Omitted `lines`.** The event applies to every issued-but-unaccounted unit only when all of these hold:

1. the order is in the connection's business (otherwise `order_not_found`);
2. every line is fully issued, i.e. `fulfilled = quantity` (otherwise `order_not_fully_issued`);
3. no delivery outcome exists for the order (otherwise `prior_delivery_outcome`);
4. no other event for the order is `review_required`, and none is `accepted` / `held` / `failed` with a lower id (otherwise `unresolved_delivery_event`);
5. the event passes the normal validation (window, state, quantities).

If any condition fails, the event becomes `review_required` with a staff inbox item, and nothing is applied. Feeder must then send explicit `lines`. Sellora never guesses an allocation. When two omitted-line events for one order arrive out of order, both go to review.

**Processing table.** Same as V1, plus the following:
- expired grant → `ignored`;
- omitted-lines conflicts → `review_required` with the codes above;
- the order row is locked while an event is applied.

## 7. Decision 6 — pending Feeder sweep (runbook)

- Schedule: `sellora:feeder-webhooks:process-pending` runs every 10 minutes with `withoutOverlapping` (`routes/console.php`, documented in `DEPLOYMENT_RUNBOOK_V1.md` §2.5A). No production cron edit is needed: the existing `schedule:run` cron picks it up after deploy.
- The scheduled run processes only `accepted` events received at least 5 minutes ago (`--older-than`, so the queue gets the first attempt), up to 200 per run. It also deletes expired nonces.
- Each event is processed under its row lock, re-checked against the caller's allowed statuses. Connection, grant expiry, module entitlement, de-duplication key, order state, issued quantities and the omitted-lines rules are all re-checked before anything is applied. Concurrent workers therefore apply an event at most once.
- Manual retry only: `--include-held` (after re-enabling the module) and `--include-failed` (after fixing the cause). Each manual run writes a `feeder.webhook.manual_retry` security-audit entry listing the event ids.
- Never retried automatically: `held`, `failed`, `review_required`, `ignored`, `processed`.
- Review items: the staff inbox (`delivery_review`) explains each `review_required` event. Resolve it by recording the outcome manually, or by asking Feeder to resend with explicit `lines` and a new `event_id`.

## 8. Trusted proxies and rate limits (Decision 5)

- `TRUSTED_PROXIES` (`config/trustedproxy.php`) is a comma-separated list of IPs or CIDRs and is empty by default, so no proxy is trusted. It is applied with `TrustProxies::at()` only when set.
- Per-IP limits (`feeder-webhook`, `payhere-notify`, `meta-webhook`) key on `request()->ip()`. Behind a load balancer, set `TRUSTED_PROXIES` to the balancer's addresses. Otherwise every client shares the proxy's bucket.
- Never use `*` on a host reachable directly from the internet, because clients could then spoof `X-Forwarded-For`. Tests cover both the untrusted and the trusted configuration.

## 9. Staging prerequisites (not production)

1. Run migrations `2026_12_25_000003` and `2026_12_25_000004` on the staging database only.
2. Set `FEEDER_WEBHOOK_SECRET` (a dedicated value shared with Feeder staging) and `FEEDER_WEBHOOK_ENABLED=true`.
3. Set `TRUSTED_PROXIES` to the staging load balancer's addresses if it has one.
4. Confirm the scheduler runs `schedule:run` every minute and that a queue worker is running.
5. Exchange the known-answer vector (§6) with Feeder and confirm both sides produce the same signature.
6. Feeder staging must send explicit `lines` for any partially issued order.
7. Keep `META_CAPI_ENABLED=false` unless a test event code is configured.

## 10. Rollback risk

The `down()` methods exist for local use only. Do not roll back in production:
- rolling back `000003` drops correction and resolution history, and the counters would no longer reconcile;
- rolling back `000004` drops the nonce store and reopens a replay window.

The safe way to disable the features is to stop using the routes and set `FEEDER_WEBHOOK_ENABLED=false`.

## 11. Unresolved decisions (not invented)

- **Replacement Purchase after a cancelled event:** one event per order means a corrected order that becomes complete again records no new Purchase. Allowing one would need a new event-id and deduplication policy.
  - Consequence: an order whose failed units are re-delivered in several steps gets a Purchase when it first becomes complete (failed units count as terminal). If the next re-delivery happens before that event is sent, the event is cancelled and not replaced. If it happens after the event is sent, staff review is opened.
  - Covered by `test_concurrent_redeliveries_never_exceed_the_failed_quantity` (PostgreSQL) and `test_redelivery_after_a_sent_partial_purchase_never_resends_and_opens_review`.
- **Fulfilment state and completed-sales treatment of resolved units:** see §3.
- **Financial adjustment, partial cancellation, refunds and returns** linked to resolutions or corrections: not representable; rejected.
- **Correction of Feeder-sourced outcomes by Feeder itself:** only staff can correct. Feeder conflicts go to review.

# Sellora — Stage 4.1 Final Safety Audit: Delivery Lifecycle Gaps V1

**Status:** Audit complete (local only). One defect fixed; every other gap is documented with a proposal and is **awaiting business approval**. Nothing committed, pushed, deployed or migrated. No production cron, infrastructure or sending change.
**Authority:** Subordinate to `SELLORA_BUSINESS_RULES_V1.md`, `SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` (LD-1 – LD-17), `SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1.md` and `SELLORA_STAGE_4_DELIVERY_OUTCOMES_SPEC_V1.md`. Nothing here changes a locked or approved decision; proposals in §5–§6 are **not approved**.

---

## 1. Baseline (recorded before any edit)

| Item | Value |
|---|---|
| Branch / HEAD | `main` / `da64d2b90a8d3d39ce4e813b4f5f2e2d915b289f` |
| `git status --porcelain` | 188 entries: 84 tracked files modified (+2695 / −417), 117 untracked files (Stages 1–4 work) |
| Snapshot | `baseline-status.txt`, `baseline-diffstat.txt`, `baseline-diff.patch`, `baseline-untracked.txt` saved in the agent store, outside the repository |

No reset, stash, clean, revert, commit or push was performed.

---

## 2. Test verification

| Run | How the driver was proven | Result |
|---|---|---|
| SQLite (before edits) | `php -d extension=pdo_sqlite vendor/phpunit/phpunit/phpunit`; `extension_loaded('pdo_sqlite')` printed `yes` | 1,131 tests, 6,709 assertions, 20 skipped |
| PostgreSQL 18.6 (before edits) | Plain `php` (no `pdo_sqlite`) → `TestCase` fallback to `sellora_phpunit`; `pg_stat_database` transactions for `sellora_phpunit` rose 45,751 → 52,297 | 1,131 tests, 6,709 assertions, 20 skipped |
| SQLite (after edits) | Same as above | 1,138 tests, 6,737 assertions, 20 skipped, 0 failures |
| PostgreSQL (after edits) | Same as above; `sellora_phpunit` transactions 54,504 → 61,089 | 1,138 tests, 6,737 assertions, 20 skipped, 0 failures |
| PostgreSQL concurrency group (after edits) | `RUN_POSTGRES_TESTS=1 … --group postgres`, dedicated `sellora_testing`, real worker processes | 18 tests, 141 assertions, 0 failures |

Runs were strictly sequential (never concurrent).

**Pitfall found:** `php -d extension=pdo_sqlite artisan test` is **not** a SQLite run. `artisan test` starts PHPUnit as a child process without the `-d` flags, `pdo_sqlite` is absent there, and `tests/TestCase.php` silently falls back to PostgreSQL. A "SQLite" result is only trustworthy when PHPUnit is invoked directly with `-d extension=pdo_sqlite` (or `pdo_sqlite` is enabled in `php.ini`). Reported SQLite/PostgreSQL counts from earlier stages should be treated as unverified unless they were produced this way.

The 20 skipped tests are the opt-in `RUN_POSTGRES_TESTS=1` concurrency suites (dedicated database `sellora_testing`) plus driver-specific skips; they were run separately (§9).

---

## 3. Phase A — current implementation (verified)

### 3.1 Code paths

| Concern | Path |
|---|---|
| Single delivery authority | `app/Domain/Delivery/Services/OrderDeliveryService::recordOutcome()` |
| Staff caller | `POST /orders/{order}/deliveries` → `OrderDeliveryController::store` → `RecordDeliveryRequest` (`OrderPolicy::recordDelivery`) |
| Feeder caller | `POST /integrations/feeder/webhook` → `FeederWebhookController` → `FeederWebhookReceiver::receive()` → `ProcessFeederWebhookEvent` job → `FeederWebhookEventProcessor::process()` |
| Recovery | `sellora:feeder-webhooks:process-pending [--include-held] [--include-failed]` (not scheduled) |
| Conversion hook | `DeliveredOrderConversionRecorder::recordDeliveredOrder()` → outbox `meta_conversion_events` → `DispatchMetaConversionEvent` → `MetaConversionDispatcher` |
| Schema | `2026_12_25_000001_create_feeder_webhook_events_table`, `2026_12_25_000002_create_order_delivery_outcomes_tables` |
| UI | `resources/views/orders/show.blade.php` (Delivery section), `resources/views/inbox/index.blade.php` (`delivery_review`) |

### 3.2 Property checks

| Property | Finding |
|---|---|
| Tenant isolation | Staff: session `BusinessContext` + policy + `assertBelongsToBusiness`; order re-read with `where business_id` under lock. Feeder: business comes only from the HMAC-verified, grant-token-bound connection; body business/tenant ids are dropped by the allow-list; order lookup is `business_id`-scoped, so a foreign reference becomes `order_not_found` in the sender's business only. **Verified by tests.** |
| Authorization | Existing membership boundary only (no new role), consistent with §32 / D-2. AI and customers have no route. |
| Transaction boundaries | One transaction per outcome: lock order → idempotency re-check → lock items → validate → insert outcome + lines → counters → recorder (savepoint) → commit. Lifecycle event is best-effort in its own savepoint. Meta job dispatched only after the outermost commit. |
| Concurrency | Order row `FOR UPDATE` serialises staff/Feeder writers; lock order is order → items (same as fulfilment and payments, so no lock-order inversion). PostgreSQL CHECK `delivered + failed <= fulfilled`. Concurrency tests with real worker processes pass on PostgreSQL (§9). |
| Idempotency | Unique `(business_id, idempotency_key)`; replay returns the original only if order, outcome and lines match, else `idempotency_conflict`. Feeder key `feeder:{connection}:{event_id}`; event row unique `(connection, event_id)` + raw-body hash. |
| Stock invariants | Delivery never calls Inventory; failed never restocks (LD-6, LD-13). Only issued quantity is eligible. **Verified by tests.** |
| Module entitlement | Feeder: re-checked at processing; disabled → `held`. Meta Ads Manager: checked at record time and again before every send. Staff delivery is core, not module-gated (spec §5.2). |
| Meta kill switch | `META_CAPI_ENABLED=false` → row `blocked`, never sent; re-checked on every claim. **Verified by tests.** |

### 3.3 Defect fixed

**F-1 (Medium, PostgreSQL only): a database error inside the conversion recorder rolled back the delivery.**
`DeliveredOrderConversionRecorder` catches every exception so that it "never throws into the delivery workflow", but only its `INSERT` ran in a savepoint. Its reads (order re-read, entitlement, opt-in, items) ran directly in the delivery transaction. On PostgreSQL any failed statement aborts the whole transaction; the caught error then surfaced as `SQLSTATE[25P02] current transaction is aborted` at the next delivery query, so the staff request returned 500 (or the Feeder event became `failed`) and the delivery was not recorded. This contradicts spec §5.1 ("Meta availability never affects these steps").
*Fix:* `recordDeliveredOrder()` now runs `record()` inside `DB::transaction()` (a savepoint when nested). No behavioural change on success; the event still commits/rolls back with the delivery and the job is still queued after the outermost commit.
*Proof:* `OrderDeliveryTest::test_conversion_recorder_database_error_never_rolls_back_the_delivery` failed on PostgreSQL before the fix (25P02) and passes after it on both drivers.

### 3.4 Lower-severity observations (not changed)

| # | Observation | Recommendation |
|---|---|---|
| O-1 | `OrderController::show` loads `items` without `orderBy`; on PostgreSQL line order can change after rows are updated, so the delivery form rows can reorder between visits. Two existing assertions depended on this order and were made order-independent. | Load `items` ordered by `id` (one-line change; left for approval because it touches Task 32 UI). |
| O-2 | Staff inbox is read-only. `delivery_review` items cannot be resolved in the UI and `review_required` Feeder events are terminal (not reprocessable). | Add resolve action and an explicit "reprocess review event" operator path once correction rules (§6) are approved. |
| O-3 | Purchase `event_time` = latest *delivered* time. If an order completes much later through a failed outcome on the last line, the event can already be older than `META_CAPI_MAX_EVENT_AGE_HOURS` and is parked `expired` (never sent). Safe, but it silently loses the conversion. | Accept, or surface `expired` counts in operations review. |
| O-4 | `occurred_at` is not checked against `confirmed_at` or the fulfilment time, so a staff member can record a delivery earlier than the goods were issued in Sellora (within the 7-day window). | Business decision: whether "delivered before issued in system" should be rejected (physical issue may be recorded late). |
| O-5 | Inbox view shows `?` for an empty summary / missing order (pre-existing in HEAD). | Cosmetic. |

---

## 4. Security findings

| ID | Severity | Finding | Status |
|---|---|---|---|
| S-1 | Medium (deployment) | **No trusted-proxy configuration** (`bootstrap/app.php` has no `trustProxies`). Behind a load balancer/CDN, `$request->ip()` is the proxy, so the per-IP `feeder-webhook` limit (120/min) becomes one global bucket; any unauthenticated flood can 429 Feeder. | Infra prerequisite (§8). Not changed. |
| S-2 | Low–Medium | **Nonce store is the cache.** `Cache::add` is atomic on Redis/database stores but is lost on Redis flush/eviction (`allkeys-*` policies) or restart. Replay of a captured request inside the ±300 s window would then pass HMAC. Impact is bounded: the replayed body has the same `event_id`, so it is a `202 duplicate` and is never applied twice. `CACHE_STORE=array` must never be used outside tests. | Accept with Redis `noeviction`/`volatile-*` policy; durable table only if required. |
| S-3 | Low | **Key separation.** `FEEDER_WEBHOOK_SECRET` falls back to the outbound client secret. Cross-direction replay is prevented because the signed canonical string includes the path, but one leaked secret compromises both directions. | Set a distinct `FEEDER_WEBHOOK_SECRET` in every environment. |
| S-4 | Low | `grant_token` is compared in constant time against the encrypted-at-rest value, but `expires_at` is not checked (nor is it for outbound calls). | Feeder is the token issuer; document. Revocation is honoured at receipt and again at processing. |
| S-5 | Info | Unauthenticated requests are never persisted; logs carry ids/codes only; stored payload is allow-listed; free-text `reason`/`note` are Blade-escaped. | OK |

No cross-tenant read or write path was found.

---

## 5. Phase B — unfulfilled quantities (LD-5) — **STOP: approval required**

### 5.1 Current behaviour

- `OrderItem::hasTerminalDeliveryOutcome()` requires `delivered + failed = quantity` (ordered). Unfulfilled quantity can never receive an outcome, so an order with any unfulfilled unit **never** becomes delivery-complete and **never** records a Purchase (tested: `test_unfulfilled_quantity_blocks_purchase`, `test_omitted_lines_apply_only_to_issued_quantity_and_never_complete_unissued_goods`).
- There is no cancellation or resolution path anywhere (`orders.status` has no cancelled state; Feeder `order.cancelled` → staff review only, D-6).
- Payment outstanding = `orders.total − paid`, so the unfulfilled value also stays "outstanding" forever.

### 5.2 What the rules say

- **LD-5 (locked):** remaining quantities *may* be explicitly cancelled or resolved, each with reason, actor and timestamp; history preserved.
- **Task 32 spec:** `resolved_cancelled_quantity` and the invariant `fulfilled + resolved_cancelled + outstanding = ordered` are only `PROPOSED`; Q5 (whether resolution ships, and when) is unresolved; the fulfilment "completed" transition says "after **approved** LD-5 resolve".
- **Stage 4 spec §10/§12:** LD-5 resolution is explicitly out of scope.

The principle is locked, but its data model, money effect and workflow are not. Implementing it now would invent rules, so **nothing was implemented**.

### 5.3 Smallest compatible proposal (not approved)

1. `order_items.resolved_cancelled_quantity` (unsigned, default 0) + PostgreSQL CHECK `fulfilled_quantity + resolved_cancelled_quantity <= quantity`.
2. Append-only `order_quantity_resolutions` (`business_id`, `order_id`, `order_item_id`, `quantity > 0`, `reason` required, `resolved_by_user_id`, `occurred_at`, `idempotency_key` unique per business). No update/delete path.
3. `OrderQuantityResolutionService::resolve()` — same lock order (order → items), only **unfulfilled** quantity (`quantity − fulfilled − resolved_cancelled`) can be resolved; issued goods are never resolved this way (they need a delivery outcome or a return receipt). No stock movement, no status change, no payment change.
4. Delivery terminal rule becomes `delivered + failed + resolved_cancelled = quantity`; the order-level Purchase condition is unchanged otherwise (≥ 1 delivered; value = delivered × unit price). The service calls the existing recorder after a resolution if the order becomes complete.
5. Staff-only, existing membership boundary; lifecycle event + `SecurityAuditLogger`; Feeder `order.cancelled` stays review-only.

### 5.4 Decisions needed before implementing

| # | Decision | Options |
|---|---|---|
| B-1 | Release LD-5 resolution now (Task 32 Q5)? | Yes / later |
| B-2 | Does resolved quantity count as terminal for delivery completion and the Purchase event? | Yes (proposed) / No (order never completes) |
| B-3 | Money effect (LD-10/LD-11/LD-14): does resolving reduce the amount due? | (a) No change; amount due stays `total − paid`, show a separate "resolved value" (proposed, no allocation needed); (b) record an adjustment — requires LD-11 allocation of the delivery fee first |
| B-4 | Is a resolution reversible? | No, append-only (proposed) / Yes via a separate approved correction |
| B-5 | If every unit is resolved and nothing fulfilled, does the order change state? | No new status (proposed; no invented `cancelled`) / define an order-level cancellation (new rule) |
| B-6 | Should Feeder `order.cancelled` ever resolve quantity automatically? | No, staff review only (proposed, D-6) |

---

## 6. Phase C — failed deliveries and corrections — **STOP: approval required**

### 6.1 Current behaviour per scenario (verified)

| Scenario | Result today | Safe? |
|---|---|---|
| Some issued goods fail | Failed outcome with reason; counters only; no restock; order can complete with the delivered part | Yes |
| Later attempt delivers previously failed goods | **Rejected** (`quantity_exceeds_eligible`); failed quantity is terminal (D-5). Staff have no path to record it | Safe, but operationally blocked |
| Staff records the wrong quantity or outcome | Cannot be corrected (append-only, no void). The wrong counters stand; if it completed the order, the Purchase is already recorded with that value | Safe from double counting; **accounting wrong** |
| Feeder contradicts an earlier outcome | Explicit lines → `quantity_exceeds_eligible`; omitted lines → `nothing_eligible`; both → `review_required` + inbox item, nothing applied | Yes |
| Feeder contradicts *partially* (staff delivered 2 of 3, Feeder sends "failed" with omitted lines) | Applied to the remaining 1 unit as failed | Contract ambiguity (§7.4) |
| Duplicate webhook | Same body → `202 duplicate`; different body → `409`; applied once | Yes |
| Byte-identical replay | Nonce reuse → `401` | Yes |
| Out-of-order webhooks | Applied in processing order against current counters; conflicts go to review | Yes |
| Any of the above after a Purchase was recorded | At most one event per order (DB unique); counters cannot change once all lines are terminal, so no second value can be computed | Yes (tested: `test_redelivery_of_failed_goods_is_rejected_and_never_double_counts_the_purchase`) |

### 6.2 Proposed append-only correction / re-delivery design (not approved)

**Principle:** never update or delete an `order_delivery_outcomes` row; every change is a new row with actor, timestamp, reason and source, and counters are always reproducible as the sum of rows.

1. Add `order_delivery_outcomes.corrects_outcome_id` (nullable FK to the same table) and two new outcome kinds:
   - `redelivered` — moves quantity from failed to delivered for a later successful attempt (`failed −= q`, `delivered += q`). Requires `q <= failed` for the line. No stock movement (goods never left the business's custody accounting; LD-13 still governs any restock, which needs a return receipt).
   - `voided` — reverses a specific earlier outcome line-for-line (counters decremented by exactly that outcome's lines), referencing `corrects_outcome_id`; reason mandatory; an outcome can be voided once (unique `corrects_outcome_id` for voids). The staff member then records the correct outcome as a new row.
2. Source: `staff` only for voids (Feeder corrections stay `review_required`); `redelivered` from staff, and from Feeder only through a new, explicit event type (e.g. `order.redelivered`) after the contract is versioned.
3. Validation inside the existing order lock; idempotency key as today; PostgreSQL CHECK keeps `delivered + failed <= fulfilled` and counters ≥ 0.
4. **Meta integrity rules (proposed):**
   - The Purchase is recorded at most once per order (unchanged unique key); corrections never create a second kind for the same order.
   - If a correction happens while the event is unsent (`pending`/`blocked`/`retry_scheduled`) and the order is no longer delivery-complete or now has zero delivered units → `cancelUnsentForOrder($business, $order, 'delivery_corrected')`. If still complete with a different value → also cancel; re-recording a corrected value would need a new event id and is a separate decision.
   - If the event is `sent`/`processing`/`action_required` → never touched (D-12: no retraction); a `delivery_review` inbox item records that Meta holds a value that differs from Sellora's.
   - `redelivered` that completes an order later is handled by the normal completion check (one event, value at completion).

### 6.3 Decisions needed

| # | Decision |
|---|---|
| C-1 | Approve corrections at all (D-5 currently says "no correction workflow yet"). |
| C-2 | Approve `redelivered` without a return receipt (goods stayed with courier/business) vs. requiring an LD-13 return receipt before any re-attempt. |
| C-3 | Who may void (existing boundary vs. a role — roles are unlocked, so the existing boundary is the only option without a new rule). Time limit for voids? |
| C-4 | Meta policy for corrected unsent events (cancel only vs. cancel and re-record with a new event id). |
| C-5 | Feeder correction events: allow `order.redelivered`, or keep all Feeder contradictions as staff review. |

Refunds and post-delivery returns remain excluded (LD-16) and are not part of this design.

---

## 7. Phase D — Feeder webhook readiness and sender contract

### 7.1 Verified behaviour

| Check | Result |
|---|---|
| HMAC canonicalization | `{timestamp}\n{nonce}\n{METHOD}\n{path_with_query}\n{sha256_hex(raw_body)}`, `hex(HMAC-SHA256(secret, canonical))`, lower-case, constant-time compare. Pinned by a known-answer test (§7.3). Path and query are bound (`?x=1` → 401, tested). |
| Timestamp window | ±`FEEDER_WEBHOOK_TIMESTAMP_TOLERANCE_SECONDS` (default 300, min 30). |
| Nonce | `[A-Za-z0-9_-]{16,128}`, single use for `2 × tolerance` seconds, consumed only after the signature verifies; byte-identical replay → 401 (tested). See S-2 for durability. |
| Grant resolution | `grant_uuid` → connection; `X-Feeder-Grant` must equal its stored token; status must be `connected` and `revoked_at` null — checked at receipt (401) **and** at processing (`ignored`). |
| Event id / body conflict | Unique `(connection, event_id)`; same raw-body SHA-256 → `202 duplicate`, otherwise `409`. |
| Module disabled | Stored, `held`; only reprocessed with `--include-held` after re-enable; entitlement re-checked. |
| Rate limiting | 120/min per client IP, before authentication. Depends on S-1. |
| Order reference | Sellora order id as shown on the order page (`Order #123`). Business-scoped lookup. |

### 7.2 Contract Feeder must implement (V1)

```
POST {SELLORA_BASE_URL}/integrations/feeder/webhook
Content-Type: application/json
X-Feeder-Client-Id:  <FEEDER_INTEGRATION_CLIENT_ID configured in Sellora>
X-Feeder-Timestamp:  <unix seconds, now>
X-Feeder-Nonce:      <16–128 chars [A-Za-z0-9_-], fresh per HTTP attempt>
X-Feeder-Grant:      <raw grant token of the reseller's connection>
X-Feeder-Signature:  hex(HMAC-SHA256(FEEDER_WEBHOOK_SECRET, canonical))
```

Body: `event_id` (≤ 191, `[A-Za-z0-9._:-]`, stable per business event), `event_type` (`order.delivered` | `order.delivery_failed` | `order.cancelled`), `grant_uuid`, `occurred_at` (ISO-8601 **with offset**), `order_reference` (digits, optional `#`), optional `lines` `[{order_item_id, quantity}]`, optional `reason` (≤ 120), optional `note` (≤ 500).

Sender rules that are easy to get wrong:

1. **Sign the exact bytes you send**, and the exact path + query as it appears on the wire (no re-encoding, no trailing slash changes). Any proxy that rewrites the path in front of Sellora breaks signatures.
2. **Every HTTP attempt needs a new nonce, timestamp and signature.** Re-sending the same headers is rejected as a replay (401).
3. **A retry of the same event must send a byte-identical body** (same key order, whitespace, `occurred_at` string). Otherwise Sellora answers `409 event_id_conflict` and the retry is not stored.
4. Retry on `5xx`, `429` and network errors with backoff. Do **not** retry `401` without fixing credentials, nor `409`/`422`.
5. `202` means "stored"; it does not mean "applied". The outcome may later be `held`, `review_required` or `ignored` inside Sellora; Feeder receives no callback.
6. `occurred_at` must be within the last 7 days and not more than 5 minutes in the future when Sellora **processes** the event (held events can age out → staff review).

### 7.3 Known-answer vector (for Feeder's signer test)

```
secret     = feeder-webhook-test-secret
timestamp  = 1798185600
nonce      = nonce_0123456789abcdef
method     = POST
path       = /integrations/feeder/webhook
body       = {"event_id":"evt-kat-1","event_type":"order.delivered","grant_uuid":"00000000-0000-4000-8000-000000000001","occurred_at":"2026-12-25T10:00:00+05:30","order_reference":"123"}
sha256(body) = 1de51873616c828e4ae2670b18fb123fe237ab7088f5b29f1719f87a8ccc8fb7
signature    = 07617c57b6cd79b1d14cdcf402c816f4b8fe9df6cd7a9e31f661514d0dc458bb
```

Pinned by `FeederWebhookTest::test_signature_matches_the_published_known_answer_vector`. Sellora computed this vector itself; compatibility with Feeder is **not** proven until Feeder's own signer reproduces it and a real Feeder request is accepted in staging.

### 7.4 Line mapping and omitted quantities — open contract issue

- `lines[].order_item_id` is Sellora's internal order line id. It is **not shown in the UI and there is no outbound order sync (D-9)**, so Feeder has no reliable source for it today. In practice Feeder can only send **omitted lines**.
- **Omitted lines (approved, D-8)** = "every issued-but-unaccounted unit at processing time". Consequences: (a) if only part of the order is issued, only that part is recorded and the order stays incomplete (tested); (b) if staff already recorded part, a Feeder "failed" without lines applies only to the remainder; (c) a Feeder sender bug that emits a new `event_id` for the same physical delivery applies to any newly issued units.
- Ambiguity is rejected only when nothing is eligible (`nothing_eligible`) or a quantity exceeds what is eligible.

**Decision D-1 (needed):** either (i) keep D-8 as is; (ii) require `lines` (and therefore define how Feeder learns line ids, e.g. a per-line reference in an approved outbound sync); or (iii) accept omitted lines **only** when the order is fully issued and has no prior outcome, otherwise `review_required` (`ambiguous_scope`). Option (iii) is the smallest safe tightening but changes approved D-8, so it was not implemented.

---

## 8. Phase E — Meta conversion integrity (verified)

| Requirement | Evidence |
|---|---|
| Purchase only when every line is terminal and ≥ 1 unit delivered | `Order::isDeliveryComplete()`; re-checked inside the recorder; tests: partial delivery, unfulfilled blocks, all-failed records nothing |
| Value | Σ `unit_price × delivered_quantity` with `Money` (decimal strings); failed units and delivery fee excluded; `unit_price` is the frozen (negotiated) line price. No discounts/taxes exist (unlocked; nothing to apply) |
| Currency | Order currency, else business currency, else `LKR` |
| Event time | Latest delivered `occurred_at`; recorder rejects > now + 5 min; dispatcher expires > `META_CAPI_MAX_EVENT_AGE_HOURS` (O-3) |
| Attribution | Observed `ctwa_clid` of the order's own business-scoped conversation; skipped when absent |
| One event per order | Unique `(business_id, order_id, event_kind)` and unique `event_id`; concurrent recorders resolve to one row (PostgreSQL worker test) |
| No double counting | Once complete, no further outcome is possible (no eligible quantity); re-delivery/correction attempts are rejected; tested |
| Ambiguous outcomes | Unchanged Stage 3 policy: 500 / timeout / missing `events_received` / expired lease → `action_required`, never auto-retried; requeue needs `--confirm-not-received` |
| Kill switch / opt-in / module | Re-checked at claim time; blocked or cancelled, never sent |

---

## 9. Changes made in this audit

| File | Change |
|---|---|
| `app/Domain/Attribution/Services/DeliveredOrderConversionRecorder.php` | F-1 fix: `record()` runs in its own savepoint (`DB::transaction`) inside the existing try/catch; docblock wording |
| `tests/Feature/Delivery/OrderDeliveryTest.php` | +3 tests (F-1 regression; all-failed → no Purchase; re-delivery/correction rejected and no double count); two positional assertions made independent of row order |
| `tests/Feature/Integrations/FeederWebhookTest.php` | +4 tests (HMAC known-answer vector; path/query binding; byte-identical replay; omitted lines with partial issue); `scenario()` takes an optional fulfil quantity |
| `docs/SELLORA_STAGE_4_1_SAFETY_AUDIT_V1.md` | This report |

Post-change verification: §2 (SQLite and PostgreSQL 1,138 passed / 20 skipped each; PostgreSQL concurrency group 18 passed).

---

## 10. Phase F — operational readiness

### 10.1 Inspecting and retrying

| Item | Inspect | Safe retry |
|---|---|---|
| Feeder `accepted` (job never ran) | `feeder_webhook_events` where `status='accepted'` and `received_at` older than a few minutes | `php artisan sellora:feeder-webhooks:process-pending` (re-entrant, row-locked, idempotent) |
| Feeder `held` | `status='held'`, `error_code='module_disabled'` | Re-enable module, then `... --include-held`. Events older than 7 days will go to review |
| Feeder `failed` | `status='failed'`, `error_code='processing_error'`; logs `feeder.webhook.processing_failed` | Fix cause, then `... --include-failed` |
| Feeder `review_required` / `ignored` | Staff inbox `Delivery review`; `error_code` | Terminal. Staff record the correct outcome manually on the order page if appropriate |
| Meta `retry_scheduled` / `blocked` | `php artisan sellora:meta-conversions:status [--business=ID]` | Automatic via `dispatch-due` |
| Meta `action_required` / `failed` | Same command; check Events Manager (Test Events / event_id) | Only if **not** received: `sellora:meta-conversions:requeue {id} --confirm-not-received` |

### 10.2 Scheduling the Feeder processor

Not scheduled (by design). Recommendation for staging first: `sellora:feeder-webhooks:process-pending` (accepted only, default `--older-than=5`) every 10 minutes with `withoutOverlapping()`. Never schedule `--include-held` or `--include-failed`; those are operator decisions. **Not added** — scheduling is a production cron change requiring separate approval.

### 10.3 Queue workers

- Jobs: `ProcessFeederWebhookEvent` (`tries = 1`; failures land as `failed` rows) and `DispatchMetaConversionEvent`, both on the default queue.
- Requires `QUEUE_CONNECTION=redis` (or database) and a supervised `queue:work` with `--timeout` greater than `META_CAPI_HTTP_TIMEOUT` and lower than `META_CAPI_LEASE_SECONDS`.
- Recovery: a worker crash mid-Feeder-job rolls back the transaction (row stays `accepted`; the sweep re-queues it). A crash mid-Meta-send leaves `processing`; lease expiry parks it as `action_required` (manual check).
- Scheduler (`schedule:run` every minute) is required for `meta-conversions:dispatch-due`.

### 10.4 Environment

`FEEDER_WEBHOOK_ENABLED`, `FEEDER_INTEGRATION_CLIENT_ID`, **distinct** `FEEDER_WEBHOOK_SECRET`, `FEEDER_WEBHOOK_TIMESTAMP_TOLERANCE_SECONDS=300`, `FEEDER_WEBHOOK_RATE_LIMIT_PER_MINUTE`, `CACHE_STORE=redis` (non-evicting policy for nonce keys) or `database`, `QUEUE_CONNECTION=redis`, `META_CAPI_ENABLED=false` until staging acceptance, `META_CAPI_TEST_EVENT_CODE` only in staging, `APP_TIMEZONE`/business timezone `Asia/Colombo`.

**Trusted proxies:** configure `$middleware->trustProxies(at: [...])` with the exact load-balancer CIDRs (never `*` on a public edge) before enabling the webhook; otherwise rate limiting and logged IPs are the proxy's.

### 10.5 Migrations, backup and recovery

- Order: `2026_12_25_000001` (feeder events) before `2026_12_25_000002` (outcomes reference feeder events).
- `000002` adds two columns to `order_items` (constant default 0, so no table rewrite on PostgreSQL ≥ 11) and a CHECK that validates every existing row (all zero, so it holds).
- Take a full logical backup (`pg_dump -Fc`) immediately before migrating; verify restore on staging.
- **Rolling back `000002` drops `order_delivery_outcomes`, `order_delivery_outcome_lines` and both `order_items` counters: all delivery history is destroyed irreversibly.** Rolling back `000001` drops the Feeder event audit trail. After any real data exists, recover forward (fix-forward migration) or from backup; never `migrate:rollback` these in production.

### 10.6 Staging verification (prerequisites for any external claim)

1. Deploy to staging with `FEEDER_WEBHOOK_ENABLED=true`, distinct secret, trusted proxies, Redis cache/queue, worker and scheduler running.
2. Feeder team reproduces the §7.3 vector with their signer.
3. Feeder sends from its real sender: one `order.delivered` (omitted lines) for a fully issued test order, one retry of the same event (expect `duplicate`), one `order.delivery_failed`, one `order.cancelled`, one unknown reference, one replayed request (expect 401). Check statuses, inbox items and counters.
4. Meta: business with verified dataset, `META_CAPI_TEST_EVENT_CODE` set, `META_CAPI_ENABLED=true` in staging only; complete one attributed test order; confirm the event in Test Events; verify `sent` and value.
5. Kill switch: set `META_CAPI_ENABLED=false`, complete another order; expect `blocked`, nothing in Test Events.
6. Run `sellora:feeder-webhooks:process-pending` and `sellora:meta-conversions:status` and record output.

Until steps 2–4 pass, **Feeder integration and real Meta acceptance remain unverified.**

---

## 11. Outstanding business decisions (summary)

| ID | Topic | Section |
|---|---|---|
| B-1 – B-6 | LD-5 resolution of unfulfilled quantity, money effect, reversibility, Feeder cancellation | §5.4 |
| C-1 – C-5 | Corrections, re-delivery after failure, Meta handling of corrected unsent events | §6.3 |
| D-1 | Feeder omitted-lines scope / line-id source | §7.4 |
| O-4 | Delivery time earlier than issue/confirmation | §3.4 |
| — | Delivery-fee allocation (LD-11) before any money adjustment | §5.4 B-3 |

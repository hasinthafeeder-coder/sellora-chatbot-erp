# Sellora — Task 32 Local Production-Readiness Verification Gate (V1)

**Date:** 2026-12-02  
**Environment:** Local repository only  
**Authority:** `SELLORA_BUSINESS_RULES_V1` · `SELLORA_SALES_LIFECYCLE_DECISIONS_V1` · `SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1`  
**Verdict:** Local automated gates largely verified with evidence below · **Not a production release authorization**

This report supersedes earlier “not re-run” claims for Pint, frontend build, SQLite suite recount, disposable migration rollback, and local Postgres concurrency for the scenarios that were actually executed in this pass.

---

## 0. Safety confirmations

- No SSH, VPS, production DB, or external infrastructure access
- No live Meta / Gemini / WhatsApp / payment / customer-facing API calls
- No real outbound messages sent
- `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED` unset in `.env`; config default remains `false` (verified via `php artisan tinker`)
- No git stage / commit / reset / stash / discard of unrelated WIP
- Working app DB `sellora` was not migrated or rolled back; disposable SQLite file used for migrate up/down; opt-in tests used isolated `sellora_testing` only

---

## 1. Files changed during this verification pass

| File | Change |
| --- | --- |
| `tests/Feature/Orders/OrderFulfilmentPostgresTest.php` | **Added** — opt-in Postgres concurrency: concurrent fulfil without idempotency key cannot over-issue |
| `tests/Support/fulfilment_concurrency_worker.php` | **Added** — worker process for the fulfilment concurrency test |
| `tests/Unit/AiGatewayTest.php` | **Hardened** timing flake (`total_budget_ms=1`, longer usleep) so full-suite gate is deterministic on Windows |
| `docs/SELLORA_TASK_32_LOCAL_PRODUCTION_READINESS_VERIFICATION_V1.md` | **Added** — this report |
| `docs/SELLORA_E2E_SAAS_COMPLETION_REPORT_V1.md` | **Updated** — verified gate results |
| `docs/SELLORA_TASK_32_LOCAL_VERIFICATION_V1.md` | **Updated** — fulfilment Postgres opt-in note |
| `docs/SELLORA_TASK_32_OPERATIONS_NOTES_V1.md` | **Updated** — residual concurrency risk wording |

Unrelated pre-existing WIP (knowledge gate, quick modals, CI workflow, dashboard, Task 32 Phases A–F, etc.) was preserved untouched except for the items above.

---

## 2. Gate results

| Gate | Classification | Evidence |
| --- | --- | --- |
| PHPUnit full suite (SQLite) | **PASS** | `728` tests, `4190` assertions, `12` skipped, `0` failures |
| Focused lifecycle/security filter | **PASS** | `95` tests, `607` assertions, `1` skipped (`OrderFulfilmentPostgresTest`), `0` failures |
| Laravel Pint (`--test`) | **FAIL** | Hundreds of style findings; overwhelmingly `line_ending` (CRLF on Windows) across the tree. Not mass-reformatted (would churn unrelated WIP). |
| Frontend production build | **PASS** | `npm run build` (Vite) exit `0` |
| Static analysis (PHPStan/Psalm/Larastan) | **NOT VERIFIED** | Not configured in `composer.json` / no phpstan config present |
| Migration up + rollback (disposable SQLite) | **PASS** | Isolated temp SQLite; Task 32 tables/columns created then removed by `--step=11` |
| Postgres concurrency (opt-in local `sellora_testing`) | **PASS** (executed subset) | See §7 |
| Outbound kill-switch default | **PASS** | config `false`; payment_evidence disk private/`serve=false` |
| Route / policy / FormRequest / tenant scoping | **PASS** | Routes registered; policies membership+context; `business_id` prohibited on confirm/fulfil/pay requests; covered by automated tests |
| Production deploy / live notifications | **NOT VERIFIED** / forbidden | Explicitly out of scope |

---

## 3. PHPUnit results

### Full SQLite suite (authoritative local gate)

```text
composer test:with-sqlite
# equivalent: php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit
```

| Metric | Result |
| --- | --- |
| Tests | 728 |
| Assertions | 4190 |
| Skipped | 12 (opt-in `*PostgresTest` without `RUN_POSTGRES_TESTS=1`) |
| Failures / errors | 0 |
| Exit code | 0 |

Baseline claimed before this pass: 727 / 4190 / 11 skipped. Delta: +1 test (`OrderFulfilmentPostgresTest`, skipped on SQLite) → 728 / 12 skipped.

### Focused filter

```text
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit --filter="WorkspaceBusinessBoundary|OrderConfirm|OrderFulfilment|OrderPayment|SalesWorkspace|ChatbotCommercialExtras|OrderLifecycleEvents|OrderIdempotencyIntegrity"
```

| Metric | Result |
| --- | --- |
| Tests | 95 |
| Assertions | 607 |
| Skipped | 1 |
| Exit code | 0 |

---

## 4. Pint result

```text
vendor/bin/pint --test
```

| Result | Exit code `1` — **FAIL** |
| --- | --- |
| Nature | Predominantly `line_ending` across app/tests/migrations (Windows CRLF vs Pint LF expectation), plus scattered style rules |
| Action taken | None — mass reformat would rewrite unrelated WIP. Style gate remains failing until a dedicated CRLF/LF normalization pass is authorized. |

---

## 5. Frontend build result

```text
npm run build
```

| Result | **PASS** — exit `0` |
| --- | --- |
| Tooling | Vite 7.3.6; existing `node_modules` + lockfile; no dependency upgrades |
| Output | `public/build/manifest.json`, CSS/JS assets built |

---

## 6. Migration and rollback verification

Executed against a **temporary SQLite file** only (never the developer `sellora` Postgres database):

| Step | Result |
| --- | --- |
| `migrate --force` | Exit `0` — all migrations including `2026_12_02_000001`–`000011` |
| Task 32 tables after up | `staff_inbox_items`, `fulfilment_batches`, `fulfilment_batch_lines`, `order_payments`, `order_lifecycle_events` present |
| Task 32 columns after up | confirm/delivery/payment/fulfil/negotiation/min-price/bank display columns present (`account_name` / `account_number` / `branch` naming) |
| `migrate:rollback --step=11` | Exit `0` — Task 32 additive migrations reversed |
| Tables/columns after down | Task 32 artifacts removed |

**Note:** Production rollback of financial/audit data remains unsafe (see operations notes). This gate only proves schema up/down on a disposable DB.

---

## 7. PostgreSQL concurrency

Requires `RUN_POSTGRES_TESTS=1` and reachable local DB `sellora_testing` (credentials from `.env`; never the primary `sellora` app DB).

### Executed this pass (PASS)

```powershell
$env:RUN_POSTGRES_TESTS='1'
php vendor/bin/phpunit --filter="OrderFulfilmentPostgresTest|OrderIdempotencyPostgresTest|StockConcurrencyPostgresTest"
```

| Test | Result |
| --- | --- |
| `OrderFulfilmentPostgresTest::test_concurrent_fulfil_without_idempotency_key_cannot_over_issue_stock` | PASS — 8 workers, qty=1: exactly 1 success, 7 rejected; stock −1 once |
| `OrderIdempotencyPostgresTest::test_concurrent_equivalent_replays_recover_to_one_order` | PASS |
| `StockConcurrencyPostgresTest::test_concurrent_receipts_do_not_lose_stock_updates` | PASS |
| Totals | **3 tests, 19 assertions, exit 0** |

### Skipped on SQLite suite (expected)

All `#[Group('postgres')]` tests skip unless `RUN_POSTGRES_TESTS=1` (12 skipped in the full SQLite run after this pass).

### Still not claimed as covered by SQLite

- Concurrent **confirm** races under Postgres (no dedicated confirm concurrency test yet)
- Concurrent **COD / bank payment** recording races
- Full `--group=postgres` suite run in one mixed PHPUnit process with SQLite tests (can leave `sellora_testing` mid-migrate; run Postgres opt-in suites in isolation after recreating `sellora_testing` if needed)

---

## 8. Security and lifecycle regressions tested

Covered by the focused filter + domain tests (SQLite), plus the new Postgres fulfilment race:

- Draft/proposed → confirmed; idempotent double-confirm
- Confirm does not deduct stock or reprice snapshots
- Insufficient stock blocks confirm + deduped staff inbox/handover
- Partial fulfilment via Inventory `issue`; cumulative qty capped; over-fulfil rejected
- Idempotent fulfilment key replay; **Postgres concurrent fulfil without key cannot double-issue**
- COD unpaid until staff collection; bank evidence → `under_review` until staff decision
- Private tenant-scoped evidence disk; path not rendered; cross-tenant forbidden
- Delivery fee + negotiated price snapshots; negotiation floor; null minimum falls back to catalog price
- Chatbot proposals stay `proposed` / staff-reviewed
- Tenant isolation on confirm / fulfil / pay / bank details / inbox / lifecycle events
- Lifecycle events + inbox persist with `outbound_delivery_status=disabled`; kill-switch default false
- Orders / Sales / dashboard KPI semantics covered by existing Task 32 tests

---

## 9. Remaining defects, blockers, unverified production controls

| Item | Status |
| --- | --- |
| Pint style / CRLF gate | **FAIL** — unresolved tree-wide line endings |
| PHPStan/Psalm | **NOT VERIFIED** — not configured |
| Live Meta/WhatsApp/Gemini E2E | **NOT VERIFIED** — intentionally blocked |
| Outbound lifecycle notifications | Disabled; no dispatcher |
| Confirm / payment Postgres concurrency suites | **NOT VERIFIED** (no dedicated tests yet) |
| Independent pen test / backup drill / production migrate | **NOT VERIFIED** / **NOT DONE** |
| Returns, COGS/profit, discounts/taxes, roles matrix, subscription checkout | Deferred / unlocked — not invented |
| Production release | **Not authorized** by this report |

---

## 10. Exact commands and exit codes

| Command | Exit |
| --- | --- |
| `git status` / `git diff --stat HEAD` (baseline inspect only) | 0 |
| `composer test:with-sqlite` (first baseline recount) | 0 (727/4190/11 skip before this pass’s +1 test) |
| `vendor/bin/pint --test` | **1** |
| `npm run build` | 0 |
| Disposable migrate up/down PHP probe (SQLite + extensions) | 0 |
| `php artisan tinker --execute="dump(config('sellora.notifications.order_lifecycle_outbound_enabled')); ..."` | 0 (`false`) |
| `php artisan route:list --name=orders\|payment\|inbox\|sales` | 0 |
| Focused PHPUnit filter (final) | 0 (95/607/1 skip) |
| Full SQLite PHPUnit (final) | 0 (728/4190/12 skip) |
| `RUN_POSTGRES_TESTS=1` Task 32 concurrency filter (final) | 0 (3/19) |

---

## 11. Completion criterion

Evidence-based **local** verification is complete for the gates above.  
**Do not deploy. Do not enable live outbound notifications. Production release remains a separate explicit approval.**

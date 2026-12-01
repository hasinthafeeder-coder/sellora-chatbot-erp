# Sellora Hybrid AI Usage Billing V1

**Status:** Implemented foundation (estimates only; no payment collection)  
**Product:** Sellora by FeederDigital  
**Authority:** Complements `SELLORA_BUSINESS_RULES_V1` and draft `SELLORA_BILLING_ARCHITECTURE_V1`. Does not modify locked business rules. Does not implement Task 32.

---

## 1. Purpose

Document the hybrid AI usage billing foundation:

- Monthly included allowance on an assigned plan
- Extra-usage charges only after allowance exhaustion
- Immutable ledger + period summaries
- Super Admin configuration and tenant estimate views

Out of scope (unchanged): payment gateways, legal invoices, automatic collections, prepaid credit packs, Messenger/Instagram billing activation, media billing, Task 32.

---

## 2. Billable unit (pending business approval)

| Item | Value |
| --- | --- |
| Configured unit | `successful_ai_reply` |
| Approval | **Pending business approval** |
| Billable point | After a customer-visible assistant message is persisted with `metadata.outcome = success` |
| Not billable | Inbound customer messages; status webhooks (`accepted`/`sent`/`delivered`/`read`); queue retries; human replies; internal notes; AI-suppressed system messages; failed AI generations |

Inbound messages, AI generations, and outbound delivery statuses are **not** interchangeable billable units. Plans store an explicit `billing_unit`; only matching eligible events are charged.

---

## 3. Allowance and extra-charge calculation

1. Resolve the tenant’s **active** assigned plan at the usage timestamp.
2. Resolve the calendar-month period in the business timezone (default `Asia/Colombo`).
3. Lock the period summary row (`SELECT … FOR UPDATE`). Concurrent first-create uses a nested savepoint so PostgreSQL unique conflicts do not abort the outer usage transaction.
4. Consume remaining included allowance first.
5. Any remainder becomes extra billable units.
6. Extra charge = `extra_billable_units × extra_unit_rate` using `Brick\Math` / `Money` fixed precision (`DECIMAL(12,2)`).
7. Persist an immutable ledger row with plan/rate/allowance snapshots.
8. Update the period summary in the same transaction.

Zero included allowance and zero extra rate are valid when Super Admin configures them intentionally. Negative values are rejected. Missing or inactive plans never invent a price — usage is recorded as `skipped_no_plan` / `skipped_inactive_plan` with zero charge.

---

## 4. Billing-period policy

- Kind: `calendar_month` (initially the only supported kind).
- Boundaries: first/last instant of the month in the **business timezone**, stored as UTC timestamps.
- Period key: `YYYY-MM` in that timezone.
- December→January transitions use distinct period keys.

---

## 5. Idempotency identity

Tenant-scoped unique constraint: `(business_id, idempotency_key)`.

| Source | Key |
| --- | --- |
| Successful AI reply | `ai_reply:{assistant_message_id}` |
| Admin/test usage | Caller-supplied stable key |
| Reversal | Caller-supplied stable key (duplicate returns original reversal) |

Duplicate processing (webhook retry, queue retry, double submit) returns the original ledger row without creating another charge.

---

## 6. Failure recovery and reconciliation

- Conversation reply path logs billing failures and continues serving the customer message (no second assistant reply is created by billing retry).
- Super Admin usage screen shows ledger outcomes and period summaries.
- Corrections use append-only **reversal** events (never mutate committed usage rows).
- Re-running accounting with the same idempotency key is safe after a successful write.
- Period association uses the **usage event timestamp** (e.g. assistant message `created_at`), not the time a delayed queue worker runs.

### 6.1 Ledger-to-summary reconciliation

Period summaries are **transactionally maintained derived aggregates**. The immutable ledger is authoritative.

`AiUsageBillingReconciliationService`:

1. Computes expected totals from ledger entries for a business + period:
   - Recorded usage not reversed → eligible units, included, extra, charges
   - Reversals exclude the reversed usage from expected totals
   - `skipped_no_plan` / `skipped_inactive_plan` → `unconfigured_skipped_units`
2. Compares against the summary row and reports field-level discrepancies (never hides them).
3. **Dry-run (default):** report only.
4. **Repair:** updates only summary aggregates inside a DB transaction; never edits/deletes ledger rows.
5. Safe to re-run; a matched period remains matched.

Operator command (not a public HTTP endpoint):

```bash
php artisan sellora:reconcile-ai-usage-billing [--business=ID] [--period=YYYY-MM] [--repair]
```

Tenant users cannot invoke reconciliation.

---

## 7. Plan-change policy (explicit)

**Mid-period plan changes take effect immediately for subsequent usage events.**

- Closing the prior assignment sets `effective_until`.
- New usage snapshots the newly assigned plan’s rate/allowance/currency.
- Historical ledger rows are never rewritten.
- Remaining allowance display uses the currently assigned plan’s included units minus included units already consumed in the period.

---

## 8. Configuration requirements

Super Admin must explicitly configure:

- Plan name and stable code
- Billing unit
- Included monthly units
- Extra-usage rate
- Currency (e.g. `LKR`)
- Active/inactive status
- Tenant plan assignment

No commercially binding seed prices are enabled for production.

---

## 9. Authorization

- Plan create/update/assign/usage inspection: `users.is_platform_admin` + `platform.admin` middleware + `BillingPlanPolicy`.
- Tenant usage views: authenticated active membership via `BusinessContext` (same convention as Chatbot Control Center). Tenants cannot create plans, change rates, or assign themselves plans.

---

## 10. Super Admin UI alignment

The System Admin shell reuses the tenant workspace design system:

- Same CSS tokens (`bg-background`, `shell-nav-link`, `shell-brand-mark`, sidebar width variables)
- Same Alpine `appShell()` pattern (collapsible desktop sidebar + mobile drawer)
- Shared components: `x-layout.content-container`, `x-layout.page-header`, `x-ui.*`, `x-forms.*`, `x-tables.*`, `x-feedback.*`

Admin-specific pieces (separate routes/auth, no BusinessContext):

- `x-layout.admin`, `x-layout.admin-sidebar`, `x-layout.admin-top-bar`
- `config('sellora.admin_navigation')` / `App\Support\Admin\Navigation`

Tenant branding/workspace switcher is intentionally absent from the admin top bar.

## 11. Implemented vs remaining

**Implemented**

- Schema, services, idempotent ledger, period summaries
- ConversationManager integration at successful AI reply persist
- Super Admin plan/assignment/usage UI (tenant-aligned shell)
- Tenant Control Center + usage history (estimates labeled)
- Ledger/summary reconciliation service + Artisan dry-run/repair command
- Automated feature tests + opt-in PostgreSQL concurrency group

**Remaining / out of scope**

- Payment collection, invoices, tax
- Prepaid packs / earliest-expiry credit consumption from draft billing architecture
- Pausing AI on unpaid renewal (subscription lifecycle)
- Final commercial approval of the billable unit and plan entitlements
- Task 32 and commerce finance domains

**Open business decision:** whether `successful_ai_reply` is the commercially approved billable unit.

# SELLORA — TASK 32 / LD-1 ORDER LIFECYCLE BLOCKER RESOLUTION AUDIT

**Date:** 2026-11-27  
**Type:** Code + documentation audit (no Task 32 implementation)  
**Authority:** `SELLORA_BUSINESS_RULES_V1` v1.1 · `SELLORA_SALES_LIFECYCLE_DECISIONS_V1` (LD-1 – LD-17)  
**Related:** `docs/AI_SALES_ORDER_E2E_COMPLETION_REPORT_V1.md` · `docs/SELLORA_COMPLETION_AUDIT.md` · `docs/SELLORA_DEVELOPMENT_BACKLOG_V1.md` Task 32

**Verdict:** **Gate unresolved.** No approved staff confirmation workflow exists. Business behaviour was not changed. Customer chat confirmation remains a gate to `proposed` only.

---

## 1. Exact meaning of Task 32 / LD-1 (repository documentation)

### LD-1 (locked principle)

From `docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` §3.1:

> Orders may be drafted or proposed before confirmation. **Only an authorized authenticated business member can confirm an order. AI and customers cannot confirm.**

"Authorized" means the existing boundary: User → active business membership → BusinessContext → resource. The addendum creates **no** roles and **no** permission matrix.

Related locked principles:

| ID | Principle |
| --- | --- |
| LD-2 | Confirmation validates integrity/ownership/qty/prices/stock availability; freezes commercial terms + customer snapshots; records `confirmed_at` + `confirmed_by_user_id`; **does not deduct stock**; **does not collect payment** |
| LD-6 | Stock is deducted **atomically at pick/issue** to a fulfilment batch, not at confirmation |

### Task 32 (implementation gate — still blocked)

From backlog Task 32 and addendum §1 / §5 / §7:

| Item | Status |
| --- | --- |
| Business principles LD-1 – LD-17 | **Locked** (Task 31 complete) |
| Persisted status names | **Not locked** |
| Transition matrix | **Not locked** |
| Partial-quantity data model | **Not locked** |
| Money allocation algorithm | **Not locked** |
| Operational workflows (pick/issue, dispatch, delivery, COD, etc.) | **Not locked** |
| Task 32 application code | **Blocked** until a detailed implementation specification exists **and** Task 32 is **explicitly released** |

There is **no** file named `SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1` (or equivalent) in the repository. Principles alone are not an implementation specification and must not be treated as release.

---

## 2. Does staff confirmation already exist?

**No.**

| Surface | Evidence |
| --- | --- |
| `OrderStatus` | Only `draft`, `proposed` (`app/Domain/Orders/Enums/OrderStatus.php`) |
| `OrderService` | `createDraft`, `createProposed`, list/assert only — **no** `confirm()` / transition method |
| `Order` model | No `confirmed_at` / `confirmed_by_user_id` columns or fillable fields |
| `OrderPolicy` | `viewAny`, `view`, `create` only — **no** update/confirm ability |
| `OrderController` | `index`, `create`, `store` (draft), `show` only |
| Routes | No confirm / update / cancel / fulfilment routes |
| Orders UI | Read-only show + draft create; no confirm button |
| `/sales` | Placeholder text stating Task 32 is blocked |
| Inventory link | `StockMovementService::issue` exists for **manual** inventory; **not** order-linked |
| Spec document | Task 32 implementation specification **absent** |

---

## 3. Which existing action transitions proposed → confirmed?

**None.**

Verified create path (stops at `proposed`):

```text
ChatOrderProposalPipeline
  → CreateProposedOrderAction::handle
  → OrderService::createProposed
  → OrderProposalValidator::validate
  → OrderService::persistValidatedProposed / persistOrder
  → orders.status = proposed
```

`persistOrder` rejects any status other than `draft` / `proposed`.

Staff draft path: `POST /orders` → `OrderService::createDraft` → status `draft`. Also no confirm transition.

---

## 4. May customer confirmation legally create a confirmed sale?

**No** under current locked rules.

- LD-1 and `SELLORA_BUSINESS_RULES_V1` §21 / §32: AI and customers **cannot** confirm.
- Chat `customer_confirmed` is only a **persistence gate** for creating/reusing a `proposed` order (`ChatOrderProposalPipeline` docblock; `docs/chatbot/ORDER_EXTRACTION.md`).
- Tests assert proposed-only and no stock deduction (`OrderProposalValidationTest`, `ChatOrderProposalPipelineTest`).

Inferring that customer “yes” may become ERP confirmation would violate LD-1. It is not an open interpretation; it is forbidden.

---

## 5. Smallest required business decision

**Product owner must authorize Task 32 by:**

1. Authoring and approving `docs/SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1.md` covering addendum §5 (at minimum the decision requests below), **and**
2. Explicitly releasing Task 32 in the backlog (status change from Blocked → Ready/In progress).

Until both happen, **no** confirmation, fulfilment-issue-from-order, delivery, or COD code may be added.

### Decision request (product owner)

Approve answers for each item. Do **not** implement until answers are recorded in the Task 32 spec and Task 32 is released.

| # | Decision needed | Why it cannot be inferred |
| --- | --- | --- |
| D-A | Persisted status name for a confirmed order (e.g. whether `confirmed` is approved) | Addendum §5: status names not locked; inventing names is forbidden |
| D-B | Legal transitions: `draft`→confirmed? `proposed`→confirmed? both? who may trigger | Transition matrix not locked |
| D-C | Confirm-time failure response when stock-availability validation fails | LD-2 requires validation, not the failure UX/API |
| D-D | Order-level confirmation retry / idempotency | Only issue-time idempotency is locked (LD-7) |
| D-E | Pre-confirmation editability of draft/proposed lines and customer fields | Explicitly unresolved in addendum §5 |
| D-F | Partial-quantity persistence model for fulfilment | Not locked |
| D-G | Money allocation algorithm (discounts/charges/rounding/residuals) before any confirm-time financial calc beyond current subtotal=total | LD-11; discounts/taxes remain unlocked |
| D-H | Operational workflow for pick/issue batch identity and how Sales calls Inventory `issue` | Not locked; inventory primitive exists but linkage is unspecified |
| D-I | Whether `/sales` folds into Orders or becomes a real module | Backlog IA; hollow placeholder today |
| D-J | Confirm authorization: any active member (current convention) vs wait for roles lock | Roles matrix unlocked (`SELLORA_BUSINESS_RULES_V1` §4); LD-1 uses membership boundary only |

**Smallest safe product resolution after release:** implement **staff confirm/freeze only** first (validate, freeze, `confirmed_at` / `confirmed_by_user_id`, no stock), consuming existing `proposed` (and optionally `draft`) orders via domain service + policy + UI — then fulfilment issue as a second slice per the same spec. Do not invent a parallel order-creation path and do not let chat confirm.

---

## 6. Implementation plan (apply only after D-A…D-J approved + Task 32 released)

Ordered slices. Each slice must cite the approved spec section.

### Slice A — Staff confirmation (no stock)

1. Migration: approved confirmed status value(s); `confirmed_at`, `confirmed_by_user_id`; any freeze fields required by spec.
2. Extend `OrderStatus` **only** with approved values.
3. `OrderService::confirm(Business, Order, User)` (or name from spec): revalidate per LD-2; enforce transition matrix; record confirmer + timestamp; **zero** calls to `StockMovementService`.
4. `OrderPolicy` ability for confirm under existing membership boundary (unless D-J waits on roles).
5. Thin controller + route + Orders show UI action for authorized members.
6. Tests: tenant isolation; proposed→confirmed happy path; invalid transitions; duplicate confirm; stock_quantity and movement count unchanged; AI/customer cannot invoke.

### Slice B — Fulfilment issue (stock)

1. Fulfilment batch schema per D-F / D-H.
2. Atomic pick/issue: Sales triggers Inventory `issue` only; lock; no negative stock; no over-fulfilment; idempotent retries (LD-6, LD-7, LD-8).
3. Tests: stock deducted only here; concurrency; double-issue protection; tenant isolation.

### Slice C — Delivery / COD (later within Task 32 if in-scope of the same release)

Only after Slice A/B and only for workflows locked in the Task 32 spec (LD-9 – LD-14). Post-delivery returns remain excluded (LD-16).

**Out of scope until separate approval:** customer/AI confirmation path; inventing roles; parallel create-confirmed APIs; stock at confirmation.

---

## 7. Code behaviour preserved this audit

No application code, migrations, routes, views, or policies were changed for confirmation/fulfilment.

Regression evidence (commands + results): see §8 and the completion audit update dated 2026-11-27 (Task 32 / LD-1 blocker audit).

---

## 8. Test commands and results

Executed during this audit (SQLite PHPUnit):

```bash
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/phpunit/phpunit/phpunit --filter="OrderProposalValidationTest|OrderFoundationTest|OrderCustomerLinkTest|ChatOrderProposalPipelineTest"
```

**Result:** `OK (32 tests, 205 assertions)` — 2026-11-27

Existing coverage already asserts:

- Proposed order is never a confirmed sale and does not deduct stock.
- Customer confirmation gate creates/reuses `proposed` only.
- Duplicate confirmation reuses existing proposed order.
- Draft create does not mutate stock.

No new confirmation/fulfilment tests were added because no approved implementation exists to cover. Gate remains unresolved.

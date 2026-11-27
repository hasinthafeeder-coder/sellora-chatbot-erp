# SELLORA_SALES_LIFECYCLE_DECISIONS_V1

**Status:** **LOCKED** at the business-principle level (decisions LD-1 – LD-17). Implementation specification **not** locked — Task 32 remains **Blocked**.  
**Task:** 31 (Sales lifecycle lock)  
**Lock date:** 2026-10-24  
**Authority:** `SELLORA_BUSINESS_RULES_V1` remains authoritative. This addendum supplements it (see `SELLORA_BUSINESS_RULES_V1` §11.1) and does **not** weaken, rewrite, or reinterpret any previously locked rule. Where this addendum is silent, `SELLORA_BUSINESS_RULES_V1` (including §32) governs.

---

## 1. Lock status and what the lock covers

This addendum records the explicitly approved sales lifecycle policy (decisions **LD-1 – LD-17**, §3).

| Layer | Status |
| --- | --- |
| Business principles LD-1 – LD-17 (§3) | **LOCKED** at the business-principle level |
| Persisted status names, transition matrix, partial-quantity data model, money allocation algorithm, operational workflows | **NOT locked** — require the Task 32 implementation specification (§5) |
| Task 32 (confirmed sale and fulfilment implementation) | **Blocked** until that specification exists and Task 32 is explicitly released |

The lock is a statement of business principles. It is **not** an implementation specification and must not be read as one. Implementation details listed in §5 are not approved business decisions and must not be inferred from the wording of this addendum.

This task (Task 31) is documentation only. No application code, migrations, routes, views, configuration, or dependencies are changed by it.

---

## 2. Scope and exclusions

### 2.1 In scope

Business principles for the sales order lifecycle from draft/proposed orders through confirmation, fulfilment, delivery, cash-on-delivery (COD) collection, failed-delivery handling, and the separation of the related financial amounts.

### 2.2 Explicitly out of scope

| Excluded | Position |
| --- | --- |
| Post-delivery customer returns and refunds | Excluded from Task 32 until separately specified and approved (LD-16) |
| Formal revenue recognition policy | Deferred (LD-17) |
| COGS / costing method | Deferred (LD-17); remains the Task 33 decision gate (`SELLORA_BUSINESS_RULES_V1` §14, §32) |
| Cash-custody accounting | Not addressed by this addendum |
| Roles / permission matrix | Not locked (`SELLORA_BUSINESS_RULES_V1` §4, §32); this addendum creates no roles |
| Discount and tax rules | Not locked (`SELLORA_BUSINESS_RULES_V1` §32); this addendum only requires that deterministic allocation be defined before financial calculations are implemented (LD-11) |
| General-purpose audit subsystem | Not approved; none may be created without explicit approval (LD-15) |
| Billing, multi-currency, and any other unlocked §32 topic | Unchanged |

---

## 3. Locked decisions

Decision numbers LD-1 – LD-17 correspond one-to-one to the approved decision list for Task 31.

### 3.1 Order creation and confirmation

**LD-1 — Drafting, proposing, and who may confirm.**
Orders may be drafted or proposed before confirmation. Only an authorized authenticated business member can confirm an order. AI and customers cannot confirm.

*Clarification (no new rule):* "authorized" means authorized under the existing authorization boundary (User → active business membership → BusinessContext → resource). This addendum creates no roles and no permission matrix; any role-based restriction on confirmation awaits the roles lock (`SELLORA_BUSINESS_RULES_V1` §4, §32).

**LD-2 — What confirmation does and does not do.**
Confirmation:

- validates order integrity, business ownership, quantities, prices, and stock availability;
- freezes commercial terms and customer snapshots;
- records `confirmed_at` and `confirmed_by_user_id`;
- does **not** deduct stock;
- does **not** collect payment.

### 3.2 Separation of state

**LD-3 — Distinct states.**
Order state must remain distinct from fulfilment state, delivery state, and payment state. No single status may stand in for more than one of these.

### 3.3 Fulfilment

**LD-4 — Partial fulfilment.**
Partial fulfilment is supported by line and by quantity. Outstanding quantities remain attached to the confirmed order until they are fulfilled or explicitly resolved. Replenishment permits later, independent fulfilment batches.

**LD-5 — Resolving remaining quantities.**
Remaining quantities may be explicitly cancelled or resolved. Each such resolution must carry a reason, an actor, and a timestamp. Historical completed events must be preserved.

**LD-6 — When stock is deducted.**
Stock is deducted atomically at pick/issue to a fulfilment batch, **not** at confirmation. Dispatch and delivery are separate events.

**LD-7 — Issue-time safeguards.**
At issue time the system must:

- recheck stock under appropriate locking;
- prohibit negative stock;
- prohibit over-fulfilment;
- make retries idempotent.

Stock mutation continues to belong to the Inventory domain (`SELLORA_BUSINESS_RULES_V1` §12); Sales may only trigger it.

**LD-8 — Fulfilment batch integrity.**
Each fulfilment batch must be atomic, uniquely identifiable, and traceable to the order, the order lines, and the stock movements it created.

### 3.4 Delivery and payment

**LD-9 — COD collection.**
COD is collected per successful delivery, for the quantities delivered. Delivery is not proof of payment.

**LD-10 — Distinct, reconcilable amounts.**
The following must be kept distinct and reconcilable:

- confirmed order value;
- fulfilment value;
- delivery value;
- actual collections;
- adjustments.

**LD-11 — Frozen prices and allocation rules.**
Frozen prices and commercial terms are used. Deterministic allocation of discounts and order-level charges, monetary precision, rounding, and residual reconciliation must be defined **before** any financial calculation is implemented. (This does not lock discounts or order-level charges as features; see §2.2.)

**LD-12 — Delivery outcome recording.**
Each delivery records its outcome, the actual quantities, a timestamp, and the responsible actor. Supporting evidence should be configurable; mandatory photos are not assumed.

**LD-13 — Failed delivery and stock.**
A failed delivery does not automatically restore stock. A return receipt and the condition of the goods are recorded. Only goods that were physically received **and** approved as sellable may return to available stock.

**LD-14 — Refunds, reversals, adjustments, and collection references.**
Refunds/reversals and adjustments are separate financial events. Payment collections must carry unique references and have duplicate protection.

### 3.5 Cross-cutting protections and exclusions

**LD-15 — Isolation, authorization, history, audit.**
Tenant isolation, existing authorization boundaries, and historical records are preserved. No new general-purpose audit subsystem may be created without explicit approval.

**LD-16 — Post-delivery returns and refunds.**
Post-delivery customer returns and refunds are excluded from Task 32 until separately specified and approved.

**LD-17 — Deferred accounting policy.**
Formal revenue recognition and COGS policies remain deferred.

---

## 4. Distinct dimensions (conceptual, not a data model)

LD-3 and LD-10 require the following to remain separate. This table names concepts only; it does **not** define status names, columns, or tables.

| Dimension | Concept | Decisions |
| --- | --- | --- |
| Order state | Commercial state of the order (draft/proposed → confirmed; resolution of remaining quantities) | LD-1, LD-2, LD-5 |
| Fulfilment state | Issue of stock to fulfilment batches, by line and quantity | LD-4, LD-6, LD-7, LD-8 |
| Delivery state | Dispatch and delivery outcome, actual quantities, actor, timestamp | LD-6, LD-12, LD-13 |
| Payment state | Collections (COD per successful delivery) with unique references | LD-9, LD-14 |
| Money amounts | Confirmed order value · fulfilment value · delivery value · actual collections · adjustments | LD-10, LD-11, LD-14 |

---

## 5. Not locked — Task 32 implementation specification required

The policy above is locked at the business-principle level. The following **remain unresolved**. They are not approved business decisions and are **not** to be invented by an implementation task:

| Unresolved item | Notes |
| --- | --- |
| Persisted status names | Current code has only `draft` / `proposed` (Appendix A). No other names are approved. |
| Transition matrix | Which transitions are legal, from which states, and who may trigger each. |
| Partial-quantity data model | How fulfilled / outstanding / resolved quantities per line are persisted. |
| Money allocation algorithm | Deterministic allocation, precision, rounding, and residual reconciliation (LD-11). |
| Operational workflows | Pick/issue, dispatch, delivery recording, COD collection, failed-delivery handling, return receipt, and quantity resolution. |

Further details that the Task 32 specification must also settle rather than assume (none is approved here):

- confirmation retry/idempotency behavior at order level (LD-7 covers issue-time retries only);
- handling when stock-availability validation fails at confirmation (LD-2 requires the validation, not the failure response);
- editability of draft/proposed orders before confirmation, and cancellation effects other than LD-5 resolution of remaining quantities;
- locking technique, fulfilment batch identifier format, and payment reference format;
- the configurable evidence mechanism for delivery (LD-12);
- per-action authorization beyond the existing boundary (roles remain unlocked).

Task 32 must not start until a detailed implementation specification covering these items exists **and** Task 32 is explicitly released.

---

## 6. Traceability from the Task 31 decision brief (D1 – D10)

The earlier decision brief posed ten open questions. Their resolution status after this lock:

| Brief item | Resolution |
| --- | --- |
| D1 Status model and transitions | Principles only (LD-1 – LD-6). Status names and transition matrix → Task 32 specification (§5) |
| D2 Who may confirm | LD-1: authorized authenticated business member only; AI and customers cannot confirm |
| D3 Confirmation idempotency | Issue-time retries must be idempotent (LD-7). Order-level confirmation retry behavior → Task 32 specification |
| D4 Stock timing | LD-6: deducted at pick/issue to a fulfilment batch, not at confirmation |
| D5 Insufficient stock | Stock availability is validated at confirmation (LD-2) and rechecked at issue (LD-7); negative stock and over-fulfilment prohibited. Failure handling details → Task 32 specification |
| D6 Cancellation and stock restoration | LD-5 (explicit resolution of remaining quantities) and LD-13 (no automatic restoration). Other cancellation effects → Task 32 specification |
| D7 Returns and refunds | Failed-delivery return receipt: LD-13. Post-delivery returns/refunds: excluded (LD-16). Refunds/reversals are separate financial events (LD-14) |
| D8 COGS timing | Deferred (LD-17); method remains Task 33 |
| D9 Editability | Commercial terms and customer snapshots frozen at confirmation (LD-2). Pre-confirmation editability → Task 32 specification |
| D10 Confirm-time audit fields and price freeze | `confirmed_at`, `confirmed_by_user_id`, frozen commercial terms and snapshots (LD-2). No general-purpose audit subsystem (LD-15) |

---

## 7. Task 31 / Task 32 outcome

| Item | Result |
| --- | --- |
| Task 31 (business-policy lock and documentation) | **Complete** — policy locked at business-principle level; documentation only |
| Task 32 | **Blocked** — pending detailed implementation specification (§5) and explicit release |
| `SELLORA_BUSINESS_RULES_V1` | Unchanged except for the §11.1 reference to this addendum |
| Runtime behavior | Unchanged — no code, migration, route, view, config, or dependency change |

---

## 8. Verification record

Lock was marked only after the following checks (2026-10-24):

| Check | Result |
| --- | --- |
| Each approved decision 1–17 is recorded as LD-1 – LD-17 with its required elements (automated phrase check of §3 against the approved decision wording) | Passed — 0 missing |
| Unresolved items (status names, transition matrix, partial-quantity data model, money allocation algorithm, operational workflows) stated as **not** locked (§1, §5) | Passed |
| Exclusions recorded: post-delivery returns/refunds, revenue recognition, COGS, cash-custody accounting, new roles, general-purpose audit subsystem (§2.2) | Passed |
| `SELLORA_BUSINESS_RULES_V1` diff is additive only (§11.1 reference); §32 and all other sections untouched | Passed — 0 removed lines |
| Only documentation files changed; no runtime file added, changed, or removed (file-hash comparison before/after; `node_modules`, `vendor`, `storage`, `.git` excluded) | Passed |
| Backlog, roadmap, README, and this addendum agree: Task 31 Complete, Task 32 Blocked | Passed |

Not performed: automated test suite (not applicable to a documentation-only change). The workspace is not a Git repository, so the diff was taken against a pre-edit snapshot rather than `git diff`.

---

## 9. Versioning

**SELLORA_SALES_LIFECYCLE_DECISIONS_V1** — locked addendum to `SELLORA_BUSINESS_RULES_V1`.  
Changes to LD-1 – LD-17 require a new version of this addendum (or a business-rules revision), not an in-place edit. The Task 32 implementation specification is a separate document and must not be recorded as an edit to these decisions.

---

## Appendix A — Pre-lock repository evidence (historical)

The material below is the repository evidence recorded in the earlier decision brief (2026-10-14), retained for context. It describes the state **before** this lock. Where it conflicts with §1–§7 (for example "not locked", "Gap", or §32 "unlocked" wording), §1–§7 govern. Option lists from the earlier brief are superseded by §3 and §6 and are not approved choices.

### A.1 Already locked (do not re-ask)

These constraints are already authoritative in `SELLORA_BUSINESS_RULES_V1`. Task 32 must honor them without inventing exceptions.

| Topic | Locked rule | Consequence for sales lifecycle |
| --- | --- | --- |
| AI boundary | §20–§22: AI proposes only; may not create confirmed sales, mutate inventory, alter finance, or persist domain transactions | No AI-only confirmation path; proposal → domain validation → human confirmation → domain sale |
| Confirmation ownership | §11: application/domain layer validates the sale at confirmation; confirmed sale must not depend on AI persistence | Confirmation is a domain transition |
| Sales ≠ inventory | §12: sales may trigger inventory ops; mutation belongs to Inventory domain; no arbitrary controller/AI stock decrement | Sale confirmation must call inventory services (e.g. issue), not write `stock_quantity` directly |
| Historical money | §6.3, §11, §15: preserve historical sale values; fixed-precision money; no float source of truth | Confirmation must keep line snapshots; later catalog changes must not rewrite confirmed lines |
| Cost vs price | §6.2: purchase cost ≠ selling price | Confirmation must not treat selling price as COGS |
| Currency / locale defaults | LKR, Asia/Colombo; no multi-currency invention | Confirmed sales continue business currency (today LKR default) |
| Tenancy / auth shape | User → membership → BusinessContext → resource; client business IDs are never authorization | Confirmation must be business-scoped like draft create |
| Roles matrix | §32 unlocked | Until roles are locked, authorization cannot invent owner/cashier/manager splits |
| Exact statuses / confirm / cancel / return / COGS method | §32 unlocked | Must not invent these in implementation tasks |
| Discounts / taxes | §32 unlocked | Totals remain subtotal = total until separately locked |
| Proposal workflow shape | §21–§22 architecture: Conversation → Proposal → Validation → Confirmation → Sale | Exact statuses and confirmation actor rules still require separate lock (§22, §32) |

Related ADRs that reinforce (do not expand) the above: AD-004 (AI proposals validated by application), AD-008 (business rules authority).

---

### A.2 Repository evidence — current lifecycle

#### A.2.1 Statuses that exist

`OrderStatus` enum and persistence allow only:

| Status | Meaning in code | Confirmed sale? |
| --- | --- | --- |
| `draft` | Staff-created order via `OrderService::createDraft` | No |
| `proposed` | Validated proposal path via `OrderService::createProposed` / `persistValidatedProposed` | No |

Schema default on `orders.status` is `'proposed'` (original AI Sales Proof migration). There is **no** DB check constraint limiting status values, but the domain enum and `OrderService::persistOrder` reject creation of any status other than `draft` / `proposed`.

There are **no** implemented statuses named `confirmed`, `completed`, `cancelled`, `returned`, or equivalent — and no services/routes that transition into them.

#### A.2.2 How `draft` is created

| Step | Behavior |
| --- | --- |
| Entry | HTTP `POST /orders` → `OrderController::store` → `OrderService::createDraft` |
| Auth | Session + active business context; `OrderPolicy::create` (active membership only) |
| Pricing | Server resolves catalog selling prices via `OrderLineResolver`; client prices/totals ignored |
| Customer | Optional active same-business customer; name/phone snapshotted at create |
| Idempotency | Optional `idempotency_key` unique per business; replay returns existing order |
| Stock | **No** stock mutation; tests assert quantity and movement count unchanged |
| Edit / convert | **No** update/edit/delete/confirm routes or service methods |

UI: list / create / show only (`orders.index|create|store|show`). Show page is a read-only commercial snapshot.

#### A.2.3 How `proposed` is created

| Step | Behavior |
| --- | --- |
| Entry | Domain only today: `OrderService::createProposed` (validate then persist) or `persistValidatedProposed` after `OrderProposalValidator` |
| HTTP / chat | **Not** wired to workspace routes or chat persistence (Task 36 still open) |
| Validation | Catalog ownership, sellability, quantities, optional customer/conversation, reject tampered `status` / commercial fields |
| Persist | Status forced to `proposed`; stores `proposal_payload`; never a confirmed sale |
| Stock | **No** stock mutation; tests assert unchanged |
| Edit / convert | **No** update or confirm path |

#### A.2.4 Confirmed / cancelled / returned / completed

| Area | Actual behavior |
| --- | --- |
| Routes | None for confirm, cancel, return, refund, complete |
| Services | `OrderService` has create/list/assert only — no transition methods |
| Policy | `viewAny`, `view`, `create` only — no update/confirm ability |
| `/sales` | Placeholder controller (“Record and review sales activity”) — not a sales lifecycle |
| Stock from sales | Orders domain does **not** call `StockMovementService` |
| Manual stock issue | Inventory UI/domain can `issue` stock independently; not linked to orders |
| Inventory negative guard | `StockMovementService` rejects resulting quantity &lt; 0 (`Stock quantity cannot become negative.`) — inventory primitive exists; sales confirmation policy for insufficient stock is **not** defined |
| Purchase analogy | Purchases implement `draft` → `received` with inventory `receive` — **not** a sales lifecycle and must not be copied as an authorized sales rule |

#### A.2.5 Audit / history already present on orders

On create, orders already store:

- business scope, optional conversation, optional `created_by_user_id`
- status (`draft` / `proposed`)
- customer link + name/phone snapshots
- delivery address, payment method (optional free text)
- line snapshots: product/variant ids, names, SKU, qty, unit price, line total
- order `subtotal` / `total` / `currency`
- `proposal_payload` (proposed path), `validation_errors` column (nullable; not used as a failed-persist store today)
- `idempotency_key`

Stock movements (when used elsewhere) are append-only with reason/reference/idempotency/user — relevant if/when sales issue stock.

---

### A.3 Comparison to locked rules

| Locked expectation | Current state | Gap |
| --- | --- | --- |
| Distinguish proposal from sale (§22) | `draft` / `proposed` only; never confirmed | Confirmation status + transition undefined (§32) |
| Human confirmation before domain sale (§21) | No confirmation transition | Actor + UX + API undefined (§32 Order confirmation) |
| Domain validates at confirm (§11) | Validation exists for proposals/drafts at create; not at confirm | Confirm-time revalidation rules undefined |
| Sale may trigger inventory; inventory owns mutation (§12) | `issue()` exists; unused by sales | When/how sales call issue undefined |
| Preserve historical sale values (§6.3) | Snapshots on create | Confirm-time freeze vs reprice undefined |
| Exact lifecycle / cancel / return (§32) | Not implemented | Explicit PO lock required |
| COGS method (§14, §32) | Not implemented | Owned by Task 33; lifecycle only needs *timing* relative to confirm |

---

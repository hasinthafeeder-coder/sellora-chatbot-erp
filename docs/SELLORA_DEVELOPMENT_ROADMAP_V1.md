# SELLORA — DEVELOPMENT ROADMAP V1

**Product:** Sellora by FeederDigital  
**Document status:** LOCKED baseline for planning  
**Version:** 1.0  
**Purpose:** Authoritative development roadmap for Sellora delivery phases. Companion backlog: `docs/SELLORA_DEVELOPMENT_BACKLOG_V1.md`.

**Wording alignment (2026-10-24):** Phase D, Phase G, the phase-dependency note, and delivery principle 9 now match the locked sales lifecycle addendum and business rules Version 1.1. Confirmation validates and freezes the order and does not deduct stock. Only an authorized authenticated business member may confirm. Task 32 remains blocked. Phase order and this document’s version are unchanged.

---

## 1. Document authority

| Document | Role |
| --- | --- |
| `docs/SELLORA_BUSINESS_RULES_V1.md` | Business and security authority (unchanged by this roadmap) |
| `docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` | Locked addendum (Task 31): sales lifecycle business principles; subordinate to business rules |
| `docs/SELLORA_UI_UX_ARCHITECTURE_V1.md` | Workspace shell / IA |
| `docs/SELLORA_DESIGN_SYSTEM_V1.md` (rev 1.1) | Visual / component patterns |
| `docs/ARCHITECTURE.md` / `docs/DECISIONS.md` | Modular monolith, stack, ADRs |
| This document | Phase order, dependencies, completion criteria |
| `docs/SELLORA_DEVELOPMENT_BACKLOG_V1.md` | Actionable tasks and status |

This roadmap does **not** invent unlocked rules from business rules §32, authorize billing implementation, reopen completed UI redesign work, or change application code.

**Stack preserved:** Laravel modular monolith · Blade · Alpine.js · Tailwind CSS v4 · Vite · PostgreSQL · Redis · Gemini behind `AIProviderInterface`.

---

## 2. Product objective

Sellora is an AI-powered social-commerce platform for independent businesses. Near-term delivery focuses on a **tenant-secure business workspace** that operators can use to manage catalog, inventory, customers, draft sales, expenses, and reports in Sri Lanka (LKR, Asia/Colombo), with an AI sales assistant that proposes—never confirms—transactions.

Longer term: production readiness for Sri Lanka launch, then Malaysia expansion readiness without inventing multi-currency behavior ahead of approved rules.

### Delivery principles

1. **Business rules first** — `SELLORA_BUSINESS_RULES_V1` is non-negotiable; stop on §32 gaps.
2. **Server-side tenancy** — User → active membership → `BusinessContext` → resource. Client/AI business IDs are never authorization.
3. **AI is not system of record** — proposals only; domain validates and persists.
4. **Money and history** — fixed-precision decimals; purchase cost ≠ selling price; preserve historical sale values.
5. **Product ≠ inventory** — stock changes only via auditable inventory domain.
6. **Soft-deactivate** referenced master data; do not hard-delete when historically referenced.
7. **Thin controllers** — domain/application services own logic; UI is not source of truth.
8. **Test as gate** — tenant isolation, money math, and auth boundaries ship with automated tests.
9. **No silent invention** — roles, COGS method, discounts, taxes, and handover details require a product-owner lock before implementation. Sales lifecycle principles already locked in `SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` are followed as locked. Persisted status names, the transition matrix, and the other Task 32 implementation details are not locked and must not be invented. Task 32 remains blocked until that specification exists and Task 32 is explicitly released.

---

## 3. Development phases

### Phase A — Baseline and planning

Establish authoritative docs, architecture decisions, design system, and this roadmap/backlog. No new product features in the planning close-out task.

**Completion criteria**

- Locked business rules, UI/UX architecture, and design system (rev 1.1) are the authorities.
- Architecture and ADRs describe the **implemented** Blade + Alpine stack (AD-009 / AD-010).
- Roadmap + backlog exist and reflect codebase evidence, not aspirational page existence.

### Phase B — Business workspace and access

Authenticated business workspace: session auth, memberships, `BusinessContext`, business switch/create, settings (safe fields), platform-admin separation, workspace shell/navigation.

**Completion criteria**

- Guests cannot access workspace or chat APIs.
- Active membership + server `BusinessContext` required for business-scoped routes.
- Platform admin is separate from tenant membership `role`; membership role never grants admin.
- Business create/switch/settings do not accept client-authored authorization or tenant IDs as proof.
- Shell/IA matches locked UI/UX architecture; design tokens follow design system.

### Phase C — Product catalogue and inventory

Business-owned categories/products/variants with selling and cost prices; auditable stock movements; suppliers and purchases that feed inventory through the inventory domain.

**Completion criteria**

- Catalog CRUD + soft-deactivate; SKUs scoped per business; catalog never mutates stock.
- Stock changes only via inventory domain (opening/receipt/issue/adjustment) with audit trail and tenant isolation.
- Suppliers are business-owned master data with soft-deactivate when referenced.
- Purchases are business-owned, associate supplier when present, and affect stock only through inventory services.
- Cross-business catalog/inventory leakage covered by automated tests.

### Phase D — Customers and orders

Business-owned customers; draft (and later confirmed) sales orders with server-side pricing and historical snapshots; sales domain triggers inventory without controllers/AI mutating stock.

**Completion criteria**

- Customer CRUD + soft-deactivate; tenant isolation.
- Orders are business-scoped; prices/totals/currency resolved server-side; historical item snapshots preserved.
- Draft vs confirmed sale distinction enforced; confirmation follows the locked sales lifecycle addendum (`SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md`) and the Task 32 implementation specification.
- Confirmation validates and freezes the order and does not deduct stock. Stock is deducted atomically at fulfilment issue, only via the inventory domain, and only after the Task 32 implementation specification exists, Task 32 is explicitly released, and that work is implemented. Task 32 remains **Blocked**.
- `/sales` is not a hollow placeholder once sales capability is delivered (or is intentionally folded into Orders with documented IA decision).

### Phase E — Expenses and profit

Business-owned expenses with fixed-precision money; profit views consistent with locked financial model once COGS method is locked.

**Completion criteria**

- Expenses CRUD (or equivalent) business-scoped, decimal money, no float arithmetic.
- Gross/net profit calculations use domain logic and locked COGS method (blocked until costing lock).
- Frontend never owns financial truth.

### Phase F — Business reports

Operator-facing reports for sales, inventory, expenses, and profit—business-scoped, reproducible from domain data.

**Completion criteria**

- Report queries are tenant-scoped and use fixed-precision aggregates.
- Reports do not invent taxes/discounts/returns behavior beyond locked rules.
- Empty/error states follow design system patterns.

### Phase G — AI sales assistant

Grounded multilingual sales chat; structured order proposals validated by domain; human handover only under locked rules; never confirm sales or mutate inventory/finance.

**Completion criteria**

- Chat remains business-scoped with IDOR protection and rate limiting.
- Catalog context comes only from active business data.
- Proposal → validation → confirmation by an authorized authenticated business member (AI and customers cannot confirm) → domain persistence. Confirmation does not deduct stock.
- Handover flags/routing follow locked handover rules (blocked until §32).
- Gemini stays behind `AIProviderInterface`; keys never exposed to the browser.

### Phase H — Production readiness and Sri Lanka launch

Operational hardening for Sri Lanka: defaults LKR / Asia/Colombo, secrets, observability, backups, deployment, seed/data hygiene, acceptance testing against locked rules.

**Completion criteria**

- Production config/secrets/runbooks documented; no committed secrets.
- Critical tenant/money/auth suites green on production-like DB (PostgreSQL).
- Launch checklist signed against business rules and this roadmap; billing only if separately approved.

### Phase I — Malaysia expansion readiness

Prepare for expansion without inventing multi-currency or local tax rules ahead of approved documents.

**Completion criteria**

- Explicit product-owner decisions recorded for currency/tax/locale (new business-rules version if needed).
- No premature multi-currency schema or UX that contradicts V1 defaults.
- Tenant isolation and money rules re-verified under any new locale assumptions.

---

## 4. Phase dependencies

```text
A Baseline/planning
    → B Workspace & access
        → C Catalogue & inventory
            → D Customers & orders ────────┐
                → E Expenses & profit ─────┼→ F Reports
                    (COGS lock gates profit)│
C + D + (proposal rules) ─────────────────→ G AI sales assistant
B…G (as needed for launch scope) ─────────→ H Sri Lanka production
H + locale/currency decisions ────────────→ I Malaysia readiness
```

Notes:

- **D depends on C** for sellable variants and stock semantics; customer master can proceed once B exists (already delivered).
- **Fulfilment issue → stock** depends on the inventory domain (C) and the locked sales lifecycle addendum. Confirmation validates and freezes the order and does not deduct stock. Deduction is atomic at fulfilment issue. Implementation stays pending the Task 32 specification and explicit release. Task 32 remains **Blocked**.
- **E profit** depends on locked COGS method (§32) and durable sales/expense data.
- **F** depends on the domains it reports on; thin “placeholder reports” do not count as complete.
- **G** may deepen in parallel after B + C catalog grounding; **order persistence from AI** depends on D proposal/validation path and must not bypass confirmation locks.
- **Billing** (`SELLORA_BILLING_ARCHITECTURE_V1`, draft) is gated and outside phase feature delivery until approved.

---

## 5. Cross-cutting requirements

### Security and tenant isolation

- Enforce membership and `BusinessContext` on every business-owned operation.
- Platform admin routes use explicit platform capability; never `BusinessContext` for tenant record exposure beyond approved admin directory scope.
- Chat and workspace share the same tenancy model; client-supplied `business_id` is never authorization.
- Policies and services must fail closed on cross-tenant access (403 / validation errors).

### Financial accuracy

- Persist and calculate money as decimal/fixed precision (`DECIMAL(12,2)` / domain `Money` helpers)—never floats as source of truth.
- Ignore client-supplied prices, totals, and currency on writes.
- Preserve historical order line snapshots when catalog prices change.
- Purchase cost and selling price remain distinct fields/concepts.

### Testing requirements (every implementation phase)

| Class | Required coverage |
| --- | --- |
| Tenant isolation | Cross-business list/show/update/deactivate denied or empty |
| Auth boundaries | Guest redirect; inactive membership denied; platform vs tenant |
| Money | Decimal totals, snapshot immutability, rejected client price fields |
| Inventory | Movements audit; catalog cannot silent-write stock; concurrency where relevant (Postgres opt-in) |
| AI boundary | Mocked provider tests; no persistence of unvalidated proposals as sales |

Verified automated suite at the Task 25 baseline (historical; later counts are recorded per task in the backlog): **228 tests, 1 skipped** (Postgres concurrency opt-in), **0 failed** via `composer test:with-sqlite`.

---

## 6. Explicit non-goals (until approved)

- Inventing roles/permission matrices
- Inventing sales/return/cancel/discount/tax/confirmation/handover rules
- Inventing COGS method
- Billing/subscription/AI-credit implementation (draft architecture only)
- React/SPA reintroduction
- Feeder ERP coupling
- Reopening completed UI redesign/standardization unless a real functional blocker appears
- Social-network channel integrations (deferred beyond AI proof unless separately planned)

---

## 7. Status snapshot (historical — as of Task 25)

> **Historical record.** This table is retained as written for the Task 25 baseline (the Phase D row also predates the Task 31 lock). It is **not** the current status. See §7.1 for the current status note.

| Phase | Status |
| --- | --- |
| A Baseline and planning | **Complete** with this document + backlog |
| B Business workspace and access | **Complete** for locked foundation scope |
| C Catalogue and inventory | **Partial** — catalog + stock movements done; suppliers/purchases not implemented |
| D Customers and orders | **Partial** — customers + draft/`proposed` orders done; confirmation/sales lifecycle not implemented; Task 31 decision brief exists (`SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md`) but lifecycle **not locked** (§32) |
| E Expenses and profit | **Not implemented** (placeholders only) |
| F Business reports | **Not implemented** (placeholders only) |
| G AI sales assistant | **Partial** — grounded chat done; proposal/validation/handover stubs |
| H Sri Lanka production | **Not started** |
| I Malaysia readiness | **Not started** |

### 7.1 Current status note (as of Task 31 closure)

Derived from task statuses recorded in `docs/SELLORA_DEVELOPMENT_BACKLOG_V1.md`; the backlog is the source of truth. Phase definitions, scope, and task order are unchanged.

| Phase | Current status (per backlog) |
| --- | --- |
| A Baseline and planning | **Complete** |
| B Business workspace and access | **Complete** for locked foundation scope (B2–B8) |
| C Catalogue and inventory | All components recorded **Complete** — catalog (B9), stock movements (B10), suppliers (Task 26), purchases → inventory receipt (Task 27) |
| D Customers and orders | **Partial** — customers (B11), customer-to-order link (Task 28), draft/`proposed` orders and proposal validation (B12, Task 29) done. Task 31 **Complete**: sales lifecycle principles locked in `SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` (documentation only). Task 32 **Blocked** pending its detailed implementation specification (status names, transition matrix, partial-quantity data model, money allocation algorithm, operational workflows) and explicit release; confirmation/fulfilment/delivery not implemented |
| E Expenses and profit | **Partial** — expenses domain done (Task 30); profit calculations **Blocked** (Tasks 32, 33 → 34) |
| F Business reports | **Not implemented** (Task 35) |
| G AI sales assistant | **Partial** — grounded chat and Task 29 validation done; chat-to-proposal pipeline partial (Task 36); handover **Blocked** (Tasks 37–38) |
| H Sri Lanka production | **Not implemented** (Task 39) |
| I Malaysia readiness | **Not implemented** (Task 40) |

Detailed task evidence: `docs/SELLORA_DEVELOPMENT_BACKLOG_V1.md`.

---

## 8. Versioning

This document is **SELLORA_DEVELOPMENT_ROADMAP_V1**. Material phase-order or principle changes require V1.1+ rather than silent edits. Task-level status lives in the backlog and may update without a roadmap version bump when phase definitions stay the same.

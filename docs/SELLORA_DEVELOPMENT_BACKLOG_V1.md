# SELLORA — DEVELOPMENT BACKLOG V1

**Product:** Sellora by FeederDigital  
**Document status:** Active planning baseline  
**Version:** 1.0  
**Companion:** `docs/SELLORA_DEVELOPMENT_ROADMAP_V1.md`  
**Authority:** `docs/SELLORA_BUSINESS_RULES_V1.md` remains authoritative (Version **1.1**; identifier `SELLORA_BUSINESS_RULES_V1` unchanged). Locked sales lifecycle principles are in `docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md`.

---

## 1. How to use this backlog

- Status values: **Complete** · **Partial** · **Not implemented** · **Blocked**
- A page route or Blade view alone is **not** evidence of completion.
- Do not invent §32 rules; mark **Blocked** and list the missing decision.
- New implementation work continues from **Task 30** onward.
- Task **25** is this planning baseline (documentation only).
- Historical work before Task 25 is inventoried in §2 so it is not re-queued.

**Test baseline at Task 25 authorship:** `composer test:with-sqlite` → 228 tests, 1 skipped, 0 failed.

---

## 2. Completed baseline inventory (do not re-implement)

These capabilities meet their acceptance criteria for the locked foundation scope. Annotated task IDs are cited only where the repository explicitly names them.

### B1 — Architecture and AI Sales Proof foundation

| Field | Value |
| --- | --- |
| Phase | A / G (proof) |
| Status | **Complete** (proof scope) |
| Evidence | Modular domain folders under `app/Domain/*`; `ConversationManager`; `GeminiProvider` / `AIProviderInterface`; prompts under `resources/ai/prompts/`; chat routes in `routes/web.php`; docs `ARCHITECTURE.md`, `PROJECT_OVERVIEW.md`, `docs/chatbot/*` |
| Tests | `tests/Unit/ConversationManagerTest.php`, `GeminiProviderTest.php`, `AIProviderBindingTest.php`, `ProductKnowledgeServiceTest.php`; `tests/Feature/Chat/*` |
| Notes | Order extraction / handover / intent stubs intentionally unused in v0.1 |

### B2 — Business tenancy foundation

| Field | Value |
| --- | --- |
| Phase | B |
| Status | **Complete** |
| Evidence | `Business`, `BusinessMembership`, `BusinessContext`, `BusinessService`, `CreateBusiness`; migrations `2026_09_24_000001`–`000003` |
| Tests | `BusinessFoundationTest`, `BusinessContextTest`, `BusinessMembershipTest`, `BusinessAuthorizationTest`, `BusinessSwitchTest`, `WorkspaceBusinessBoundaryTest` |
| Rules | Aligns with business rules §3 / §31 Phase 1 |

### B3 — Tenant-secure chat + AI catalog isolation

| Field | Value |
| --- | --- |
| Phase | B / G |
| Status | **Complete** (isolation + grounded chat) |
| Evidence | Business-scoped conversations; `ProductKnowledgeService` reads active `BusinessContext`; chat throttle + auth middleware |
| Tests | `ChatTenantIsolationTest`, `ChatMessageApiTest`, `ChatBrowserSessionTest` |
| Rules | Business rules §17–§19, §31 Phase 2 |

### B4 — Session authentication (Task 14A)

| Field | Value |
| --- | --- |
| Phase | B |
| Status | **Complete** |
| Evidence | `AuthenticatedSessionController`; `docs/LOCAL_AUTH_SETUP.md`; `DevWorkspaceSeeder` |
| Tests | `AuthenticationTest`, `WorkspaceAuthBoundaryTest` |

### B5 — Platform admin directory (Task 18)

| Field | Value |
| --- | --- |
| Phase | B |
| Status | **Complete** (directory + activate/deactivate) |
| Evidence | `routes/web.php` `admin/*`; `BusinessDirectoryController`; `is_platform_admin` migration |
| Tests | `PlatformAdminAccessBoundaryTest`, `TenantBusinessDirectoryTest` |
| Exclusions | Full platform ops console, billing admin, impersonation |

### B6 — Authenticated business creation (Task 19A)

| Field | Value |
| --- | --- |
| Phase | B |
| Status | **Complete** |
| Evidence | `BusinessController`, `CreateBusiness` action |
| Tests | `BusinessCreationTest` |

### B7 — Business settings name update (Task 20A)

| Field | Value |
| --- | --- |
| Phase | B |
| Status | **Complete** |
| Evidence | `SettingsController` — name mutable; slug/currency/timezone/`is_active` read-only |
| Tests | `BusinessSettingsTest` |

### B8 — Workspace shell, design system, UI standardization (Tasks 23a, 24)

| Field | Value |
| --- | --- |
| Phase | A / B |
| Status | **Complete** |
| Evidence | Blade layouts/components; `resources/css/app.css` tokens; `Navigation` + `config/sellora.php`; locked docs UI/UX + design system 1.1; AD-009/AD-010 |
| Tests | `AccessibilityPrimitivesTest` (23a), `UiStructureStandardizationTest` (24), `MoneyFormatterTest` |
| Exclusions | Do not reopen visual redesign unless a functional blocker is found |

### B9 — Product catalogue foundation

| Field | Value |
| --- | --- |
| Phase | C |
| Status | **Complete** (foundation) |
| Evidence | `ProductCatalogService`, `CategoryService`, product/category controllers + views; soft-deactivate; cost/selling price on variants; business-scoped SKU uniqueness migrations |
| Tests | `CatalogTenantIsolationTest` |
| Exclusions | Locked variant-mandate/SKU policy matrix (§32); purchases/suppliers |

### B10 — Inventory stock-movement foundation

| Field | Value |
| --- | --- |
| Phase | C |
| Status | **Complete** (manual movements) |
| Evidence | `StockMovementService`, `StockMovement` model, inventory HTTP UI; types opening/receipt/issue/adjustment; legacy opening backfill |
| Tests | `StockMovementServiceTest`, `InventoryHttpTest`, `StockConcurrencyPostgresTest` (skipped unless `RUN_POSTGRES_TESTS=1`) |
| Exclusions | Sale-driven stock (Task 32 fulfilment issue; confirmation does not deduct stock); purchase-driven receipts (completed in Task 27) |

### B11 — Customers master data (Task 21B)

| Field | Value |
| --- | --- |
| Phase | D |
| Status | **Complete** |
| Evidence | `Customer` / `CustomerService` / customer routes + views; soft-deactivate |
| Tests | `CustomerTenantIsolationTest` |
| Exclusions | Customer ↔ order FK linkage; conversational customer merge |

### B12 — Draft sales order foundation

| Field | Value |
| --- | --- |
| Phase | D |
| Status | **Complete** (draft only) |
| Evidence | `OrderService::createDraft`; statuses `draft` / `proposed` only; server pricing; snapshots; idempotency; no stock mutation |
| Tests | `OrderFoundationTest` |
| Exclusions | Confirmation, cancellation, returns, discounts, taxes, fulfilment-issue stock deduction (Task 32; confirmation does not deduct stock) |

---

## 3. Forward task sequence

Recommended order (dependencies noted per task):

```text
25  Roadmap & backlog baseline                          [Complete — this doc]
26  Suppliers master data                               [Complete]
27  Purchases → inventory receipt                       [Complete]
28  Attach customers to draft orders                    [Complete]
29  Order proposal validation service                   [Complete]
30  Expenses domain                                     [Complete]
31  Lock decisions gate: sales lifecycle + confirmation [Complete — policy locked, docs only]
32  Confirmed sale and fulfilment issue                 [Blocked — final spec baseline approved; awaiting explicit implementation release]
33  Lock decisions gate: COGS / costing                 [Blocked — PO]
34  Gross & net profit calculations                     [Blocked on 30+32+33]
35  Business reports (sales / stock / expenses / profit)[Not implemented]
36  AI order proposal pipeline (chat → validated draft) [Complete — proposed only]
37  Lock decisions gate: human handover                 [Blocked — PO; inbox foundation exists]
38  Human handover operations                           [Blocked on 37; foundation usable]
39  Production readiness — Sri Lanka                    [Not implemented]
40  Malaysia expansion readiness                        [Not implemented]
```

Tasks 31, 33, and 37 are **decision gates**, not feature builds. Task 31 is **Complete**: the sales lifecycle principles are locked in `SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` (business-principle level only) and reconciled in business rules Version 1.1. That lock is not approval to start Task 32. The Task 32 implementation specification baseline is consolidated at `docs/SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1.md` (**FINAL SPECIFICATION BASELINE APPROVED** for Decisions 1–12 and listed chatbot/catalog requirements). Task 32 implementation stays **Blocked / awaiting explicit implementation release**. Approving the specification baseline is not an implementation release. Tasks that depend on Task 33 or Task 37 stay **Blocked** until those decisions are locked.

---

## 4. Task details

### Task 25 — Development roadmap and backlog baseline

| Field | Value |
| --- | --- |
| Phase | A — Baseline and planning |
| Objective | Publish authoritative roadmap + backlog from master plan and codebase evidence |
| Scope | Documentation only: `SELLORA_DEVELOPMENT_ROADMAP_V1.md`, this file; optional docs index link |
| Dependencies | Existing locked docs; codebase inspection |
| Status | **Complete** |
| Evidence | These documents; test run 228/1 skipped/0 failed |
| Acceptance criteria | Phases, dependencies, security/test requirements, completion criteria recorded; backlog tasks have status/evidence/AC/tests/exclusions; numbering continues after last completed implementation task (24) |
| Required tests | None (docs) |
| Exclusions | Feature implementation, schema changes, business-rule edits, UI redesign |

---

### Task 26 — Suppliers master data

| Field | Value |
| --- | --- |
| Phase | C — Product catalogue and inventory |
| Objective | Business-owned suppliers with soft-deactivate |
| Scope | Domain model/service, migrations, workspace CRUD replacing `/suppliers` placeholder; tenant policies; soft-deactivate when referenced |
| Dependencies | Phase B complete (B2–B7) |
| Status | **Complete** |
| Evidence | `app/Domain/Suppliers/Models/Supplier.php`; `SupplierService`; `SupplierController` + Blade views; `SupplierPolicy`; FormRequests; migration `2026_10_14_000003_create_suppliers_table`; nav `config/sellora.php` → `suppliers.index`; routes under `business.context` |
| Acceptance criteria | Create/list/edit/deactivate scoped to active business; cross-tenant 403; no hard-delete of referenced suppliers; UI uses design-system page patterns; navigation remains centralized |
| Required tests | `tests/Feature/Suppliers/SupplierTenantIsolationTest.php` (create/validation/list/edit/deactivate, cross-tenant 403, guest redirect, no-context/inactive membership, forged `business_id`, platform-admin denied, FK integrity); `WorkspaceAuthBoundaryTest` suppliers coverage |
| Test results | Focused: 29 tests / 199 assertions OK. Full suite: `php -d extension=pdo_sqlite -d extension=sqlite3 vendor/phpunit/phpunit/phpunit` → **241 tests, 1216 assertions, 1 skipped, 0 failed** |
| Exclusions | Purchase documents; shared global supplier directory; inventing roles; credit terms / ratings / AP workflows |

---

### Task 27 — Purchases and inventory receipt

| Field | Value |
| --- | --- |
| Phase | C — Product catalogue and inventory |
| Objective | Record business purchases that receive stock only through inventory domain |
| Scope | Minimal purchase header/lines (supplier optional association, quantity, purchase cost); on approved receive path call `StockMovementService::receive`; replace purchases placeholders |
| Dependencies | Task 26 (supplier association); B10 inventory service |
| Status | **Complete** |
| Evidence | `app/Domain/Purchases/` (`Purchase`, `PurchaseItem`, `PurchaseStatus`, `PurchaseService`); `PurchaseController` + Blade views; `PurchasePolicy`; `StorePurchaseRequest`; migration `2026_10_14_000004_create_purchases_tables`; routes under `business.context` (`purchases.*`); receive uses `StockMovementService::receive` with reference `purchase:{id}:item:{item_id}` |
| Acceptance criteria | Purchases business-scoped; costs use fixed-precision decimals; stock increases only via inventory movements with audit reference to purchase; catalog/controllers cannot write `stock_quantity` directly; historical purchase costs retained |
| Required tests | `tests/Feature/Purchases/PurchaseInventoryReceiptTest.php` (create/view, optional supplier, cross-business supplier/variant, invalid qty/money, receive stock + ledger, HTTP receive, idempotent re-receive, rollback on failure, tenant isolation, forged `business_id`, platform-admin denied, guest/no-context/inactive membership, orders unchanged, schema, supplier FK, money precision); `WorkspaceAuthBoundaryTest` purchases coverage |
| Test results | Focused purchases + workspace auth: 23 tests / 181 assertions OK. Related inventory/suppliers/catalog/orders/purchases: 74 tests, 1 skipped (`StockConcurrencyPostgresTest` without `RUN_POSTGRES_TESTS=1`), 0 failed. Full suite: `php -d extension=pdo_sqlite -d extension=sqlite3 vendor/phpunit/phpunit/phpunit` → **258 tests, 1330 assertions, 1 skipped, 0 failed** |
| Exclusions | Inventing a full purchase approval matrix or roles; sale confirmation; COGS method claims beyond storing purchase cost; purchase payments / AP; cancel/edit of received purchases |

---

### Task 28 — Attach customers to draft orders

| Field | Value |
| --- | --- |
| Phase | D — Customers and orders |
| Objective | Link draft orders to authoritative customer records while preserving snapshot fields as needed |
| Scope | Optional `customer_id` (business-scoped FK); resolve/display from `Customer` domain; keep denormalized name/phone snapshots for history; UI select on create/show |
| Dependencies | B11 customers; B12 draft orders |
| Status | **Complete** |
| Evidence | Migration `2026_10_14_000005_add_customer_id_to_orders_table`; `Order::$customer_id` + `customer()`; `OrderService::activeCustomersForBusiness` / `resolveOptionalCustomer` (active + BusinessContext ownership; snapshots name/phone from Customer when linked); `StoreOrderRequest` `customer_id`; create/index/show Blade; walk-in free-text without `customer_id` preserved |
| Acceptance criteria | Cannot attach another business’s customer; deactivated customers cannot be newly selected (active-only select + domain reject; no new roles); order history remains readable if customer later renamed/deactivated (denormalized snapshots) |
| Required tests | `tests/Feature/Orders/OrderCustomerLinkTest.php` (eligible link + views, missing customer/walk-in, cross-business + inactive, snapshot after rename/deactivate, forged `business_id`, schema); existing `OrderFoundationTest` / `CustomerTenantIsolationTest` / `WorkspaceAuthBoundaryTest` |
| Test results | Focused orders + customers + workspace auth: 32 tests / 251 assertions OK. Full suite: `php -d extension=pdo_sqlite -d extension=sqlite3 vendor/phpunit/phpunit/phpunit` → **264 tests, 1391 assertions, 1 skipped, 0 failed** |
| Exclusions | Confirmation lifecycle; draft order edit routes (not present); AI auto-create customer without validation rules |

---

### Task 29 — Order proposal validation service

| Field | Value |
| --- | --- |
| Phase | D / G |
| Objective | Implement domain validation for structured order proposals (AI or future channels) without creating confirmed sales |
| Scope | Flesh out `OrderProposalValidator` (+ extraction DTO boundaries as needed); validate variants, quantities, business ownership, sellability; may create/update `proposed` draft via `OrderService` only after validation |
| Dependencies | B12 draft orders; catalog/inventory read models |
| Status | **Complete** |
| Evidence | `OrderProposalValidator` + `OrderLineResolver` + `OrderProposalValidationResult`; `OrderExtractionService::fromStructuredPayload`; `OrderService::createProposed` / `persistValidatedProposed` (status `proposed` only); shared catalog pricing with drafts; chat still does not persist orders (Task 36) |
| Acceptance criteria | Invalid proposals never persist sales; validated path cannot set confirmed-sale status; prices from server catalog; cross-business variants rejected |
| Required tests | `tests/Feature/Orders/OrderProposalValidationTest.php`; existing `OrderFoundationTest` / `OrderCustomerLinkTest` remain green |
| Exclusions | Order confirmation and fulfilment-issue stock deduction (principles locked in Task 31; implementation remains Task 32); inventory mutation; discounts/taxes; chat→proposal wiring (Task 36) |
| Test run | Full suite after Task 29: 273 tests, 1 skipped, 0 failed |

---

### Task 30 — Expenses domain

| Field | Value |
| --- | --- |
| Phase | E — Expenses and profit |
| Objective | Business-owned expense recording with fixed-precision money |
| Scope | Expense model/service, migrations, workspace UI replacing `/expenses` placeholder |
| Dependencies | Phase B |
| Status | **Complete** |
| Evidence | `app/Domain/Expenses/` (`Expense`, `ExpenseService`); `ExpenseController` + Blade views; `ExpensePolicy`; FormRequests; migration `2026_10_14_000006_create_expenses_table`; routes under `business.context` (`expenses.*`); nav `config/sellora.php` → `expenses.index`. Fields: `description`, `amount` DECIMAL(12,2), `currency` (business), `occurred_on`, `is_active`, optional `created_by_user_id`. Lifecycle: create/list/edit/deactivate (no hard-delete). |
| Acceptance criteria | CRUD (or create/list/deactivate) business-scoped; decimal amounts; timezone-aware dates use business timezone display defaults; tenant isolation |
| Required tests | `tests/Feature/Expenses/ExpenseTenantIsolationTest.php` (create/list/edit/deactivate, required fields, positive decimal amount, list isolation, forged `business_id`/currency, guest/no-context/inactive membership, platform-admin denied, FK integrity, business-timezone date default); `WorkspaceAuthBoundaryTest` expenses coverage |
| Test results | Focused expenses + workspace auth: 21 tests / 172 assertions OK. Full suite: `php -d extension=pdo_sqlite -d extension=sqlite3 vendor/phpunit/phpunit/phpunit` → **288 tests, 1542 assertions, 1 skipped, 0 failed** |
| Exclusions | Profit/COGS engine (Task 34); expense categories (not locked in §13 — product categories §5.2 are not reused); tax categories; inventing approval/reimbursement/payment roles |

---

### Task 31 — Decision gate: sales lifecycle and order confirmation

| Field | Value |
| --- | --- |
| Phase | D |
| Objective | Product-owner lock for sales statuses, confirmation, cancellation, returns (as needed for MVP) |
| Scope | Business-rules revision (V1.1+) or explicit locked addendum — **documentation/decision only** |
| Dependencies | None (blocks 32+) |
| Status | **Complete** — business-policy lock and documentation (locked at business-principle level; documentation only) |
| Evidence | `docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` (locked addendum, decisions LD-1 – LD-17); `docs/SELLORA_BUSINESS_RULES_V1.md` §11.1 reference. Repository state at lock time (unchanged by this task): `OrderStatus` = `draft`/`proposed` only; `OrderService` create-only (no confirm/cancel/return); routes `orders.index|create|store|show`; `OrderPolicy` view/create only; no sale→stock path; `/sales` placeholder; inventory `issue()` exists but is not order-linked. A later documentation correction (business rules Version 1.1) aligned §21 and §32 to this lock. That correction is outside Task 31’s completion scope and does not release Task 32. |
| Acceptance criteria | Written **locked** addendum recording the approved policy, scope, exclusions, and lock status; the unresolved implementation details are explicitly identified as requiring the Task 32 specification — **met** |
| Required tests | None — documentation only; no runtime change and no tests run for this closure |
| Exclusions | Implementation of confirmation, fulfilment, delivery, or COD; application code, migrations, routes, views, config, dependencies; post-delivery returns/refunds; COGS and revenue recognition; cash-custody accounting; new roles; a general-purpose audit subsystem; silent edits to `SELLORA_BUSINESS_RULES_V1` beyond the §11.1 reference |

**Locked at business-principle level (see addendum §3):** order drafted/proposed before confirmation; only an authorized authenticated business member confirms (AI and customers cannot); confirmation validates, freezes commercial terms/customer snapshots, records `confirmed_at` / `confirmed_by_user_id`, and neither deducts stock nor collects payment; order/fulfilment/delivery/payment states stay distinct; partial fulfilment by line and quantity; stock deducted atomically at pick/issue to a fulfilment batch; COD per successful delivery; failed delivery does not auto-restore stock; post-delivery returns/refunds excluded from Task 32; revenue recognition and COGS deferred.

**Not locked — Task 32 implementation specification required (addendum §5):** persisted status names · transition matrix · partial-quantity data model · money allocation algorithm (discount/charge allocation, precision, rounding, residual reconciliation) · operational workflows.

---

### Task 32 — Confirmed sale and fulfilment issue

| Field | Value |
| --- | --- |
| Phase | D |
| Objective | Confirm draft/proposed orders by validating and freezing them, and deduct stock separately, atomically at fulfilment issue, via the inventory domain |
| Scope | Domain confirmation and fulfilment per the locked Task 31 principles. Confirmation validates and freezes the order and does not deduct stock. Stock deduction is an inventory-domain issue at fulfilment, not an effect of confirmation. Preserve snapshots. Replace hollow `/sales` IA appropriately |
| Dependencies | Task 31 lock; B10; B12; Task 28 recommended |
| Status | **Partial / locally implemented (Phases A–F)** — explicitly released for local coding 2026-12-02; **not production-released**. Completion report: `docs/SELLORA_E2E_SAAS_COMPLETION_REPORT_V1.md` |
| Evidence | Spec: `docs/SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1.md`. Runtime: confirm, fulfilment+stock issue, payments/COD/bank review, delivery fee snapshots, chatbot commercial extras, Sales view, dashboard KPIs, staff inbox + lifecycle events (outbound disabled). Tests: 727 pass / 11 skipped (SQLite). Locked principles in `SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` (LD-2 / LD-6) |
| Acceptance criteria | Confirmation validates and freezes the order, does not deduct stock, and does not collect payment; stock deduction is atomic at fulfilment issue and only in the inventory domain; no AI or customer confirmation path; money/history intact |
| Required tests | Confirmation happy path (no stock deduction at confirmation); fulfilment-issue stock deduction per the lock; isolation; idempotency; no double-issue |
| Exclusions | Inventing statuses; discounts/taxes unless locked; post-delivery customer returns/refunds (LD-16); formal revenue recognition and COGS (LD-17) |

---

### Task 33 — Decision gate: inventory costing / COGS

| Field | Value |
| --- | --- |
| Phase | E |
| Objective | Lock COGS/costing method |
| Scope | Business-rules revision — decision only |
| Dependencies | None (blocks 34) |
| Status | **Blocked** |
| Evidence | Business rules §32 Inventory costing; §14 profit model |
| Acceptance criteria | Explicit costing method and valuation rules locked |
| Required tests | N/A |
| Exclusions | Implementing profit formulas before lock |

---

### Task 34 — Gross and net profit calculations

| Field | Value |
| --- | --- |
| Phase | E |
| Objective | Domain services for revenue − COGS = gross; gross − expenses = net |
| Scope | Read models/services using locked costing + confirmed sales + expenses |
| Dependencies | Tasks 30, 32, 33 |
| Status | **Blocked** |
| Evidence | No profit domain; reports placeholder |
| Acceptance criteria | Fixed-precision; business-scoped; no float source of truth; UI displays only server-calculated values |
| Required tests | Fixture-based profit math; isolation |
| Exclusions | Inventing costing; tax engines |

---

### Task 35 — Business reports

| Field | Value |
| --- | --- |
| Phase | F — Business reports |
| Objective | Operator reports for sales, stock, expenses, and profit (as data allows) |
| Scope | Replace `/reports` placeholder with server-aggregated, tenant-scoped reports |
| Dependencies | Meaningful data from C/D/E; profit sections depend on 34 |
| Status | **Not implemented** |
| Evidence | Placeholder route `reports` |
| Acceptance criteria | All queries business-scoped; empty states; design-system patterns; no client-side financial authority |
| Required tests | Isolation; aggregate correctness against fixtures |
| Exclusions | Inventing tax/discount report columns; external BI |

---

### Task 36 — AI order proposal pipeline

| Field | Value |
| --- | --- |
| Phase | G — AI sales assistant |
| Objective | Chat turn can produce a structured proposal that passes Task 29 validation and may create a `proposed` order—never a confirmed sale |
| Scope | Wire extraction → validator → optional `OrderService` proposed draft; keep Gemini mocked in CI; prompts versioned |
| Dependencies | Task 29; B3 chat; catalog grounding |
| Status | **Complete** (proposed-only; no confirmation) |
| Evidence | `ChatOrderProposalPipeline` after successful assistant reply; `resources/ai/prompts/extraction/order_extraction_v1.md`; `CreateProposedOrderAction`; idempotency `chat_proposal:{conversation_id}:{customer_message_id}`; stock unchanged; `tests/Feature/Chatbot/ChatOrderProposalPipelineTest.php` |
| Acceptance criteria | Proposal path respects AI boundaries (§20–§22); invalid proposals do not persist; confirmed sale impossible from AI alone |
| Required tests | Feature tests with mocked provider returning proposal payloads; isolation; rejection cases |
| Exclusions | Inventing confirmation/handover; billing/credits; Task 32 workflows |

---

### Task 37 — Decision gate: human handover

| Field | Value |
| --- | --- |
| Phase | G |
| Objective | Lock handover conditions and permissions |
| Scope | Business-rules revision — decision only |
| Dependencies | None (blocks fuller Task 38 product lock) |
| Status | **Blocked** |
| Evidence | Business rules §32 Human handover; foundation already usable via `HumanHandoverService` + inbox UI; `docs/chatbot/HUMAN_HANDOVER.md`; fuller policy (notifications, role matrix, external delivery) still gated |
| Acceptance criteria | Locked triggers, permissions, and operator visibility rules |
| Required tests | N/A |
| Exclusions | Inventing remaining policy before lock |

---

### Task 38 — Human handover operations

| Field | Value |
| --- | --- |
| Phase | G |
| Objective | Implement handover per Task 37 lock |
| Scope | Full product lock on top of existing foundation (`HumanHandoverService`, inbox, AI suppression, notes, events) |
| Dependencies | Task 37 |
| Status | **Blocked** (foundation Complete; product-lock work gated) |
| Evidence | `HumanHandoverService` + `/conversations` inbox; ConversationInboxHandoverTest; remaining notifications/external delivery/role splits await Task 37 |
| Acceptance criteria | Matches locked rules; tenant isolation; AI cannot escalate another business’s conversation |
| Required tests | Isolation; trigger cases from lock |
| Exclusions | Inventing staff roles; external contact-center integrations unless approved |

---

### Task 39 — Production readiness (Sri Lanka launch)

| Field | Value |
| --- | --- |
| Phase | H |
| Objective | Harden for Sri Lanka production launch |
| Scope | Secrets/runbooks, PostgreSQL production verification, backups, queue/worker ops, seed hygiene, launch checklist against locked rules; default LKR / Asia/Colombo |
| Dependencies | Launch-scoped features from B–G agreed by product owner |
| Status | **Not implemented** |
| Evidence | Docker Compose exists; local auth seeder refuses production; no launch runbook in docs index |
| Acceptance criteria | Checklist complete; critical suites green on Postgres; no committed secrets; platform/tenant boundaries verified |
| Required tests | Full suite + Postgres concurrency group in CI or documented release gate |
| Exclusions | Billing go-live unless billing architecture approved; Malaysia-specific rules |

---

### Task 40 — Malaysia expansion readiness

| Field | Value |
| --- | --- |
| Phase | I |
| Objective | Ready product for Malaysia without inventing multi-currency/tax |
| Scope | Decision capture + any approved V1.1+ rule changes; verification plan; no premature currency invention |
| Dependencies | Task 39; explicit PO decisions on currency/tax/locale |
| Status | **Not implemented** |
| Evidence | Business defaults LKR / Asia/Colombo locked in V1; no MYR path |
| Acceptance criteria | Approved rules document version; isolation/money regression plan; no contradictory multi-currency implementation |
| Required tests | Regression suite under approved locale assumptions |
| Exclusions | Silent multi-currency schema; inventing tax |

---

## 5. Intentionally omitted (already complete or out of scope)

| Item | Reason |
| --- | --- |
| Re-build catalog/inventory/customers/draft orders | Acceptance met — see §2 |
| UI redesign / design-system rewrite | Tasks 23a/24 complete; reopen only on blocker |
| Role/permission matrix implementation | §32 unlocked — decision required first |
| Billing/subscriptions/AI credits | Draft `SELLORA_BILLING_ARCHITECTURE_V1` — implementation gated |
| React SPA | Superseded by AD-009 |
| Social network integrations | Deferred beyond current roadmap phases unless PO adds tasks |
| Feeder ERP integration | Forbidden (AD-007) |

---

## 6. Open product-owner approvals

Required before related implementation tasks:

1. **Sales lifecycle** — principles locked in Task 31 (`SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md`). Task 32 specification baseline is consolidated and approved for product behavior in `docs/SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1.md`. Still required: **explicit implementation release** of Task 32 (specification approval alone does not authorize coding). Some architecture naming choices remain `REQUIRES DECISION` inside that spec and do not reopen the approved product decisions.
2. **Returns and cancellation** — failed-delivery return receipt and explicit resolution of remaining quantities are locked at principle level (LD-5, LD-13). Post-delivery customer returns/refunds remain excluded and need a separate specification and approval (LD-16). Automated pre-confirm cancel/replace remains deferred per Task 32 Decision 6.
3. **Order confirmation** — locked in Task 31: only an authorized authenticated business member confirms; AI and customers cannot (LD-1). Product confirmation details are approved in the Task 32 specification baseline; coding still awaits explicit Task 32 release.
4. **COGS / costing method** (Task 33 → 34); COGS and revenue recognition are deferred (LD-17).
5. **Human handover** — conditions and permissions (Task 37 → 38).
6. **Roles / permission matrix** — before any staff-capability splits beyond active membership + platform admin.
7. **Variant mandatory/SKU rules** — before tightening catalog beyond current pragmatic foundation.
8. **Discounts and taxes** — before order totals diverge from subtotal = total.
9. **Billing implementation** — separate approval of draft billing architecture.
10. **Malaysia currency/tax/locale** — before Task 40 build work.
11. **Dashboard KPI scope** — Slice A1 delivers an operational workspace dashboard (AI activity, hybrid billing estimates, draft/proposed orders, period expenses) with honest unavailable states for Task 32 sales, profit/COGS, and low-stock. Progressive confirmed/fulfilment/payment/completed-sales KPIs are specified in Task 32 Decision 11 and remain unavailable until the corresponding released implementation phases ship. Profit stays hidden until COGS is locked.

---

## 7. Versioning

**SELLORA_DEVELOPMENT_BACKLOG_V1** — update task status and evidence in place as work completes. Material renumbering or phase-sequence changes should bump to V1.1+ and note the reason. Do not edit `SELLORA_BUSINESS_RULES_V1` from backlog choreography.

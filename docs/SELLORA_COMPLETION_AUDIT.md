# SELLORA — COMPLETION AUDIT

**Product:** Sellora by FeederDigital  
**Document type:** Codebase completion audit (read-only)  
**Audit date:** 2026-11-19 (updated 2026-11-27 for Control Center, sales engine, and conversation inbox/handover)  
**Business rules authority:** `SELLORA_BUSINESS_RULES_V1` (do not invent competing identifiers)  
**Status source of truth for tasks:** `docs/SELLORA_DEVELOPMENT_BACKLOG_V1.md`  
**Sales lifecycle principles:** `docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` (LD-1 – LD-17; Task 32 remains **Blocked**)

---

## 0. Audit method and boundaries

| Item | Result | Classification |
| --- | --- | --- |
| Application / schema / business-rules changes | None performed | VERIFIED |
| Workspace is a git repository | No (`.git` absent; `git rev-parse` fails) | VERIFIED |
| Full PHPUnit suite | `composer test:with-sqlite` → **309 tests, 1655 assertions, 0 failures, 1 skipped** (re-verified after stock idempotency hardening) | VERIFIED |
| Skipped test | `StockConcurrencyPostgresTest` (requires `RUN_POSTGRES_TESTS=1` + Postgres) | VERIFIED |
| Docker / Compose runtime | Docker CLI not installed on audit machine; Compose files reviewed only | PARTIALLY VERIFIED |
| Live Postgres concurrency / CHECK constraints | Not executed | UNVERIFIED |
| UI click-through / live Gemini | Not executed (suite mocks Gemini) | UNVERIFIED |
| Secrets | `.env` not reproduced in this document; `.env.example` reviewed | VERIFIED |

**Conformance note:** This audit follows `SELLORA_BUSINESS_RULES_V1`. Task 32 is **Blocked** and must not be marked complete or implemented without its specification and explicit release. Confirmation validates/freezes an order and does **not** deduct stock; stock deduction belongs at fulfilment issue.

---

## 1. Actual current architecture

### 1.1 Stack (VERIFIED)

| Layer | Implemented choice | Evidence |
| --- | --- | --- |
| Backend | Laravel `^13.0`, PHP `^8.3` modular monolith | `composer.json` |
| UI | Blade + Alpine.js 3 + Tailwind CSS v4 + Vite 7 | `package.json`, `resources/views/**`, `resources/js/app.js`, AD-009 |
| Database (prod intent) | PostgreSQL | `.env.example`, `docker-compose.yml` |
| Tests DB | SQLite in-memory | `phpunit.xml` |
| Cache / session / queue | Redis (Compose); array drivers in tests | `docker-compose.yml`, `phpunit.xml` |
| AI | Gemini only via `AIProviderInterface` → `GeminiProvider` | `config/ai.php`, `app/Domain/AI/**` |
| Auth | Session (`web` guard); no Sanctum/Passport | `routes/web.php`, `routes/api.php`, `composer.json` |

### 1.2 Domain layout (VERIFIED)

```text
app/
├── Domain/
│   ├── AI/                 Contracts, GeminiProvider, PromptLoader
│   ├── Businesses/         Business, BusinessContext, BusinessService, CreateBusiness
│   ├── Chatbot/            ChatbotSetting, PlatformConnection, Control Center + connection services, IntegrationRegistry
│   ├── Conversations/      Conversation, Message, ConversationManager (+ empty stubs)
│   ├── Customers/          Customer, CustomerService
│   ├── Expenses/           Expense, ExpenseService
│   ├── Inventory/          StockMovement, StockMovementService, stock mutator/guards
│   ├── Orders/             Order, OrderItem, OrderService, proposal validator/extraction
│   ├── Products/           Product, ProductVariant, Category, catalog + knowledge services
│   ├── Purchases/          Purchase, PurchaseItem, PurchaseService
│   ├── Suppliers/          Supplier, SupplierService
│   └── Users/              BusinessMembership
├── Http/{Controllers,Middleware,Requests,Resources}
├── Policies/
├── Models/User.php
└── Support/
```

Controllers are thin; domain services own business logic. Jobs folder is empty (`.gitkeep` only).

### 1.3 Request / tenancy flow (VERIFIED)

```text
Session auth
  → ResolveBusinessContext (header / route / input / session hint)
  → BusinessContext::resolve (active business + active membership required)
  → Policy (resource.business_id === context business)
  → Domain service (business_id filters + ownership asserts)
```

Client/AI-supplied business IDs are hints only — membership is always verified. Platform admin (`users.is_platform_admin` + `EnsurePlatformAdmin`) is a separate boundary and does not resolve tenant context for admin directory actions.

### 1.4 Persistence surface (VERIFIED)

**Migrations present (app):** users/sessions/cache/jobs; products + variants; conversations + messages; orders + items; businesses + memberships; categories; stock_movements (+ legacy backfill); platform admin flag; customers; suppliers; purchases + items; expenses; order customer link / order business extensions; **chatbot_settings + platform_connections**; **business_knowledge**; **conversation inbox/handover columns + conversation_events + message.visibility**; **platform_oauth_states + platform_webhook_events + connection outbound/metadata** (2026-11-27).

**Not present:** fulfilment batches, delivery/COD workflow tables, payments, discounts/taxes, returns, billing/subscriptions (tables), roles/permissions tables, channel webhook processors / OAuth callbacks, API tokens.

### 1.5 HTTP surface (VERIFIED)

| Surface | What exists |
| --- | --- |
| Workspace (session) | Catalog, inventory, orders (index/create/store/show), customers, suppliers, purchases (+ receive), expenses, settings, **conversation inbox** (`/conversations`), AI proof chat (`/conversations/proof`), **Chatbot Control Center** (`/chatbot`), **Business knowledge** (`/chatbot/knowledge`), business create/switch, dashboard |
| Placeholders | `GET /sales`, `GET /reports` → `PlaceholderController` |
| Chat JSON | `POST/GET /api/chat/*` on **web** middleware (auth + `business.context` + `throttle:chat`) |
| Public API | `GET /api/health` only |
| Admin | Platform-admin landing + business directory activate/deactivate |
| Deletes | No DELETE routes; soft-deactivate via `is_active` / `is_available` |

### 1.6 Chatbot architecture as implemented (VERIFIED)

```text
Conversations Blade (Alpine salesProofChat)
  → POST /api/chat/conversations|messages
  → ConversationManager::handleCustomerMessage
  → SalesAssistantService (sales_agent_tenant_v1 + SalesContextService)
  → GeminiProvider::generate()
  → persist assistant Message (+ attribution metadata; no fabricated usage/credits)
```

**Sales engine foundation (VERIFIED):** `BusinessKnowledge` + UI; `SalesContextService`; `SalesAssistantService`; `CreateProposedOrderAction` (no stock deduction).  
**Inbox / handover foundation (VERIFIED):** tenant inbox + show; statuses `ai_handling|needs_human|assigned|resolved`; `HumanHandoverService` with locking; AI reply suppression; internal notes (`visibility=internal`); agent replies marked not delivered externally; `conversation_events` audit log; Control Center counts link to filtered inbox.  
**Not wired into chat turns:** structured extraction → `CreateProposedOrderAction` (Task 36 still Partial).  
**Stubs only:** `IntentDetector`, `ResponseGenerator`.  
**Channel foundation (partial):** Meta WhatsApp OAuth + webhook ingest + **text E2E outbound** (`docs/integrations/META_PLATFORM_INTEGRATION_NOTES_V1.md`); Messenger/Instagram OAuth stubs; media transcription not implemented.

### 1.7 Independence (VERIFIED)

Sellora is standalone. Feeder ERP coupling is forbidden (AD-007). “FeederDigital” appears as product branding and platform-admin copy only — not as an ERP integration.

---

## 2. Feature inventory

Status meanings: **Complete** / **Partial** / **Missing** / **Broken** (plus evidence classification).

### 2.1 Completed (foundation)

| Feature | Status | Classification | Evidence |
| --- | --- | --- | --- |
| Modular monolith + Docker Compose layout | Complete | VERIFIED | `docs/ARCHITECTURE.md`, `docker-compose.yml`, `Dockerfile` |
| Locked docs authorities (rules, UI/UX, design system, roadmap, backlog, lifecycle addendum) | Complete | VERIFIED | `docs/SELLORA_*`, `docs/DECISIONS.md` |
| Session auth + login throttle | Complete | VERIFIED | `AuthenticatedSessionController`, `LoginRequest`, `Auth/AuthenticationTest` |
| BusinessContext + membership isolation | Complete | VERIFIED | `BusinessContext`, `ResolveBusinessContext`, Business/* tests, Workspace/*Boundary* |
| Business create / switch / name settings | Complete | VERIFIED | `BusinessController`, `SwitchBusinessController`, `SettingsController` |
| Platform admin directory activate/deactivate | Complete (minimal) | VERIFIED | `EnsurePlatformAdmin`, Admin controllers + tests |
| Workspace shell + design-system Blade primitives | Complete | VERIFIED | `resources/views/components/**`, Ui/* tests |
| Categories + products + variants (create/update/deactivate) | Complete (foundation) | VERIFIED | `ProductCatalogService`, `CategoryService`, CatalogTenantIsolationTest |
| Inventory ledger (opening/receive/issue/adjust) | Complete (manual) | VERIFIED | `StockMovementService`, StockMovementServiceTest, InventoryHttpTest |
| Stock write guard via Eloquent | Complete | VERIFIED | `ProductVariant` saving hook, `ProductVariantStockMutator` |
| Suppliers master data | Complete | VERIFIED | Task 26, SupplierTenantIsolationTest |
| Purchases → inventory receipt | Complete | VERIFIED | `PurchaseService::receive`, PurchaseInventoryReceiptTest |
| Customers + soft-deactivate | Complete | VERIFIED | CustomerTenantIsolationTest |
| Draft orders (server pricing, snapshots, idempotency) | Complete | VERIFIED | `OrderService::createDraft`, OrderFoundationTest |
| Customer link on draft orders | Complete | VERIFIED | Task 28, OrderCustomerLinkTest |
| Order proposal validation + `createProposed` | Complete (domain) | VERIFIED | Task 29, OrderProposalValidationTest |
| Expenses domain | Complete | VERIFIED | Task 30, ExpenseTenantIsolationTest |
| Grounded staff chat (Gemini mocked in CI) | Complete (proof scope) | VERIFIED | ConversationManager, Chat/* tests, Unit AI tests |
| Tenant Chatbot Control Center foundation | Complete (foundation) | VERIFIED | `/chatbot` UI; `chatbot_settings`; `platform_connections`; IntegrationRegistry; ChatbotControlCenterTest (13); ChatbotControlCenterPostgresTest (opt-in) |
| Tenant business knowledge + sales context engine | Complete (foundation) | VERIFIED | `business_knowledge`; `/chatbot/knowledge`; SalesContextService; SalesAssistantService; CreateProposedOrderAction; BusinessKnowledgeTest; SalesContextAndAssistantTest; BusinessKnowledgePostgresTest (opt-in) |
| Conversation inbox + human handover | Complete (foundation) | VERIFIED | `/conversations` inbox/show; HumanHandoverService; AI suppression; ConversationInboxHandoverTest; ConversationHandoverPostgresTest (opt-in) |
| Official Meta / WhatsApp connection foundation | Complete (foundation) | VERIFIED | OAuth state; encrypted credentials; WhatsApp Cloud provider; webhook verify+signature+durable inbox; async job; MetaPlatformIntegrationTest; notes dated 2026-11-27 |
| WhatsApp Cloud API end-to-end messaging | Complete (foundation) | VERIFIED | Inbound text → AI (when allowed) → outbound Cloud API; delivery statuses; service window/template gate; WhatsAppMessagingTest; agent replies use same dispatcher |
| Sales lifecycle **principles** lock (LD-1 – LD-17) | Complete (docs only) | VERIFIED | Task 31, `SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` |

### 2.2 Partially completed

| Feature | Status | Classification | Evidence |
| --- | --- | --- | --- |
| Phase D — Customers and orders | Partial | VERIFIED | Draft/`proposed` only; Task 32 Blocked; roadmap §7.1 |
| Phase E — Expenses and profit | Partial | VERIFIED | Expenses done; profit Blocked on Tasks 32+33→34 |
| Phase G — AI sales assistant | Partial | VERIFIED | Tenant knowledge + sales context + inbox/handover foundation; Task 36 Partial; Tasks 37–38 product locks still open for fuller handover policy |
| Variant lifecycle | Partial | VERIFIED | Optional initial variant at product create; later edits only; no rich variant UX |
| Business settings | Partial | VERIFIED | Name editable; currency/timezone not editable via UI |
| Chat → validated proposed order | Partial | VERIFIED | Validator/`createProposed` exist; no production caller from chat |
| Postgres stock concurrency | Partial | PARTIALLY VERIFIED | Code uses `lockForUpdate`; Postgres test skipped in default CI |
| Catalog money normalization | Partial / risk | VERIFIED | `ProductCatalogService::normalizeMoney` uses `round((float)…)` |

### 2.3 Missing (by design or not started)

| Feature | Status | Classification | Evidence |
| --- | --- | --- | --- |
| Order confirmation / freeze / `confirmed_at` | Missing — **Task 32 Blocked** | VERIFIED | `OrderStatus` = draft/proposed only; no confirm routes/policy methods |
| Fulfilment batches + atomic issue at pick | Missing — **Task 32 Blocked** | VERIFIED | No migrations/services; `issue()` not order-linked |
| Delivery / COD / failed-delivery workflows | Missing — **Task 32 Blocked** | VERIFIED | No schema or services |
| Order amendment / cancellation / edit draft | Missing | VERIFIED | Create + show only; no update/cancel |
| Sales page (real) | Missing | VERIFIED | PlaceholderController |
| Reports | Missing — Task 35 | VERIFIED | PlaceholderController |
| COGS / profit engine | Missing — Tasks 33–34 Blocked | VERIFIED | Backlog |
| Human handover operations | Partial — foundation implemented; Tasks 37–38 decision gates remain for full product lock | VERIFIED | HumanHandoverService + inbox; notifications/external delivery still absent |
| Messenger/Instagram OAuth + WhatsApp media transcription | Missing / partial | VERIFIED | WhatsApp text E2E present; Messenger/IG OAuth stubbed; media inbound recorded as unsupported/pending |
| Roles / permission matrix | Missing | VERIFIED | `business_memberships.role` stored, unused; Chatbot Control Center follows active-member convention |
| Billing / subscriptions | Missing | PARTIALLY VERIFIED | Draft `SELLORA_BILLING_ARCHITECTURE_V1.md` only; Control Center shows honest “Not available yet” (no fake credits) |
| Token/public REST API for external portals | Missing | VERIFIED | `/api/health` only; chat is session-auth |
| OpenAPI / Scribe API docs | Missing | VERIFIED | Not in `composer.json` |
| Queue jobs / scheduled commands | Partial | VERIFIED | `ProcessPlatformWebhookEvent` present; no scheduler; workers required for async webhook processing |
| Feeder Reseller Portal | Missing | VERIFIED | No code or product spec; see §7 |

### 2.4 Broken / incorrect (in existing code)

| Issue | Severity | Classification | Evidence |
| --- | --- | --- | --- |
| Float money path on catalog prices | High (correctness) | VERIFIED | `ProductCatalogService::normalizeMoney` → `round((float) $value, 2)` |
| Stock idempotency matches key only (ignores variant/type/qty on replay) | Medium (integrity) — **addressed** | VERIFIED (code + tests) | `StockMovementService::assertIdempotentReplayMatches` rejects mismatched variant/type/`quantity_delta`; identical replay unchanged; tenant-scoped key reuse allowed |
| Possible aborted-transaction follow-up after unique violation on Postgres | Medium — **mitigated for stock path** | PARTIALLY VERIFIED | Stock path catches `UniqueConstraintViolationException` **outside** the transaction then re-queries + mismatch-asserts; live Postgres concurrency still UNVERIFIED |
| Cross-tenant 403 (existence leak) vs 404 | Low–Medium | VERIFIED | Unscoped route binding + policy deny |
| Global unique `product_variants.sku` | Medium (tenant isolation) | VERIFIED | Migration `2026_09_13_000001` (product SKU later scoped; variant SKU not) |
| Cascade FKs on business/product delete | Medium if misused | VERIFIED | Migrations; no app delete path found |
| Unused AI badge copy implies customer confirmation | Low | VERIFIED | `ai-transaction-state-badge.blade.php` (unused); conflicts with LD-1 |
| `OrderService` class doc still says stock timing “unlocked §32” | Low (doc drift) | VERIFIED | Comment vs Task 31 principle lock (implementation still blocked) |
| Empty handover/intent/response classes look like features | Low (misleading) | VERIFIED | Stub class files |

No failing automated tests were observed in the default SQLite suite.

---

## 3. Task tracking snapshot

**Latest completed implementation tasks (backlog):** Tasks 25–31 and baseline B1–B12 (Task 31 = documentation/policy lock only).  
**Latest completed numbered task:** Task 31 (Complete).  
**Next blocked critical path:** Task 32 (Blocked — needs implementation specification + explicit release).

| Task | Status | Classification |
| --- | --- | --- |
| 25 Roadmap & backlog | Complete | VERIFIED |
| 26 Suppliers | Complete | VERIFIED |
| 27 Purchases → inventory | Complete | VERIFIED |
| 28 Customer on draft orders | Complete | VERIFIED |
| 29 Order proposal validation | Complete | VERIFIED |
| 30 Expenses | Complete | VERIFIED |
| 31 Sales lifecycle lock | Complete (docs) | VERIFIED |
| **32 Confirmed sale + fulfilment issue** | **Blocked** | VERIFIED |
| 33 COGS decision gate | Blocked | VERIFIED |
| 34 Profit calculations | Blocked | VERIFIED |
| 35 Reports | Not implemented | VERIFIED |
| 36 AI order proposal pipeline | **Partial** | VERIFIED |
| 37 Handover decision gate | Blocked | VERIFIED |
| 38 Handover operations | Blocked | VERIFIED |
| 39 Sri Lanka production readiness | Not implemented | VERIFIED |
| 40 Malaysia readiness | Not implemented | VERIFIED |

**Code check:** No confirmation/fulfilment/delivery/COD implementation was found. Task 32 has not been bypassed. (VERIFIED)

---

## 4. Prioritized task list with dependencies

Priority reflects shortest safe path to a usable ERP + chatbot **without** violating blockers.

| Priority | Work item | Depends on | Notes |
| --- | --- | --- | --- |
| P0 | Author + approve **Task 32 implementation specification**, then explicitly release Task 32 | Task 31 (done) | Required before confirmation/fulfilment code |
| P0 | Fix catalog float money (`Money::of` / BigDecimal) | None | Correctness; unblocks trustworthy pricing |
| P1 | Harden stock idempotency semantics (reject mismatched replay) | None | **Done** — mismatched replay rejected; needed before Task 32 reuse of `issue()` |
| P1 | **Task 36** — wire chat → extraction → validator → `createProposed` only | Task 29 (done) | Does **not** confirm sales; safe while 32 blocked |
| P2 | Decide `/sales` IA (fold into Orders vs real module) | Task 32 spec | Avoid hollow placeholder post-sales |
| P2 | Task 32 implementation (confirm freeze; fulfilment issue deducts stock) | Spec + release; B10; B12 | Confirmation ≠ stock deduction |
| P3 | Task 33 lock → Task 34 profit | 32 + 33 | |
| P3 | Task 35 reports (non-profit sections earlier if desired) | C/D/E data | Profit sections wait on 34 |
| P3 | Task 37 lock → Task 38 handover | None → 37 | |
| P4 | Token REST API + OpenAPI for future Feeder Reseller Portal | Auth product decision; tenancy rules | Not present today |
| P4 | Roles/permission matrix | §32 PO lock | Required before fine-grained confirm auth |
| P5 | Task 39 production readiness | Launch-scoped B–G | Include Postgres CI gate |
| P5 | Channels (WhatsApp etc.) | Product scope | Out of current proof |

---

## 5. Critical correctness, security, and data-integrity risks

| # | Risk | Classification |
| --- | --- | --- |
| 1 | **Float rounding on catalog selling/cost prices** can mis-persist money vs `Money` BigDecimal path used by orders/purchases/expenses | VERIFIED |
| 2 | **Any active member can do everything** (stock adjust, receive purchases, settings) — role column unused | VERIFIED |
| 3 | **Stock idempotency** mismatched replay (variant/type/quantity) — **addressed** via `assertIdempotentReplayMatches`; identical replay still returns prior movement | VERIFIED (code + Feature tests) |
| 4 | **Postgres unique-violation handling** — stock path now re-queries outside the rolled-back transaction; OrderService and live Postgres concurrency gate remain open | PARTIALLY VERIFIED |
| 5 | **Variant SKU global uniqueness** + **403 existence leak** across tenants | VERIFIED |
| 6 | **Cascade deletes** on business→orders/products/customers if anyone hard-deletes at DB/console | VERIFIED |
| 7 | **Eloquent-only stock guard** — query builder / raw SQL bypass possible | PARTIALLY VERIFIED |
| 8 | **No audit trail** for platform-admin activate/deactivate | VERIFIED |
| 9 | **Misleading stubs / unused badge** could cause incorrect “customer confirms” UX later | VERIFIED |
| 10 | **Local `.env` may hold live Gemini key** — rotate if workspace is shared; never commit | PARTIALLY VERIFIED (presence inferred; value not published) |
| 11 | Implementing Task 32 **without** the missing specification would invent status names / transition matrix / money allocation — forbidden | VERIFIED |

---

## 6. Minimum implementation sequence (ERP + chatbot)

Safe sequence that preserves existing functionality and respects Task 32 block:

1. **Stabilize money + inventory primitives**  
   Replace float `normalizeMoney`; ~~tighten idempotency mismatch rejection~~ (**done**); optionally add Postgres CI job for concurrency test.

2. **Complete chatbot proposal path (Task 36)**  
   Structured extraction → `OrderProposalValidator` → `OrderService::createProposed` only. Update prompts so the model may propose (still never confirm). Keep Gemini mocked in CI. No stock mutation.

3. **Product-owner: Task 32 specification + release**  
   Cover §5 of the sales lifecycle addendum (status names, transitions, partial quantities, money allocation, workflows). Do **not** start confirmation/fulfilment code before this.

4. **Implement Task 32 per locked principles**  
   - Confirm: validate + freeze + `confirmed_at` / `confirmed_by_user_id`; **no stock, no payment**.  
   - Fulfilment: pick/issue to batch via `StockMovementService::issue` atomically; re-check stock; idempotent retries.  
   - Keep order / fulfilment / delivery / payment states and money amounts distinct (LD-8 – LD-11).  
   - Replace or fold `/sales` placeholder with documented IA.

5. **Unlock profit/reports/handover as decisions land**  
   Task 33→34; Task 35; Task 37→38.

6. **External API for Feeder Reseller Portal (future)**  
   After tenant ERP workflows are stable, add authenticated machine API (see §7) without coupling to Feeder ERP internals (AD-007).

7. **Production readiness (Task 39)**  
   Secrets/runbooks, Postgres verification, seed hygiene, launch checklist.

**Do not:** mark Task 32 complete; invent roles/COGS/discounts/taxes; connect Feeder ERP; expose Gemini keys to Vite.

---

## 7. API capabilities required for future Feeder Reseller Portal

**Current state:** No Feeder Reseller Portal exists in code or docs. “Reseller” appears only as out-of-scope language in `PROJECT_OVERVIEW.md`. External API surface is `GET /api/health` only. (VERIFIED)

**Constraint:** AD-007 forbids Feeder ERP integration. A future portal should consume **Sellora’s own** tenant-scoped APIs, not Feeder ERP schemas.

Recommended capability set (proposed for a future product lock — **not implemented**):

| Capability | Purpose | Reuse from today |
| --- | --- | --- |
| Machine authentication | API tokens / OAuth for portal clients (not browser session) | New (no Sanctum today) |
| Tenant binding | Resolve business via membership or portal grant; never trust client business id alone | `BusinessContext` pattern |
| Catalog read | List active products/variants/prices/availability | `ProductCatalogService` |
| Stock read | On-hand by variant (not direct `stock_quantity` writes) | Inventory query APIs |
| Customer upsert (limited) | Portal-originated customer records | `CustomerService` |
| Draft / proposed order create | Portal or AI proposals; server-side price resolve | `OrderService` + validator |
| Order read + status | Track draft/proposed/(later confirmed/fulfilment) | Extend after Task 32 |
| Idempotency keys | Safe retries on create/issue | Existing order + stock keys |
| Webhooks (optional) | Order/fulfilment events out to portal | New |
| Deny list | Confirm sale, stock mutate, payment collect, cross-tenant access from portal/AI | Policies + domain |

Until Task 32 is specified, portal APIs must not invent confirmation/fulfilment contracts.

---

## 8. Verification commands per stage

### 8.1 Baseline (this audit machine)

```bash
composer test:with-sqlite
```

**Result (2026-11-19):** 288 tests, 1542 assertions, 0 failures, 1 skipped.  
**Re-verified (2026-11-27, after inbox/handover foundation):** 343 tests, 1858 assertions, 0 failures, 4 skipped (Postgres opt-in gates).  
**Inbox/handover targeted:** ConversationInboxHandoverTest + chat/control-center suite → OK (57 tests, 322 assertions).  
**PostgreSQL (opt-in, isolated):**  
- `ChatbotControlCenterPostgresTest` → OK  
- `BusinessKnowledgePostgresTest` → OK  
- `ConversationHandoverPostgresTest` → OK (assignment/resume transitions on `sellora_testing`; **no multi-worker concurrency stress run in this pass**)  
**Note:** Plain `php artisan test` / `composer test` fails here unless SQLite extensions are enabled (`pdo_sqlite`, `sqlite3` not loaded by default in local `php -m`).

### 8.2 After money / inventory hardening

```bash
composer test:with-sqlite -- --filter=Catalog
composer test:with-sqlite -- --filter=Inventory
composer test:with-sqlite -- --filter=Orders
composer test:with-sqlite -- --filter=Purchases
# When Docker/Postgres available:
# set RUN_POSTGRES_TESTS=1 and run StockConcurrencyPostgresTest against Compose Postgres
```

### 8.3 After Task 36 (chat → proposed)

```bash
composer test:with-sqlite -- --filter=Chat
composer test:with-sqlite -- --filter=OrderProposal
composer test:with-sqlite
# Manual (requires GEMINI_API_KEY locally; do not commit):
# follow docs/chatbot/MANUAL_GEMINI_TEST.md
```

### 8.4 After Task 32 release + implementation

```bash
composer test:with-sqlite -- --filter=Order
composer test:with-sqlite -- --filter=Inventory
composer test:with-sqlite
# Assert: confirmation does not change stock_quantity / movement counts
# Assert: fulfilment issue changes stock via StockMovementService only
# Postgres concurrency + CHECK constraints in CI
```

### 8.5 Frontend / assets

```bash
npm run build
```

No JS test/lint scripts exist in `package.json`. (VERIFIED)

### 8.6 Could not run (and why)

| Check | Why |
| --- | --- |
| Docker Compose up / migrate on Postgres | Docker not installed on audit host |
| `RUN_POSTGRES_TESTS=1` concurrency suite | Requires Postgres instance |
| Live Gemini chat | Intentionally not exercised; secrets not used in audit |
| Git history / blame | Not a git repository |

---

## 9. Proposed small, independently testable implementation prompts

Use one prompt per PR-sized change. Each should run the listed verification before merge.

### Prompt A — Catalog money: remove floats
> In `ProductCatalogService::normalizeMoney`, replace `(float)`/`round` with `App\Domain\Orders\Support\Money` (or shared money helper). Add/extend catalog tests for half-cent and string decimal inputs. Do not change order/purchase money paths except to share the helper. Run `composer test:with-sqlite -- --filter=Catalog` and full suite.

### Prompt B — Stock idempotency mismatch rejection — **DONE**
> Change `StockMovementService` so replaying an idempotency key with a different variant, type, or quantity fails loudly instead of returning the prior movement. Add Feature tests. Do not implement fulfilment. Run Inventory + Purchases filters.

### Prompt C — Postgres idempotency / concurrency gate — **partial (stock path)**
> Fix unique-violation handling so Postgres aborted transactions cannot leave follow-up queries failing. Enable documented `RUN_POSTGRES_TESTS=1` path in Compose. No Task 32 features.  
> **Stock progress:** `StockMovementService` unique-violation catch is outside the transaction. Remaining: OrderService parity + actually run `StockConcurrencyPostgresTest` under Postgres.

### Prompt D — Task 36 extraction wiring (proposed only)
> Wire chat turn → structured extraction (versioned prompt) → `OrderExtractionService` → `OrderProposalValidator` → `OrderService::createProposed`. Reject any path that sets confirmed status or calls inventory. Mock Gemini in Feature tests. Update sales prompt so proposal is allowed but confirmation is forbidden. Run Chat + OrderProposal + full suite.

### Prompt E — Task 32 specification document (PO + eng)
> Author `docs/SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1.md` covering addendum §5 (status names, transition matrix, partial quantities, money allocation, workflows). Do not write application code. Explicitly restate: confirmation does not deduct stock; issue does. Keep Task 32 **Blocked** until release note.

### Prompt F — Task 32 confirmation only (after release)
> Implement confirm/freeze per spec: validate stock availability, freeze commercial terms + snapshots, record confirmer + timestamp, **no** `StockMovementService` calls. AI/customer cannot confirm. Tests prove stock unchanged. Routes/policies as specified.

### Prompt G — Task 32 fulfilment issue (after F)
> Implement fulfilment batch pick/issue: atomic `StockMovementService::issue` with order reference + idempotency; partial line quantities per data model; no over-fulfilment; no negative stock. Tests for partial issue and retry.

### Prompt H — Replace `/sales` placeholder
> Per IA decision in Task 32 spec: either fold Sales into Orders navigation or implement real Sales views over confirmed/fulfilment state. Design-system compliant. No new business rules.

### Prompt I — Feeder Reseller Portal API spike (design-only or read-only MVP)
> Propose OpenAPI for catalog/stock/order-read + draft create with token auth and BusinessContext. Implement only read endpoints if approved; no Feeder ERP coupling; no confirmation. Document in `docs/` without inventing Task 32 statuses.

### Prompt J — Production readiness checklist (Task 39 slice)
> Add launch runbook: secrets hygiene, seed separation, Postgres test gate, backup/queue notes. No feature invention.

---

## 10. Phase completeness (roadmap §7.1 cross-check)

| Phase | Backlog status | Audit agreement | Classification |
| --- | --- | --- | --- |
| A Baseline | Complete | Agree | VERIFIED |
| B Workspace/access | Complete (foundation) | Agree | VERIFIED |
| C Catalogue/inventory | Complete (suppliers/purchases included) | Agree | VERIFIED |
| D Customers/orders | Partial; Task 32 Blocked | Agree; no premature confirmation code | VERIFIED |
| E Expenses/profit | Partial (expenses only) | Agree | VERIFIED |
| F Reports | Not implemented | Agree | VERIFIED |
| G AI assistant | Partial (36 Partial; 37–38 Blocked) | Agree | VERIFIED |
| H Sri Lanka prod | Not implemented | Agree | VERIFIED |
| I Malaysia | Not implemented | Agree | VERIFIED |

---

## 11. Concise project-state summary

Sellora is a **working tenant-secure Laravel ERP foundation** with catalog, inventory, suppliers/purchases, customers, draft/`proposed` orders, expenses, platform admin, a **Gemini sales assistant** grounded by tenant knowledge, a **Chatbot Control Center**, a **conversation inbox with AI↔human handover**, and **WhatsApp Cloud API text messaging** (OAuth + durable webhook ingest + outbound delivery statuses). Full suite **361** tests green on Postgres (`sellora_testing`, excluding `@group postgres`); opt-in `@group postgres` **4/4** green. Default CI still targets SQLite when `pdo_sqlite` is available.

It is **not** a complete ERP or complete omnichannel chatbot: Task 32 confirmation/fulfilment/delivery/COD remains blocked; proposed orders are not auto-created from chat (Task 36 Partial); Messenger/Instagram OAuth and media transcription remain absent; roles matrix, billing tables, and Feeder Reseller Portal API remain absent.

**Highest-priority next implementation task (code):** **catalog float-money fix** (Prompt A / P0) for trustworthy pricing, then **Task 36 — finish the AI order proposal pipeline** (chat → validated `proposed` order only).

**Highest-priority next product task (blocks ERP sales completion):** **Author and release the Task 32 implementation specification** — do not implement confirmation or fulfilment until that exists.

This audit does **not** claim the project is complete.

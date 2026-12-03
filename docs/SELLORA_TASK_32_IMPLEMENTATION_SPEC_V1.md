# SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1

**Status:** **FINAL SPECIFICATION BASELINE APPROVED** for product behavior · **Implementation RELEASED for local development** (2026-12-02 product-owner instruction) · **Not a production deploy authorization**  
**Authority:** `docs/SELLORA_BUSINESS_RULES_V1.md` (Version 1.1) · `docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` (LD-1 – LD-17)  
**Purpose:** Consolidate approved Task 32 product decisions and additional chatbot/catalog requirements into an implementation-ready specification.  
**Scope of this document:** Product/behavior specification. Local implementation against this document is authorized; production deploy, live APIs, VPS changes, and commits remain separately controlled.  
**Release gate:** Local implementation **released**. Production migration/deploy and live outbound notifications still require separate authorization.

**Related audits (not substitutes for this spec):**  
`docs/SELLORA_TASK_32_LD1_BLOCKER_RESOLUTION_AUDIT_V1.md` · `docs/AI_SALES_ORDER_E2E_COMPLETION_REPORT_V1.md` · `docs/SELLORA_TENANT_WORKSPACE_DASHBOARD_V1.md` · `docs/chatbot/ORDER_EXTRACTION.md` · `docs/chatbot/HUMAN_HANDOVER.md`

**Audit date for verified baseline:** 2026-12-02 (read-only inspection of domain services, migrations, policies, and Phase 4B order-idempotency behavior).

---

## 0. How to read marks

| Mark | Meaning |
| --- | --- |
| `LOCKED` | Already approved in LD-1 – LD-17 and/or `SELLORA_BUSINESS_RULES_V1`. Must not be reinterpreted. |
| `APPROVED` | Product decision approved for this specification baseline (Decisions 1–12). Implementation still awaits explicit release. |
| `APPROVED FOR SPECIFICATION` | Additional chatbot/catalog requirement approved to be specified here. Implementation still awaits explicit release. |
| `VERIFIED` | Observed current repository behavior (code / schema / tests / docs). Not a new rule. |
| `PROPOSED` | Architecture/schema recommendation derived from audit. Compatible with approved product behavior; exact table/column names may still be refined at implementation-release time without changing approved product behavior. |
| `REQUIRES DECISION` | Remaining architectural choice that does **not** reopen approved product decisions, but must be fixed before or during the first released implementation slice that depends on it. |

---

## 1. Decision register

### 1.1 Product decisions (APPROVED)

| ID | Topic | Status |
| --- | --- | --- |
| Decision 1 | Confirmation status `confirmed`; tenant delivery-charge configuration; snapshot applied charge; confirmation does not reserve/deduct stock; stock issue remains fulfilment | `APPROVED` |
| Decision 2 | Staff may confirm `draft` and `proposed`; chatbot/customer confirmation ≠ ERP confirmation; preserve proposal validation + create idempotency | `APPROVED` |
| Decision 3 | Idempotent confirmation; safe transactions, rechecks, concurrency, conflict handling; no duplicate side effects | `APPROVED` |
| Decision 4 | Reject confirmation on insufficient stock; clear staff issue; idempotent staff handover; no customer stock promises the system cannot verify | `APPROVED` |
| Decision 5 | Preserve order-line price snapshots; confirmation must not silently reprice; validate negotiated/variant prices against minimum selling price | `APPROVED` |
| Decision 6 | Defer automated pre-confirm cancellation/replacement; route change/cancel requests to staff review; preserve Phase 4B safe reuse | `APPROVED` |
| Decision 7 | Partial fulfilment with cumulative qty caps; transactional stock issue; idempotent fulfilment retries; no stock reservation at confirmation | `APPROVED` |
| Decision 8 | Configurable delivery charge; snapshot at order/proposal create; grand total = item subtotal + snapshotted delivery charge (no unapproved tax/discount); historical immutability | `APPROVED` |
| Decision 9 | Separate order and payment lifecycles; COD unpaid until staff collection; bank transfer unpaid until staff evidence review; no auto-trust of uploads/chat claims | `APPROVED` |
| Decision 10 | Orders = main lifecycle workspace; Sales = completed/fulfilled sales view; confirmation alone ≠ completed sale | `APPROVED` |
| Decision 11 | Progressive dashboard KPIs only when lifecycle data is reliable; hide unsupported metrics; no profit until COGS locked | `APPROVED` |
| Decision 12 | Notification/handover domain events + staff inbox; outbound WhatsApp/email **disabled** initially; inbox persistence must not depend on external send success | `APPROVED` |

### 1.2 Additional chatbot / catalog requirements (APPROVED FOR SPECIFICATION)

| ID | Topic | Status |
| --- | --- | --- |
| REQ-VAR | Product variations (reuse existing variant model) | `APPROVED FOR SPECIFICATION` |
| REQ-COD | COD chatbot proposals → `proposed` → staff ERP confirm; keep collection distinct | `APPROVED FOR SPECIFICATION` |
| REQ-PEND | Orders workspace surfaces chatbot pending/proposed orders with full commercial context | `APPROVED FOR SPECIFICATION` |
| REQ-DELIV-Q | Chatbot delivery-fee answers + persisted-snapshot order summaries | `APPROVED FOR SPECIFICATION` |
| REQ-BANK | Tenant bank-transfer details configuration + safe chatbot sharing | `APPROVED FOR SPECIFICATION` |
| REQ-NEG | Chatbot price negotiation with server-enforced minimum selling price + order-line snapshots | `APPROVED FOR SPECIFICATION` |

### 1.3 Explicitly not authorized by this document

- Application implementation of any phase.
- Live outbound notifications (WhatsApp/email/SMS) for order/payment/handover events.
- Automated pre-confirm cancel/replace/supersede.
- Stock reservation at confirmation.
- Discounts, taxes, refunds, post-delivery returns, COGS/profit, roles matrix.
- Automated payment-proof verification trusting customer uploads or chatbot statements.

---

## 2. Conformance preamble

**SELLORA_BUSINESS_RULES_V1 is authoritative.** This specification does not invent, modify, or weaken locked rules. Where LD-1 – LD-17 lock principles only, this document records the approved implementation defaults.

| §32 / addendum topic | Spec position |
| --- | --- |
| Sales lifecycle principles LD-1 – LD-17 | Follow as `LOCKED` |
| Persisted status names, transition matrices, partial-quantity model, delivery-fee snapshot math, operational workflows | Decisions 1–12 `APPROVED` below |
| Roles / permission matrix | Unlocked — Task 32 must not invent owner/cashier/manager splits; “authorized” = active membership + `BusinessContext` |
| Discounts / taxes | Unlocked — **do not** invent components beyond approved delivery-charge snapshot |
| COGS / revenue recognition | Deferred (LD-17 / Task 33) |
| Post-delivery customer returns/refunds | Excluded (LD-16) |
| Human handover notification matrix (Task 37) | Conversation handover foundation may be reused; full role/channel matrix still unlocked — outbound lifecycle notifications remain disabled |

---

## 3. Verified baseline (do not invent)

### 3.1 Orders — `VERIFIED`

| Item | Verified behavior |
| --- | --- |
| Statuses | `OrderStatus` allows only `draft` and `proposed`. Domain rejects any other create status. |
| Staff draft | `POST /orders` → `OrderController::store` → `OrderService::createDraft` → `status=draft`. |
| Chat / AI proposal | `ChatOrderProposalPipeline` → `CreateProposedOrderAction` → `OrderService::createProposed` → `status=proposed` after customer chat gate + catalog validation. |
| Confirm / cancel / fulfil | **None.** No `confirm()`, no `confirmed_at` / `confirmed_by_user_id`, no fulfilment or delivery tables. |
| Policy | `OrderPolicy`: `viewAny`, `view`, `create` only. Membership + `BusinessContext`; no role matrix. |
| Routes / UI | `orders.index\|create\|store\|show` only. Show is read-only. Proposed label: “Pending Staff Review” (presentation only). |
| `/sales` | Placeholder: Task 32 blocked; points operators to Orders. |
| Pricing | Server resolves catalog selling prices via `OrderLineResolver` / `Money` (`DECIMAL(12,2)` / Brick\Math). Client/AI prices ignored on create. Today `subtotal === total` (no delivery fee in ledger totals). |
| Snapshots at create | Line names/SKU/qty/unit_price/line_total; customer name/phone (and secondary/postal when provided); currency from business (default LKR). |
| Stock at create | **Not** mutated. Create-time validation does **not** check `stock_quantity`. |
| Idempotency | Optional `idempotency_key` unique per `(business_id, key)`. Equivalent replay returns existing order; materially different payload rejected. |
| Open proposal reuse (Phase 4B) | One open `proposed` per conversation is reused; `replace_existing_proposal=true` is accepted for metadata but does **not** supersede. |
| Delivery fee today | May appear in `proposal_payload` presentation helpers (`Order::presentationDeliveryFee`); **not** allocated into `orders.total`. |
| Chatbot proposal detection | `Order::isChatbotProposal()` when `conversation_id` or `proposal_payload` present. |

Evidence: `app/Domain/Orders/**`, migrations `2026_09_13_000003_*`, `2026_10_13_000007_*`, `2026_10_14_000005_*`, `2026_11_27_000010_*`, `tests/Feature/Orders/OrderIdempotencyIntegrityTest.php`, `docs/chatbot/ORDER_EXTRACTION.md`.

### 3.2 Catalog / variants — `VERIFIED`

| Item | Verified behavior |
| --- | --- |
| Model | `products` + `product_variants` (name, SKU, JSON `attributes`, selling `price`, nullable `cost_price`, `stock_quantity`, `is_available`). |
| Ownership | Product `business_id`; variants belong to products. |
| Order lines | Require `product_variant_id`; snapshot product/variant names, SKU, unit price, line total. |
| Stock write path | Variant `stock_quantity` may only change through Inventory domain (`ProductVariantStockMutator`). |
| Minimum selling price | **Not present.** Only selling `price` and purchase `cost_price`. |
| Variant architecture | Exists and is already used by draft/proposal paths — do **not** invent a parallel variant system. |

Evidence: migrations `2026_09_13_000001_*`, `2026_10_13_000004_*`, `ProductCatalogService`, `OrderLineResolver`.

### 3.3 Inventory — `VERIFIED`

| Item | Verified behavior |
| --- | --- |
| Authority | `StockMovementService` is the sole stock mutator (`openingBalance`, `receive`, `issue`, `adjust`). |
| Issue primitive | `issue()` decreases stock; rejects resulting quantity &lt; 0; uses `lockForUpdate` inside a DB transaction; supports idempotency keys with unique `(business_id, idempotency_key)`. |
| Audit row | Append-only `stock_movements`: type, signed delta, resulting qty, reason, reference, user, optional idempotency key. |
| Order linkage | **None.** Manual inventory UI/domain only. Sales does not call `issue()`. |

### 3.4 Business knowledge / delivery configuration — `VERIFIED`

| Item | Verified behavior |
| --- | --- |
| Table | `business_knowledge` unique per `business_id`. |
| Delivery fields | `delivery_areas`, `delivery_fees_rules` (text), `delivery_fee_amount` (`DECIMAL(12,2)` nullable), `cod_available`. |
| Bank-transfer details | **Not present** in business knowledge or business settings. |
| Chat context | `SalesContextService` / `BusinessKnowledgeGateService` expose delivery fee rules/amount to the assistant when configured. |

### 3.5 Payments / COD — `VERIFIED`

| Item | Verified behavior |
| --- | --- |
| Order payment field | Optional free-text `orders.payment_method` (chat may store `"COD"`). **Not** a payment state machine. |
| Collection / evidence tables | **None** for order COD / bank-transfer review. |
| Platform AI billing | Hybrid AI usage estimates only — unrelated to order COD. |

### 3.6 Conversations / handover — `VERIFIED`

| Item | Verified behavior |
| --- | --- |
| Conversation handover | `HumanHandoverService` with statuses `ai_handling` → `needs_human` → `assigned` → `resolved`; `lockForUpdate`; idempotent request when already needing human/assigned. |
| Reasons | `customer_requested`, `ai_uncertain`, `complaint_or_sensitive`, `staff_takeover`, `provider_failure`. |
| Audit | `conversation_events` (e.g. `handover_requested`). |
| Order-linked staff inbox | **Not present** as a dedicated order notification/inbox entity. |
| Outbound | WhatsApp/Page Messaging outbound exist for chatbot conversation replies; no order-lifecycle notification subsystem. |

### 3.7 Dashboard — `VERIFIED`

| Metric | Available today |
| --- | --- |
| Draft / proposed order counts | Yes |
| Expenses (period) | Yes |
| AI activity / hybrid billing estimates | Yes |
| Confirmed / fulfilled sales | Unavailable (Task 32) |
| Profit | Unavailable (COGS unlocked) |
| Low stock | Unavailable (no threshold rule) |

Evidence: `docs/SELLORA_TENANT_WORKSPACE_DASHBOARD_V1.md`, `TenantWorkspaceDashboardService`.

### 3.8 Chatbot vs ERP confirmation — `VERIFIED` / `LOCKED`

| Item | Behavior |
| --- | --- |
| Customer confirm | Chat gate: itemized summary + five customer fields → may create/reuse `proposed` only. |
| Staff ERP confirm | **Does not exist.** LD-1 forbids treating customer/AI confirm as ERP confirm. |
| AI boundary | AI proposes only; must not confirm sales, mutate inventory, or alter finance. |

---

## 4. Approved product behavior (Decisions 1–12)

### Decision 1 — Confirmation status and delivery-charge configuration — `APPROVED`

- Persisted staff-confirmation status value: **`confirmed`**.
- Tenant owners may configure delivery charges (reuse/extend existing business-knowledge delivery fields; see §6).
- Applied delivery charge is **snapshotted on the order** when the draft/proposal is created (Decision 8).
- Confirmation does **not** reserve or deduct stock.
- Stock issue remains part of fulfilment (LD-6).

### Decision 2 — Eligible order statuses — `APPROVED`

- Staff may confirm both **`draft`** and **`proposed`** orders.
- Chatbot proposal or customer confirmation in conversation is **not** ERP confirmation.
- Preserve existing proposal validation (`OrderProposalValidator` / `OrderLineResolver`) and create-time idempotency / Phase 4B open-proposal reuse.

### Decision 3 — Idempotent confirmation — `APPROVED`

- Duplicate confirmation requests/retries must not repeat confirmation side effects.
- Confirm transaction boundary (recommended):
  1. Begin DB transaction.
  2. `lockForUpdate` the order row (business-scoped).
  3. Recheck status, ownership, membership, sellability, and stock availability.
  4. If already `confirmed` for this business: return the same order **without** rewriting `confirmed_at`, `confirmed_by_user_id`, snapshots, totals, audit/events, or notifications.
  5. If still `draft`/`proposed` and valid: set `confirmed`, write `confirmed_at` / `confirmed_by_user_id`, freeze commercial terms; commit.
- Concurrent confirms: one winner; loser observes `confirmed` and returns idempotent success (or a conflict if the request attempted materially different confirm metadata — default: status-guard success with unchanged timestamps).
- After the order has left confirmable states (e.g. already confirmed, or later cancelled/resolved under a future approved rule): do not re-run stock checks for side effects; do not create duplicate fulfilment, audit, or notification records.
- Confirmation must never create stock movements or fulfilment records.

### Decision 4 — Insufficient stock — `APPROVED`

- Reject confirmation when available stock is insufficient for any line quantity.
- Do **not** reserve or deduct stock during confirmation.
- Surface a clear per-line stock-availability issue to staff (domain exception / 422 style).
- Create a **staff handover / inbox request** associated with the relevant order and conversation (when a conversation exists).
- Handover creation must be **idempotent** for the same order+reason (retries do not spam inbox).
- If no staff member is immediately available: persist the inbox/handover record in `needs_human` (or equivalent inbox `open`) state; do **not** pretend assignment occurred; do **not** auto-confirm; customer-facing language must not promise stock the system cannot verify.
- Default stock check: live `product_variants.stock_quantity` under appropriate locking at confirm time. No soft allocation/reservation model is approved.

### Decision 5 — Item-price snapshots — `APPROVED`

- Preserve order-line prices captured when the draft/proposal is created.
- Confirmation must **not** silently reprice lines from current catalog prices.
- Catalog price changes after create do not rewrite historical lines.
- Variant-specific catalog prices remain the create-time source unless an explicit negotiated snapshot is present (REQ-NEG).
- Negotiated prices and variant prices must be validated against the applicable **minimum selling price** in the server/domain layer (never prompt-only).
- Purchase `cost_price` must never be treated as selling price.

### Decision 6 — Pre-confirm cancellation and replacement — `APPROVED` (deferred workflow)

- Automated pre-confirm cancellation/replacement is **deferred**.
- Do **not** automatically cancel, overwrite, or supersede an existing proposed order.
- Customer requests to change or cancel an existing proposal → staff review/handover.
- Preserve Phase 4B: `replace_existing_proposal=true` does not apply replacement until a proper supersede rule is separately approved and implemented.
- Unsupported cancel/replace attempts must not invent statuses or second open proposals.

### Decision 7 — Partial fulfilment — `APPROVED`

- Support multiple fulfilment/dispatch operations for one confirmed order.
- Track fulfilled quantity per order item and remaining quantity.
- Cumulative fulfilled quantity must never exceed ordered quantity.
- Fulfilment records and stock issue movements must be transactionally consistent (batch create + Inventory `issue` in one transaction; rollback together).
- Fulfilment retries must be idempotent (batch/line keys; reuse existing movements).
- Fulfilment states: at minimum distinguish **partial** vs **completed** for the order’s fulfilment dimension (separate from `orders.status`).
- Do **not** implement stock reservation during confirmation.

### Decision 8 — Delivery charge and grand total — `APPROVED`

- Delivery charges are configurable by the tenant owner.
- Snapshot the applied charge when the order or proposal is created onto the order.
- **Grand total** = item subtotal + snapshotted delivery charge, unless a later separately approved tax/discount rule adds another documented component (none approved now).
- Confirmation must not silently change delivery charge or item prices.
- Later configuration changes must not alter historical orders.
- If delivery configuration is missing or the fee cannot be determined safely at create time: **do not invent a fee** — persist delivery charge as `0.00` only when the owner’s configured rule explicitly yields zero, otherwise leave charge unset/null and block unsafe chatbot fee claims (hand over or ask for required information). Staff draft UI must require an explicit charge decision before create when configuration is ambiguous (`REQUIRES DECISION` for exact create UX; product rule is: never invent).

### Decision 9 — Separate order and payment lifecycles — `APPROVED`

- Order confirmation does **not** imply payment receipt.
- Track order status separately from payment status.
- COD remains unpaid/pending until staff records collection.
- Bank transfer is not marked paid until staff reviews payment evidence and records the decision.
- Allowed payment transitions, audit fields, duplicate-update protection, and rejected/insufficient evidence handling are defined in §7.3.
- Do not automatically trust customer-uploaded proof or chatbot statements as verified payment.

### Decision 10 — Orders and Sales information architecture — `APPROVED`

- **Orders** is the main lifecycle workspace for drafts, chatbot proposals, confirmed orders, fulfilment progress, and payment status.
- **Sales** is a dedicated view for completed/fulfilled sales (not confirmation alone).
- Preserve tenant isolation and staff authorization across both views.
- Do not create a second independent order-writing path.

### Decision 11 — Progressive dashboard KPIs — `APPROVED`

Introduce KPIs only when underlying data/lifecycle slices are reliable:

| KPI | Earliest reliable phase |
| --- | --- |
| Pending chatbot proposals | Available today (`proposed` + conversation/proposal markers) |
| Confirmed orders | After Phase A |
| Fulfilment progress | After Phase B |
| Pending/unpaid payments | After Phase C |
| Completed sales | After Phase E (fulfilled completion definition) |
| Profit | **Hidden** until COGS/accounting rules are locked and implemented |

Hide unsupported metrics; show honest empty/unavailable states. Never substitute silent zeros for unimplemented stages.

### Decision 12 — Notifications and staff handover — `APPROVED`

- Design notification/handover domain events, staff inbox records, and delivery architecture.
- Initial implementation must keep outbound WhatsApp/email notifications **disabled**.
- Live outbound notification delivery requires separate, explicit future approval.
- Deduplication, tenant isolation, authorization, event persistence, retries, and safe failure handling are mandatory.
- A persisted staff handover/inbox record must **not** depend on sending an external message successfully.

---

## 5. Additional chatbot and catalog requirements

### 5.1 REQ-VAR — Product variations — `APPROVED FOR SPECIFICATION`

| Field | Content |
| --- | --- |
| Requirement | A product may have variations (e.g. size, color). Orders must identify the selected variant correctly and preserve variant-specific price, SKU, availability, and stock behavior. |
| Dependencies | Existing `product_variants` + order-line `product_variant_id` snapshots. |
| Architecture | **Reuse existing model.** Do not invent a new variant architecture without an audit-backed reason. JSON `attributes` already exists for variation facets. |
| Acceptance | Draft/proposed/confirmed lines always resolve through `product_variant_id`; stock issue targets the same variant; UI/chatbot display selected variant name/attributes. |
| Risks | Prompt/AI inventing variants; cross-tenant variant IDs; treating product-level price as variant price. |
| Implementation slices | Foundation already exists; Phase A–D must continue using variant IDs; chatbot summary/negotiation must be variant-aware (Phase D). |

### 5.2 REQ-COD — COD chatbot proposals — `APPROVED FOR SPECIFICATION`

| Field | Content |
| --- | --- |
| Requirement | Customers may place COD orders through the chatbot. Chatbot-created orders enter `proposed` for staff review. Staff explicitly confirm via ERP. COD collection remains a later payment event. |
| Dependencies | Existing chat gate + `payment_method`; Decision 2/9; Phase 4B reuse. |
| Acceptance | COD proposals persist as `proposed` only; customer confirm ≠ staff confirm ≠ COD collected; proposal reuse/idempotency preserved. |
| Risks | Collapsing payment into order status; auto-confirming COD; promising stock. |
| Slices | Phase D chatbot COD proposal polish; Phase C payment collection. |

### 5.3 REQ-PEND — Pending chatbot orders in Orders workspace — `APPROVED FOR SPECIFICATION`

| Field | Content |
| --- | --- |
| Requirement | Orders workspace clearly identifies chatbot-originated pending/proposed orders and lets staff inspect lines, variants, qty, item-price snapshots, delivery fee, grand total, customer/conversation context, and payment method/status. |
| Dependencies | Decision 10; existing `isChatbotProposal()` markers; Phase A confirm UI. |
| Acceptance | Tenant-scoped authorized views; no second order-writing path; confirm action available only to authorized members. |
| Risks | Leaking other tenants’ conversation data; treating presentation labels as status changes. |
| Slices | Phase C Orders workspace; Phase A confirm action on show. |

### 5.4 REQ-DELIV-Q — Delivery-fee questions and order summaries — `APPROVED FOR SPECIFICATION`

| Field | Content |
| --- | --- |
| Requirement | Chatbot answers delivery-fee questions from tenant-configured rules. If unsafe/unknown: ask for required info or hand over — never invent a fee. Customer-facing order summary uses **persisted snapshots** (items, variants, qty, item prices, delivery charge, grand total, COD/bank-transfer instructions as applicable). |
| Dependencies | Decision 8; business knowledge delivery fields; proposed order snapshots; REQ-BANK for transfer instructions. |
| Acceptance | Summary matches persisted order fields, not fresh catalog recalculation; no cross-tenant data; no internal credentials. |
| Risks | Recalculating totals from live catalog; inventing fees; exposing another customer’s order. |
| Slices | Phase D. |

### 5.5 REQ-BANK — Tenant bank-transfer details — `APPROVED FOR SPECIFICATION`

| Field | Content |
| --- | --- |
| Requirement | Tenant owners configure bank-transfer details safely. Chatbot may share **only** the current tenant’s configured details through an already authorized chatbot interaction. Customer payment evidence remains unverified until staff review. |
| Dependencies | Decision 9; tenant isolation; owner-authorized settings UI. |
| Existing model check | `business_knowledge` has delivery/COD/FAQ fields but **no** bank fields (`VERIFIED`). Prefer extending tenant settings/knowledge with explicit bank-display fields **or** a dedicated business-scoped settings row — choose one before Phase D coding (`REQUIRES DECISION`, recommendation in §6). |
| Validation | Field length/format checks; no storage of unrelated secrets (API keys, staff passwords); display formatting for customer-safe bank name/account name/account number/branch only. |
| Acceptance | Authorized edit only; tenant isolation tests; chatbot cannot read another business’s bank details; outbound lifecycle notifications remain disabled (this requirement does not authorize them). |
| Risks | Accidental exposure of internal credentials; treating evidence upload as paid. |
| Slices | Phase C (staff payment review) + Phase D (chatbot share). |

### 5.6 REQ-NEG — Chatbot price negotiation — `APPROVED FOR SPECIFICATION`

| Field | Content |
| --- | --- |
| Requirement | Customers may negotiate item prices in chat. Tenant owners configure a minimum selling price. Chatbot must not accept/finalize a negotiated price below the applicable minimum. Server/domain validates final negotiated price. Negotiated prices persist as explicit order-line snapshots. |
| Recommended configuration level | **Per `product_variants`** (`PROPOSED` after audit): selling price already lives on variants; min floor should too. Product-level min only if all variants share one floor (not verified as a need). |
| Missing minimum | If minimum is unset: default floor = current catalog selling price for that variant (`PROPOSED` safe default) **or** reject negotiation and require staff handover (`REQUIRES DECISION` between these two; both satisfy “do not go below an enforceable floor”). Spec recommendation: **default floor = catalog selling price when min is null**, and never below `cost_price` if cost is present and greater than the floor would otherwise allow is **not** approved (cost ≠ selling policy). Do not invent cost-based floors. |
| Invalid offers | Reject below-minimum offers; explain floor without exposing internal cost; escalate to staff if customer insists. |
| Variant changes | Re-validate min for the newly selected variant; do not carry an old negotiated price onto a different variant. |
| Acceptance | Domain rejects below-min persistence; AI prompt alone cannot bypass; confirmation does not reprice; idempotency/tenant isolation preserved. |
| Risks | Prompt-only enforcement; silent catalog reprice; negotiation after confirmation. |
| Slices | Catalog min field in Phase A foundation or early Phase D prerequisite; negotiation path in Phase D. |

---

## 6. Data model and architecture

Label legend: **VERIFIED** = exists now · **PROPOSED** = recommended additive change · **REQUIRES DECISION** = choose before coding the dependent phase.

### 6.1 Master data / schema table

| Entity / table | Existing fields & relationships (VERIFIED) | Proposed fields / relationships | Tenant ownership | Constraints / indexes | Migration deps | Retention / audit |
| --- | --- | --- | --- | --- | --- | --- |
| `orders` | `business_id`, `conversation_id`, `created_by_user_id`, `customer_id`, `status` (`draft`/`proposed`), customer snapshots, `delivery_address`, `postal_code`, `payment_method`, `subtotal`, `total`, `currency`, `proposal_payload`, `validation_errors`, `idempotency_key`, timestamps | **PROPOSED:** `confirmed_at`, `confirmed_by_user_id`, status value `confirmed`; `delivery_fee_amount` snapshot (`DECIMAL(12,2)` nullable); payment status field or parallel payment row FK; optional `source`/`channel` presentation already derivable | `business_id` | Unique `(business_id, idempotency_key)`; index `(business_id, status)`; index `(business_id, confirmed_at)` **PROPOSED** | Phase A | Soft history; never rewrite snapshots after confirm |
| `order_items` | `order_id`, `product_id`, `product_variant_id`, name/sku snapshots, `quantity`, `unit_price`, `line_total` | **PROPOSED:** `fulfilled_quantity` (default 0); optional `resolved_cancelled_quantity` (LD-5); optional `is_negotiated` / `list_unit_price` for audit of negotiation; ordered qty remains `quantity` immutable after confirm | Via order | Check: `fulfilled_quantity + resolved_cancelled_quantity <= quantity` (**PROPOSED**, enforce in domain; DB check on Postgres preferred) | Phase B (qty cols); Phase D (negotiation audit cols optional) | Preserve historical lines |
| `products` / `product_variants` | Variant `price`, `cost_price`, `stock_quantity`, `attributes`, `is_available` | **PROPOSED:** `minimum_selling_price DECIMAL(12,2) NULL` on `product_variants` | Product `business_id` | Money precision; min ≤ selling price when both set (**PROPOSED** domain rule) | Phase A or D prerequisite | Soft-deactivate products; no hard-delete when referenced |
| `business_knowledge` | Delivery rules/amount, COD flag, FAQs, etc. | **PROPOSED option A:** bank display fields (`bank_name`, `account_name`, `account_number`, `branch`, `bank_transfer_instructions`) | Unique `business_id` | Length limits; no secret key fields | Phase D | Owner-edited; chatbot reads current values only |
| `business_bank_accounts` (name TBD) | **Does not exist** | **PROPOSED option B:** dedicated table if knowledge model is judged unsafe/overloaded | `business_id` | One active account per business initially | Phase D | Prefer soft-deactivate |
| `fulfilment_batches` | **Does not exist** | **PROPOSED:** `id`, `business_id`, `order_id`, `status`, `created_by_user_id`, `idempotency_key`, timestamps | `business_id` | Unique `(business_id, idempotency_key)`; index `(business_id, order_id)` | Phase B | Append-only operational history |
| `fulfilment_batch_lines` | **Does not exist** | **PROPOSED:** `fulfilment_batch_id`, `order_item_id`, `quantity`, FK/link to `stock_movements` | Via batch/order | Qty &gt; 0; sum per order_item ≤ outstanding | Phase B | Traceability (LD-8) |
| `stock_movements` | Existing issue primitive + idempotency | **PROPOSED:** stable `reference` convention / optional fulfilment line FK; **do not** break manual issue UX | `business_id` | Existing uniques/indexes | Phase B (convention only if possible) | Append-only; no delete |
| `order_payments` / `payment_collections` (name TBD) | **Does not exist** | **PROPOSED:** `business_id`, `order_id`, `method` (`cod`/`bank_transfer`/…), `status`, `amount`, `currency`, `reference` unique per business, `recorded_by_user_id`, `evidence_path` or evidence metadata, decision notes, timestamps | `business_id` | Unique payment reference per business; index `(business_id, order_id, status)` | Phase C | Retain decisions; no silent delete |
| `staff_inbox_items` / `order_lifecycle_events` (names TBD) | Conversation handover exists; order inbox does not | **PROPOSED:** business-scoped inbox rows for confirm-blocked stock, payment review, change requests; domain events table for lifecycle notifications with `delivery_status=disabled/pending/failed/sent` | `business_id` | Dedup key `(business_id, type, subject_type, subject_id, reason)` **PROPOSED** | Phase C / F | Persist even when outbound disabled |
| Delivery outcome tables | **Do not exist** | **PROPOSED** for later Task 32 delivery slice if released with Phases B/C; not required to start Phase A | `business_id` | Per LD-12 | After fulfilment foundation | Actor/timestamp/qty evidence |

### 6.2 Money and total rules — `APPROVED` / `PROPOSED`

```text
item_subtotal   = sum(order_items.line_total)          # snapshotted
delivery_fee    = orders.delivery_fee_amount           # snapshotted (nullable until set)
grand_total     = item_subtotal + coalesce(delivery_fee, 0) only when fee explicitly snapshotted;
                  if fee is null/unknown, do not present a fabricated grand total as final
```

- All money columns: `DECIMAL(12,2)` / existing `Money` helpers — never floats.
- Until discounts/taxes are separately locked: no other grand-total components.
- After Phase A create-path update: `orders.total` should equal the approved grand total at create/snapshot time (`PROPOSED` alignment). Historical rows created before that migration remain as-is (`subtotal === total` with presentation-only fees).

### 6.3 Preserve always

- Tenant scoping via `BusinessContext` / membership policies.
- Existing order item snapshots and Money precision.
- Phase 4B idempotency guarantees for proposals.
- Business-first lock order where applicable (order → lines → variants).
- `StockMovementService` as the only stock writer.
- Existing AI provider abstraction and mocked test infrastructure.

### 6.4 Unresolved architectural questions (do not block product decisions)

| # | Question | Why unresolved | Blocking phase |
| --- | --- | --- | --- |
| Q1 | Bank details: extend `business_knowledge` vs dedicated table | No bank fields exist; both can satisfy REQ-BANK | Phase D |
| Q2 | Exact create UX when delivery fee cannot be determined (null vs force staff entry vs block proposal) | Product forbids inventing fees; UX not uniquely determined | Phase A create-path / Phase D |
| Q3 | Null `minimum_selling_price` default (catalog price floor vs staff handover only) | Both enforce a floor; choose one for negotiation UX | Phase D |
| Q4 | Exact physical table names for fulfilment/payment/inbox | Product behavior approved; naming is implementation detail | Phases B/C/F |
| Q5 | Whether LD-5 remaining-quantity resolution UI ships with Phase B or a later add-on | Principles locked; first release may ship fulfil-only | Phase B gate |
| Q6 | Delivery outcome schema timing vs payment-only COD collection | LD-9 ties COD to successful delivery; Phase C may start with staff collection against delivered/fulfilled qty with explicit delivery recording dependency | Phase C |

---

## 7. State machines and invariants

### 7.1 Order commercial lifecycle

| Source | Target | Actor | Preconditions | Transaction boundary | Idempotency | Audit / events | Error / conflict |
| --- | --- | --- | --- | --- | --- | --- | --- |
| — | `draft` | Auth business member | Existing createDraft rules | Existing create txn | Create idempotency key | Existing | Validation errors |
| — | `proposed` | Domain after chat gate | Customer confirm + details + catalog validation | Existing proposal txn | Conversation open-proposal reuse + idempotency key | Existing | Soft-skip or validation errors |
| `draft` | `confirmed` | Auth business member | Membership + ownership; integrity; prices frozen; stock available; delivery snapshot rules | Single txn: lock order → recheck → set status/timestamps | If already `confirmed`, return unchanged | `confirmed_at`/`confirmed_by_user_id`; optional inbox event | Insufficient stock → reject + idempotent handover; illegal actor → 403 |
| `proposed` | `confirmed` | Auth business member | Same as draft→confirmed | Same | Same | Same | Same |
| `draft`/`proposed` | auto-cancel/replace | — | **Unsupported** (Decision 6) | N/A | N/A | Handover if customer requests change | No status invent; no second open proposal |
| `confirmed` | rewrite prices/fees | — | Forbidden | N/A | N/A | N/A | Reject |
| any | `confirmed` via AI/customer | — | Forbidden (LD-1) | N/A | N/A | N/A | No API/UI path |

**Invariants**

- Confirmation does not create stock movements, fulfilment rows, or payment receipts.
- Snapshots immutable after confirm.
- `orders.status` never stores payment/fulfilment/delivery meanings.

### 7.2 Fulfilment lifecycle

| Source | Target | Actor | Preconditions | Transaction boundary | Idempotency | Audit / events | Error / conflict |
| --- | --- | --- | --- | --- | --- | --- | --- |
| none | `fulfilment_batch` created + lines issued | Auth business member | Order `confirmed`; each qty ≤ outstanding; variants owned | One txn: lock order/lines/variants → create batch/lines → Inventory `issue` per line | Batch + line idempotency keys; movement keys | Movements + batch rows | Insufficient stock / over-fulfilment → full rollback |
| partial | additional batch | Auth business member | Outstanding &gt; 0 | Same | Same | Same | Same |
| partial/in_progress | `completed` (order fulfilment dimension) | Domain when outstanding reaches 0 (or after approved LD-5 resolve of remainder) | Cumulative math holds | Same txn as final issue/resolve | Safe recompute | Event optional | Never mark complete with outstanding &gt; 0 |
| retry same batch key | existing batch | Auth business member | Keys match | Read existing | Return existing; no second issue | None new | Payload mismatch → conflict |

**Invariants**

```text
fulfilled_quantity + resolved_cancelled_quantity + outstanding = ordered_quantity
outstanding >= 0
```

- Stock deducted only via Inventory `issue` at fulfilment.
- No fulfilment before `confirmed`.

### 7.3 Payment lifecycle

| Source | Target | Actor | Preconditions | Transaction boundary | Idempotency | Audit / events | Error / conflict |
| --- | --- | --- | --- | --- | --- | --- | --- |
| — | `pending` / `unpaid` | Domain at order create or confirm | Method known (COD / bank_transfer / other free-text normalized later) | With order create or lazy-create on first payment view | One open payment record per order+method (`PROPOSED`) | None required | — |
| `pending` | `paid` (COD) | Auth business member | Order exists; collection amount valid; preferably against delivered/fulfilled qty (LD-9) | Single txn; unique payment reference | Duplicate ref → return existing / reject mismatch | Actor, timestamp, amount, reference | Reject over-collection beyond approved rules |
| `pending` | `under_review` | Auth member or system on evidence upload metadata | Evidence metadata stored; **not** auto-paid | Persist evidence + status | Dedup evidence submissions by hash/key if present | Audit note | Malformed upload rejected |
| `under_review` | `paid` | Auth business member | Explicit staff decision after review | Single txn | Decision idempotent by payment id + decision key | Decision actor/notes | — |
| `under_review` | `rejected` / `insufficient` | Auth business member | Explicit decision | Single txn | Same | Decision actor/notes; remains unpaid | Customer claims ignored without staff action |
| chatbot/customer claim | `paid` | — | Forbidden | N/A | N/A | N/A | Ignore as verification |

**Invariants**

- Payment status ≠ order status.
- Confirmation never sets `paid`.
- Evidence ≠ payment.

### 7.4 Staff handover / inbox lifecycle

| Source | Target | Actor | Preconditions | Transaction boundary | Idempotency | Audit / events | Error / conflict |
| --- | --- | --- | --- | --- | --- | --- | --- |
| none / ai | `open` / `needs_human` | Domain (confirm stock fail, customer change request, payment issues) or staff | Business + subject (order and/or conversation) | Persist inbox/handover first | Dedup key by business+type+subject+reason | `conversation_events` and/or order lifecycle event | If conversation resolved, reopen rules of existing handover service apply |
| `open` | `assigned` | Auth business member | Active membership | lockForUpdate | Re-assign rules follow existing conversation service where reused | Assignment event | Invalid assignee rejected |
| `assigned` | `resolved` | Auth business member | Explicit resolve | lockForUpdate | Resolve idempotent | Resolve event | — |
| any | external WhatsApp/email send | Notification worker | **Disabled by default** (Decision 12) | After commit only | N/A while disabled | Event remains `delivery_disabled` | Send failure must not roll back inbox |

**Invariants**

- Inbox persistence succeeds even when outbound is disabled or fails.
- Insufficient-stock confirm failures always leave order unconfirmed.

---

## 8. Implementation phases (dependency-aware; do not implement)

Audit-adjusted sequence (safer than collapsing delivery before fulfilment):

### Phase A — Lifecycle / payment / delivery-snapshot foundation + idempotent staff confirmation

| Field | Content |
| --- | --- |
| Scope | Add `confirmed` status + confirm fields; snapshot delivery fee on create paths; align total math; `OrderService::confirm`; policy/route/UI confirm on Orders show; stock availability check; idempotent confirm; min-price column foundation if needed for later negotiation; **no** stock issue |
| Exclusions | Fulfilment, COD collection, bank evidence review UI (beyond schema stubs if needed), outbound notifications, cancel/replace, discounts/taxes |
| Prerequisites | Explicit Task 32 implementation release; Decisions 1–6, 8 |
| Expected areas | `OrderStatus`, `OrderService`, `OrderPolicy`, Orders controller/views, order migrations, draft/proposal create paths, tests |
| Acceptance | Staff can confirm draft/proposed; stock unchanged; snapshots frozen; duplicate confirm safe; insufficient stock rejects + handover/inbox recorded |
| Tests | Authz; tenant isolation; idempotent/concurrent confirm (Postgres); stock shortfall; snapshot integrity; Phase 4B regression |
| Rollback | Disable confirm route/flag; leave additive columns; do not rewrite confirmed rows |
| Gate to B | Confirm path green; no inventory calls from confirm |

### Phase B — Fulfilment records, partial quantities, safe stock issue

| Field | Content |
| --- | --- |
| Scope | Fulfilment batch/lines; fulfilled qty; Inventory `issue` integration; partial/complete fulfilment states; idempotent retries |
| Exclusions | Delivery outcomes if deferred; payment collection; outbound notifications; reservation at confirm |
| Prerequisites | Phase A gate |
| Expected areas | New fulfilment domain tables/services; Orders fulfilment UI; `StockMovementService` callers; concurrency tests |
| Acceptance | Partial fulfilments; cumulative caps; atomic issue; retry-safe; tenant isolation |
| Tests | Over-fulfilment; concurrent issue; movement↔line trace; confirm still stock-neutral |
| Rollback | Stop new batches; retain movements; compensating adjust only via inventory adjust with reason |
| Gate to C | Fulfilment + stock issue proven |

### Phase C — Payment review/collection, staff handover/inbox, Orders workspace

| Field | Content |
| --- | --- |
| Scope | Payment status model; COD collection recording; bank-transfer evidence review decisions; staff inbox for stock/payment/change requests; Orders workspace pending chatbot orders UX |
| Exclusions | Auto-verify payments; outbound notification sends; Sales completed view (Phase E); chatbot bank share polish may wait for Phase D |
| Prerequisites | Phase B for delivery-tied COD amounts preferred; Q6 resolved for COD vs delivery recording |
| Expected areas | Payment tables/services; Orders UI; handover/inbox; policies |
| Acceptance | COD pending until staff collect; bank transfer unpaid until staff decision; inbox durable with outbound off |
| Tests | Payment transitions; duplicate refs; evidence rejection; isolation; inbox dedup |
| Rollback | Disable payment/inbox write routes; retain rows |
| Gate to D | Payment + inbox persistence reliable |

### Phase D — Chatbot COD proposals, delivery-fee answers, order summaries, bank details, min-price negotiation

| Field | Content |
| --- | --- |
| Scope | COD proposal clarity; delivery-fee Q&A; snapshot-based summaries; tenant bank details config + chatbot share; negotiation with server min enforcement |
| Exclusions | Auto-supersede proposals; outbound lifecycle notifications; silent repricing |
| Prerequisites | Phase A snapshots; Phase C payment states; Q1/Q3 decisions |
| Expected areas | Chat pipeline, prompts (only after release), business knowledge/settings, catalog min price, proposal validator |
| Acceptance | Persisted-summary accuracy; no invented fees; min floor enforced server-side; Phase 4B reuse intact |
| Tests | Proposal reuse; summary snapshot fidelity; bank isolation; below-min rejection; COD proposed-only |
| Rollback | Feature-flag chatbot commercial extras; keep ERP confirm path |
| Gate to E | Chatbot commercial path stable |

### Phase E — Sales view + progressive dashboard KPIs

| Field | Content |
| --- | --- |
| Scope | Sales view for completed/fulfilled sales; KPI unlock per Decision 11 |
| Exclusions | Profit/COGS; fake zeros for unavailable metrics |
| Prerequisites | Phases A–C (and fulfilment completion definition) |
| Expected areas | `/sales`, dashboard service/views, filters |
| Acceptance | Confirmation alone not listed as completed sale; KPIs honest |
| Tests | Sales filtering; KPI unavailable/empty states; isolation |
| Rollback | Revert to placeholder Sales copy; hide new KPIs |
| Gate to F | KPI definitions match persisted states |

### Phase F — Notification delivery architecture validation (outbound still disabled)

| Field | Content |
| --- | --- |
| Scope | Validate event → inbox → (future) delivery pipeline with providers mocked; retries; dedup; failure isolation |
| Exclusions | Enabling live WhatsApp/email sends |
| Prerequisites | Phase C inbox/events |
| Expected areas | Event bus/hooks, notification records, fakes |
| Acceptance | Events persisted; outbound disabled by default; failures do not affect money/stock commits |
| Tests | Zero provider calls when disabled; dedup; tenant isolation |
| Rollback | Keep kill-switch off |
| Completion | Still **no** live outbound without separate approval |

---

## 9. Testing requirements

### 9.1 Test matrix

| Area | Must cover |
| --- | --- |
| Order transition authorization | Only active members; AI/customer paths absent/rejected |
| Tenant isolation | Forged business IDs/headers cannot retarget confirm/fulfil/pay/inbox |
| Idempotent confirmation | Double submit; concurrent DB behavior on PostgreSQL |
| Insufficient stock | Reject confirm; deduplicated handover/inbox |
| Price snapshots | Catalog drift does not reprice; negotiated floors enforced |
| Delivery fee / grand total | Snapshot math; missing config does not invent fee |
| Partial fulfilment | Cumulative caps; multiple batches |
| Atomic stock issue | Mid-batch failure rolls back; retry safe |
| COD | Remains pending through confirm; staff collection path |
| Bank transfer | Evidence review; paid only after staff decision |
| Bank details isolation | Cross-tenant read impossible |
| Negotiated price floor | Server-side rejection below min |
| Chatbot proposal reuse | Phase 4B replace flag still non-destructive |
| Order summaries | Match persisted snapshots |
| Orders / Sales IA | Pending chatbot visibility; Sales = completed/fulfilled only |
| Dashboard KPIs | Empty/unavailable honesty; no profit |
| Notifications/inbox | Persist with outbound disabled |
| Regressions | Existing Phase 4B, chatbot, catalog, inventory tests |
| Concurrency | PostgreSQL tests where SQLite cannot prove locking |

### 9.2 Isolation from live providers

Keep tests isolated from live Meta, WhatsApp, Gemini, and payment providers. Use existing fakes/mocks/AI provider abstraction.

### 9.3 Suggested local commands (after a future implementation release)

```bash
composer test:with-sqlite -- --filter="OrderProposalValidationTest|OrderFoundationTest|OrderCustomerLinkTest|OrderIdempotencyIntegrityTest|ChatOrderProposalPipelineTest|TenantDashboardTest|StockMovementServiceTest|InventoryHttpTest"
```

Add focused `OrderConfirm|Fulfilment|OrderPayment|StaffInbox` filters per phase. Run PostgreSQL concurrency suites where required. **Do not** run against production databases.

---

## 10. Rollback and release safety

| Topic | Rule |
| --- | --- |
| Migrations | Prefer additive, backward-compatible columns/tables |
| Partial deploy | Code must tolerate old rows (null confirm fields; draft/proposed only) |
| Historical orders | Never rewrite immutable snapshots; backfill only with explicit approved scripts |
| Audit history | No automatic deletion of order/payment/fulfilment/movement/inbox history |
| Feature gates | Phased exposure; confirm/fulfil/pay routes disableable |
| Notifications | Outbound disabled by default; kill-switch required |
| Production | No production migration/deployment without a separately approved release plan |
| Compensating stock | Only via Inventory `adjust`/`receive` with reason — never silent deletes |

---

## 11. Code ↔ spec mismatch report (as of audit)

| Topic | Current code | Spec after Decisions 1–12 |
| --- | --- | --- |
| Order statuses | `draft`, `proposed` only | Adds `confirmed` |
| Confirm path | Absent | Required in Phase A |
| Delivery fee in totals | Presentation-only in payload; `subtotal === total` | Snapshot column + grand total includes fee |
| Fulfilment tables | Absent | Required in Phase B |
| Payment state machine | Free-text `payment_method` only | Separate payment lifecycle in Phase C |
| Bank details | Absent | Required for REQ-BANK (schema choice open) |
| Minimum selling price | Absent | Required for REQ-NEG |
| Order-linked inbox | Conversation handover only | Needs order-associated inbox/events |
| `/sales` | Placeholder | Completed/fulfilled Sales view in Phase E |
| Stock at confirm | N/A (no confirm) | Validate only; still no deduction |
| Replace proposal | Phase 4B non-destructive | Remains deferred (Decision 6) |

---

## 12. Documentation and release status

| Item | Status |
| --- | --- |
| This specification baseline | **APPROVED** for product decisions 1–12 and additional requirements listed above |
| Architecture naming / Q1–Q6 | `PROPOSED` / `REQUIRES DECISION` — does not reopen product decisions |
| Task 32 implementation | **BLOCKED / AWAITING EXPLICIT IMPLEMENTATION RELEASE** |
| Next step | Human review of this document, then a **separate** explicit implementation-release instruction |

---

## 13. Document control

| Field | Value |
| --- | --- |
| Identifier | `SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1` |
| Version | 1.1 — final specification consolidation |
| Consolidated | 2026-12-02 |
| Supersedes | In-place update of 1.0-draft proposals; incorporates Decisions 1–12 and chatbot/catalog requirements |
| Lock of LD-1 – LD-17 | Unchanged — remains in `SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` |

**STOP.** Do not implement Task 32 until explicitly released.

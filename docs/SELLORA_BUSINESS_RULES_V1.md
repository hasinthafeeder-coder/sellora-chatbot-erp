# SELLORA — BUSINESS RULES V1

**Product:** Sellora by FeederDigital
**Document status:** LOCKED
**Version:** 1.1
**Identifier:** SELLORA_BUSINESS_RULES_V1 (filename unchanged)
**Purpose:** Authoritative business-rule baseline for architecture, backend, frontend, AI, database and future Cursor implementation tasks.

**Revision note (1.1, 2026-10-24):** Consistency correction against the locked sales lifecycle addendum (`docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md`). §21 now states that only an authorized authenticated business member may confirm an order. §32 separates principles already locked by that addendum from unresolved policy and from Task 32 implementation details. §31 labels the 61-test figure as a historical baseline. §34 records this revision under the existing identifier. No new business policy. Task 32 remains blocked.

---

# 1. DOCUMENT AUTHORITY

This document is the authoritative source for the business rules currently locked for Sellora.

Future implementation tasks must:

1. Follow these rules exactly.
2. Never invent a missing business rule.
3. Never silently change a locked rule.
4. Identify conflicts with this document before implementing.
5. Keep business logic in the application/domain layer rather than relying on UI behavior.
6. Treat AI output as untrusted input.

If a future requirement requires changing a locked rule, record a new document version under this identifier (§34) rather than silently modifying the rule.

---

# 2. BUSINESS MODEL

## 2.1 Sellora is a multi-business platform

Sellora supports multiple independent businesses.

Each business has its own:

* catalog
* categories
* customers
* suppliers
* purchases
* inventory
* sales
* expenses
* conversations
* financial information
* operational data

Business data must never leak between businesses.

---

# 3. BUSINESS TENANCY

## 3.1 Business ownership

Every business-owned operational record must ultimately belong to one business.

The application must enforce business isolation server-side.

Frontend filtering is never considered a security boundary.

---

## 3.2 Users and businesses

A user is separate from a business.

A user may belong to multiple businesses.

Business membership determines whether the user can access a business.

Inactive membership provides no business access.

---

## 3.3 Business context

Every authenticated business-management request operates within an active business context.

The authoritative business context is resolved by the server.

A client-supplied business ID is never proof of authorization.

The current implementation uses:

```text
Authenticated User
        ↓
Business Membership
        ↓
BusinessContext
        ↓
Business-owned resource
```

---

## 3.4 Business switching

A user who belongs to multiple businesses may operate within the businesses to which they have active membership.

Switching business context must be authorization-checked server-side.

---

# 4. USER ROLES AND PERMISSIONS

**Locked on 2026-12-30 (T6).** A business membership has exactly one role: `owner`, `manager` or `agent`.

| Area | Owner | Manager | Agent |
|---|---|---|---|
| Conversations, inbox, customers (view/add/edit) | Yes | Yes | Yes |
| Orders: create, confirm, fulfil, record delivery, record COD or bank evidence | Yes | Yes | Yes |
| Products, categories, stock | Yes | Yes | View only, no cost price |
| Approve/reject payments, correct deliveries, resolve quantities | Yes | Yes | No |
| Deactivate customers, delivery fees, suppliers, purchases, expenses | Yes | Yes | No |
| Reports, sales CSV, chatbot analytics | Yes | Yes | No |
| FAQs, follow-ups, activate/pause bot | Yes | Yes | No |
| Business knowledge (includes bank details) | Yes | View only | No |
| Connect channels, stores, ads, Feeder | Yes | View only | No |
| Settings, billing, team | Yes | No | No |

* Each business has one owner, who cannot be removed or demoted. Ownership transfer is not defined.
* The user who creates a business becomes its owner. Others join by email invitation as manager or agent.
* Removing a member deactivates the membership. Their past work stays attributed to them.
* An unknown role has no permissions.
* Platform administration is separate. A membership role never grants it.
* The server enforces the matrix on every tenant route: `App\Domain\Users\Enums\BusinessRole` holds the permissions of each role, and `App\Support\Workspace\RoutePermissions` the permission of each route. A route without an entry is refused.

Do not add roles or change this matrix without approval.

---

# 5. CATALOG

## 5.1 Business-owned catalog

Products are business-owned.

A product belonging to Business A must never appear in Business B's catalog.

---

## 5.2 Categories

Businesses can create and manage their own categories.

Categories are business-owned.

A business must not be restricted to a globally predefined category list.

Category design must therefore support business-specific categories.

---

## 5.3 Products

Products belong to a business.

Products may be associated with a business category.

Products have:

* name
* SKU
* description
* active/inactive state

Additional product fields must follow the approved domain model rather than being invented by UI developers.

---

## 5.4 Product variants

A product and its inventory are separate concepts.

Product variants represent sellable variants of products where variants are required by the product model.

The exact mandatory/optional variant workflow and SKU behavior must not be invented where the locked business specification has not yet explicitly defined it.

---

# 6. PRICING

## 6.1 Selling price

Selling prices are monetary values.

Money must use fixed-precision decimal representation.

Never use floating-point arithmetic for financial calculations.

The current architectural standard is:

```text
DECIMAL(12,2)
```

unless a later approved financial rule changes this.

---

## 6.2 Purchase cost vs selling price

Purchase cost and selling price are different concepts.

They must never be treated as the same field.

The system must preserve sufficient historical information to calculate profitability correctly.

---

## 6.3 Historical sales values

A completed sale must preserve the values relevant to that sale at the time it occurred.

Later changes to:

* product name
* selling price
* purchase cost
* product configuration

must not rewrite historical sales.

---

# 7. INVENTORY

## 7.1 Product is not inventory

A product record describes the catalog item.

Inventory represents stock quantities and stock movements.

Inventory must eventually be represented through an auditable stock movement model rather than relying only on a mutable quantity field.

---

## 7.2 Stock changes must be auditable

Stock changes must have an identifiable reason/source such as an approved business operation.

Inventory history must be preserved.

The system should not silently overwrite stock without an auditable movement.

---

## 7.3 Inventory ownership

Inventory is business-scoped.

Business A's stock must never affect Business B's stock.

---

# 8. PURCHASING

Purchases belong to a business.

A purchase may be associated with a supplier.

Purchase items contain the purchased quantity and purchase cost.

Purchases are expected to affect inventory through the approved inventory domain transaction.

Purchase cost is relevant to profitability.

The exact purchase statuses and lifecycle remain implementation-phase decisions unless explicitly locked elsewhere.

---

# 9. SUPPLIERS

Suppliers are business-owned.

A business can maintain its own supplier records.

Supplier information must not be shared across businesses merely because two businesses happen to use the same supplier.

---

# 10. CUSTOMERS

Customers are business-owned.

A customer record belongs to the business that owns the customer relationship.

Customer information must not leak between businesses.

Conversational customer information may initially exist on a conversation, but the eventual customer domain is the authoritative customer record.

---

# 11. SALES

Sales are business-owned transactions.

A confirmed sale is a domain transaction and must not depend on AI persistence.

Sales must preserve historical transaction values.

At confirmation time, the application/domain layer—not the AI—determines whether the sale is valid.

## 11.1 Locked sales lifecycle addendum (reference)

The approved sales lifecycle principles (Task 31, LD-1 – LD-17) are recorded in `docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md`. That addendum is the authoritative source for those locked principles. It supplements §11, §12, §21 and §22 and is subordinate to this document.

The addendum locks business principles only. Persisted status names, the transition matrix, the partial-quantity data model, the money allocation algorithm and operational workflows are **not** locked and require the Task 32 implementation specification. Task 32 remains blocked until that specification exists and Task 32 is explicitly released.

§21 and §32 identify which of those principles are locked and which related matters stay unresolved. They do not replace the addendum, and they do not resolve the sales, cancellation, or returns domains as a whole.

---

# 12. SALES AND INVENTORY

Sales and inventory are separate domains.

The Sales domain may trigger the appropriate inventory operation, but inventory mutation belongs to the Inventory domain.

Do not allow arbitrary controllers or AI code to directly decrement stock.

---

# 13. EXPENSES

Businesses can record their own expenses.

Expenses are business-owned.

Expenses must use fixed-precision monetary values.

Expenses contribute to net-profit calculations.

The owner/business operator must be able to track expenses as part of business financial management.

---

# 14. PROFIT

Sellora must support business profit tracking.

The financial model distinguishes:

```text
Revenue
− Cost of Goods Sold
= Gross Profit

Gross Profit
− Operating Expenses
= Net Profit
```

The exact costing method used to calculate COGS must follow the separately locked inventory/costing rule and must not be invented by an implementation task.

---

# 15. FINANCIAL DATA

Financial calculations must:

* use decimal/fixed precision
* preserve historical values
* remain business-scoped
* avoid floating-point arithmetic
* be calculated by domain/application logic
* never rely on frontend calculations as the source of truth

---

# 16. MASTER DATA DELETION

Once master data has been referenced by operational records, the system should generally deactivate it rather than physically delete it.

This applies particularly to records such as:

* products
* categories
* suppliers
* customers

Historical transactions must remain understandable.

Deletion behavior must preserve historical integrity.

---

# 17. CONVERSATIONS

Conversations are business-owned.

A conversation must belong to the business whose customer interaction it represents.

A user may only access conversations belonging to the active business for which they have authorization.

Conversation IDs must never be treated as authorization.

---

# 18. CHAT SECURITY

Internal Sellora Chat APIs require authentication and business context.

The security boundary is:

```text
Authentication
      ↓
Business Membership
      ↓
Business Context
      ↓
Conversation Authorization
```

Cross-business conversation access must be denied.

---

# 19. AI CATALOG ISOLATION

AI receives only catalog information belonging to the current business.

For example:

```text
Business A
    ↓
Business A Catalog
    ↓
AI
```

The AI must never receive:

```text
Business A Catalog
+
Business B Catalog
```

The server determines the business context.

The AI cannot choose the business.

---

# 20. AI ROLE

AI is an assistant, interpreter and proposal mechanism.

AI is **not the system of record**.

AI may:

* understand customer messages
* identify likely intent
* answer catalog questions
* recommend products based on available business data
* extract structured information
* prepare an order proposal
* assist human operators

AI may not independently:

* choose a business
* bypass authorization
* modify inventory
* create confirmed sales
* alter financial records
* alter business configuration
* decide authorization
* directly persist domain transactions

---

# 21. AI → TRANSACTION BOUNDARY

The intended architecture is:

```text
Customer
   ↓
Conversation
   ↓
AI interpretation
   ↓
Structured proposal
   ↓
Domain validation
   ↓
Authorized business-member confirmation
   ↓
Domain transaction
   ↓
Persistence
```

AI output is always treated as untrusted input.

The customer step is the conversation participant. Confirmation is a later step. Only an authorized authenticated business member may confirm an order. AI and customers cannot. Confirmation validates and freezes the order. It does not deduct stock or collect payment. Stock is deducted atomically at fulfilment issue, through the Inventory domain (`docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md`, LD-1, LD-2, LD-6).

---

# 22. ORDER PROPOSALS

An AI-generated order is not automatically a sale.

The system distinguishes between:

```text
Conversation
      ↓
Order Proposal
      ↓
Validation
      ↓
Confirmation
      ↓
Sale
```

A proposal must be validated against current business data before becoming a sale.

The exact proposal statuses, and confirmation details that the sales lifecycle addendum does not lock, must follow the Task 32 implementation specification (§32). Who may confirm is locked: only an authorized authenticated business member may confirm an order. AI and customers cannot (`docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md`, LD-1).

---

# 23. BUSINESS ISOLATION AND AI

AI must never use:

* customer-provided business IDs
* AI-generated business IDs
* arbitrary request business IDs

as authorization.

The business context originates from the authenticated application context.

---

# 24. CURRENCY

Each business has a configured currency.

The current platform default is:

```text
LKR
```

and the current business model includes a business currency.

Currency handling must remain business-aware.

Multi-currency financial behavior must not be invented unless explicitly approved.

---

# 25. TIMEZONE

Each business has a configured timezone.

The current default is:

```text
Asia/Colombo
```

Business-local dates/times should be respected for business operations and reporting.

---

# 26. DATABASE RULES

## Money

Use:

```text
DECIMAL
```

Never use floating-point values for persisted monetary values or financial calculations.

## Foreign keys

Business-owned records should maintain explicit relational ownership.

## Tenant indexes

Business-owned tables should have appropriate business-related indexes.

## Historical data

Operational records must preserve historical information required for reporting and auditability.

---

# 27. ARCHITECTURAL BOUNDARY

Sellora uses a modular Laravel monolith.

The intended domain structure is:

```text
Businesses
Users
Catalog
Customers
Suppliers
Purchasing
Inventory
Sales
Finance
Conversations
AI
```

AI sits alongside the business domains.

AI does not own those domains.

---

# 28. SERVICE RESPONSIBILITY

Business logic belongs in domain/application services and actions.

Controllers should remain thin.

The frontend must not become the source of truth for:

* authorization
* pricing
* inventory
* financial calculations
* sale confirmation
* business ownership

---

# 29. UI RULE

The UI must represent business workflows rather than expose database tables directly.

For example:

```text
Purchase
→ Review
→ Confirm
→ Inventory effect
```

is preferred over a generic CRUD interface that allows arbitrary database state changes.

---

# 30. CURRENT LOCKED SECURITY MODEL

The following is now established:

```text
User
 ↓
Active Business Membership
 ↓
BusinessContext
 ↓
Business-owned Resource
```

Cross-business access must be rejected server-side.

The current Chat implementation additionally enforces:

```text
Authenticated User
 ↓
Business Context
 ↓
Conversation.business_id
 ↓
Business-scoped Product Catalog
 ↓
AI
```

---

# 31. CURRENT IMPLEMENTATION STATUS

## Completed

### Phase 0

Architecture/codebase baseline audit.

### Phase 1

Business tenancy foundation:

* businesses
* business memberships
* BusinessContext
* business authorization foundation

### Phase 2

Tenant-secure Chat + AI isolation:

* business-owned conversations
* conversation authorization
* IDOR protection
* business-scoped products
* AI catalog isolation
* authenticated Chat
* Chat rate limiting
* safe provider errors

Historical test baseline recorded with Phase 2 (not a current suite result; this revision did not re-run tests):

```text
61 tests
61 passed
0 failed
0 skipped
```

Later task results, where recorded, live in `docs/SELLORA_DEVELOPMENT_BACKLOG_V1.md`. Do not read the figure above as the current count.

---

# 32. KNOWN UNLOCKED / UNRESOLVED BUSINESS RULES

The following must NOT be silently invented.

Where `docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` has locked a principle, that principle is identified below and is not an open decision. Everything marked **not locked** remains unresolved. A locked principle does not resolve the rest of that topic. The sales, cancellation, and returns domains are not resolved as a whole.

### Roles

Roles and permission matrix. **Locked** in §4 (T6). Ownership transfer and custom roles are **not locked**.

### Product variants

Exact rules for:

* mandatory vs optional variants
* single-variant products
* variant naming
* variant SKU rules

**Not locked.**

### Inventory costing

Exact COGS/costing method. **Not locked.** Formal revenue recognition remains deferred (addendum LD-17) and is not decided here.

### Sales lifecycle

**Locked (principles only):** LD-1 – LD-17 in the sales lifecycle addendum. That includes distinct order, fulfilment, delivery, and payment states; partial fulfilment; and separation of the related money amounts.

**Not locked:** persisted status names, the transition matrix, the partial-quantity data model, the money allocation algorithm, and operational workflows. These require the Task 32 implementation specification. Task 32 remains blocked until that specification exists and Task 32 is explicitly released.

### Returns

**Locked (principle, failed delivery only):** a failed delivery does not automatically restore stock; a return receipt and the condition of the goods are recorded; only goods physically received and approved as sellable may return to available stock (LD-13).

**Not locked:** post-delivery customer returns and refunds (LD-16). They are excluded from Task 32 until separately specified and approved. Other return behavior is unresolved.

### Cancellation

**Locked (principle):** remaining quantities on a confirmed order may be explicitly cancelled or resolved, with a reason, an actor, and a timestamp. Historical completed events are preserved (LD-5).

**Not locked:** cancellation effects other than LD-5. Those belong to the Task 32 implementation specification and are not approved here.

### Discounts

Exact discount rules. **Not locked.** LD-11 requires allocation rules before any financial calculation and does not lock discounts as a feature.

### Taxes

Tax requirements and calculation rules. **Not locked.**

### Order confirmation

**Locked:** only an authorized authenticated business member may confirm an order. AI and customers cannot (LD-1). Confirmation validates order integrity, business ownership, quantities, prices, and stock availability; freezes commercial terms and customer snapshots; records `confirmed_at` and `confirmed_by_user_id`; does not deduct stock; and does not collect payment (LD-2). Stock is deducted atomically at pick/issue to a fulfilment batch (LD-6).

**Not locked:** order-level confirmation retry and idempotency, the response when stock-availability validation fails, and editability of draft or proposed orders before confirmation (addendum §5). LD-1 excludes customer confirmation. These open details are not an implementation specification, and they do not release Task 32.

### Human handover

Exact handover conditions and permissions. **Not locked.**

Items marked **not locked** remain explicit open decisions until separately locked. Items marked **locked** follow the sales lifecycle addendum and must not be reinterpreted in this section.

---

# 33. RULE FOR FUTURE IMPLEMENTATION TASKS

Every future Cursor task must state:

> **SELLORA_BUSINESS_RULES_V1 is authoritative. Do not invent, modify, or reinterpret locked business rules. If implementation requires an undefined rule, stop and report the gap.**

---

# 34. VERSIONING

This document is:

**SELLORA_BUSINESS_RULES_V1**

The identifier and the filename stay `SELLORA_BUSINESS_RULES_V1` and `docs/SELLORA_BUSINESS_RULES_V1.md`. The **Version** in the header is the document version. This revision is **Version 1.1**.

A change to a locked rule must be recorded as a new version, with a revision note in this document, before implementation follows it:

```text
1.2
...
2.0
```

according to the significance of the change. Silent modification of a locked rule is not permitted. Recording the version in this document is the required versioned change. It does not permit an unversioned edit, and it does not by itself lock any matter listed as **not locked** in §32.

The implementation must always identify which version it follows.

---

# FINAL LOCK

The rules explicitly marked **LOCKED** above are now the baseline for Sellora development.

Future architecture, UI, API, database and Cursor implementation work must conform to this baseline.

No future implementation task may silently convert an unresolved rule into an assumed business rule.

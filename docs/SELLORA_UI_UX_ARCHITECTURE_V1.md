# SELLORA — UI/UX ARCHITECTURE V1

**Product:** Sellora by FeederDigital  
**Document status:** LOCKED  
**Version:** 1.0  
**Purpose:** Authoritative UI/UX architecture baseline for the Sellora business workspace shell and future module surfaces.

---

# 1. DOCUMENT AUTHORITY

This document is the authoritative source for Sellora UI/UX architecture currently locked.

Future implementation tasks must:

1. Follow these rules exactly.
2. Never invent missing UX or authorization rules.
3. Never silently change a locked rule.
4. Keep business logic out of the UI.
5. Treat the backend BusinessContext and membership checks as authoritative for access.

If a future requirement requires changing a locked rule, create a new version of this document rather than silently modifying the rule.

This document is a specification, not an implementation note.

---

# 2. PRODUCT SURFACE

Sellora’s primary authenticated product surface is the **Business Workspace**.

The workspace is the application frame in which all future business modules run:

* Overview
* Commerce
* Catalog
* Operations
* Finance
* Communication
* Administration

The UI must feel like one coherent business application, not a collection of disconnected demo pages.

---

# 3. WORKSPACE FRAME

The locked workspace composition is:

```text
┌────────────────────────────────────────────────────────────┐
│ Sidebar │ Top Bar                                          │
│         ├───────────────────────────────────────────────────┤
│         │ Breadcrumbs                                       │
│         │ Page Header                                       │
│         │                                                   │
│         │ Page Content                                      │
│         │                                                   │
└────────────────────────────────────────────────────────────┘
```

## 3.1 Desktop

* Persistent sidebar
* Top bar
* Content area inside a shared content container

## 3.2 Tablet

* Usable sidebar behavior
* Sensible reduced content width
* No layout breakage

## 3.3 Mobile

* Sidebar becomes a drawer
* Compact top bar: menu control, brand, user affordance
* Content fills the viewport
* No accidental page-level horizontal scrolling

Tables may scroll horizontally according to the Design System.

---

# 4. NAVIGATION INFORMATION ARCHITECTURE

Navigation is conceptual and locked for the workspace shell.

```text
Overview
  Dashboard

Commerce
  Sales
  Orders
  Customers

Catalog
  Products
  Categories

Operations
  Inventory
  Purchases
  Suppliers

Finance
  Expenses
  Reports

Communication
  Conversations

Administration
  Settings
```

Rules:

* Navigation configuration must be centralized.
* Components must not duplicate navigation definitions.
* Active state must support nested routes (for example `/products/:id` belongs to Products).
* Authorization to show or hide navigation items is a future concern; backend remains authoritative.

---

# 5. SIDEBAR

## 5.1 Expanded

Shows group labels and item labels with icons.

## 5.2 Collapsed

Shows icons with accessible labels retained for assistive technology.

Collapsed presentation:

```text
[icon]
[icon]
[icon]
```

Rules:

* Collapse must not break the mobile drawer model.
* Labels must not be removed from the accessibility tree in a harmful way.
* Visual treatment remains lightweight and uses the locked primary blue for active state.

---

# 6. MOBILE DRAWER

Requirements:

* Opens from the top-bar menu control
* Uses the same navigation configuration as desktop
* Scrollable when needed
* Closes after navigation
* Keyboard accessible
* Focus managed appropriately
* Backdrop available where appropriate
* Escape closes the drawer
* Body scroll locked while open

Do not create a separate mobile navigation information architecture.

---

# 7. TOP BAR

Desktop structure:

```text
Business Switcher · Search · Notifications · User
```

Mobile priority:

```text
Menu · Sellora · User
```

Search and notifications are affordances only until backend capabilities exist.

Where functionality is not implemented:

* use disabled or non-operational placeholder behavior
* do not invent fake search results
* do not invent fake notifications

---

# 8. BUSINESS SWITCHER

Sellora supports users belonging to multiple businesses.

UI states:

### Single business

```text
My Business ▼
```

### Multiple businesses

```text
ABC Traders ▼
```

Dropdown concept:

```text
Businesses

ABC Traders
XYZ Store
My New Shop

+ Add Business
```

Rules:

* Frontend may display the currently selected business for presentation.
* Frontend `business_id` is never authorization.
* Do not invent business-switching API endpoints in the shell phase.
* Do not implement Add Business / onboarding in the shell phase.
* Backend BusinessContext and membership checks remain authoritative.

---

# 9. USER MENU

Structure:

```text
User name
user@example.com

Profile
Settings
Sign out
```

Rules:

* Only wire functionality that already exists.
* Do not invent profile APIs.
* Do not create fake authentication behavior.

---

# 10. PAGE COMPOSITION

Every major workspace page should use:

* Breadcrumbs where depth requires them
* Shared PageHeader
* Shared ContentContainer

PageHeader supports:

* title
* description
* breadcrumbs
* primary action
* secondary actions

Breadcrumb examples:

```text
Products
```

```text
Products / Product Details
```

Do not expose internal IDs unless a future feature explicitly requires them.

---

# 11. CONTENT WIDTH

Workspace content uses a shared ContentContainer.

Do not hard-code arbitrary maximum widths throughout pages.

Controlled width variants may exist when genuinely necessary. Do not over-engineer.

---

# 12. CONCEPTUAL WORKSPACE ROUTES

```text
/
/dashboard
/sales
/orders
/products
/products/:id
/categories
/inventory
/purchases
/purchases/:id
/suppliers
/customers
/expenses
/reports
/conversations
/settings
```

Rules:

* Root resolves into the workspace/dashboard experience without bypassing authentication/security architecture.
* Routes are centralized.
* Placeholder pages validate shell composition only.
* `/conversations` preserves existing Sales Proof behavior.

---

# 13. DASHBOARD SHELL

The dashboard may contain structural placeholders for:

```text
Today's Sales
Gross Profit
Expenses
Orders

Sales Overview
Recent Sales
Attention Needed
```

Rules:

* Do not insert fake business numbers.
* Use empty/loading/placeholder states.
* Future dashboard values must come from the authoritative backend.

---

# 14. AUTHENTICATION AND SESSION PREPARATION

### Authenticated user

Show workspace.

### Unauthenticated user

Do not expose business workspace functionality.

### Session expiry

The frontend must have a clean place where future authentication/session handling can redirect the user appropriately.

Rules:

* Do not invent a complete login system in the shell phase if one does not already exist.
* Do not create fake session state.
* Establish an appropriate boundary/placeholder rather than fake authentication.

---

# 15. ERROR AND EMPTY EXPERIENCES

## 15.1 Application error boundary

User-facing errors must be:

* understandable
* actionable where possible
* free of stack traces
* free of SQL errors
* free of provider internals

## 15.2 Not found

Workspace 404 example:

```text
Page not found

The page you're looking for doesn't exist.

[Back to Dashboard]
```

---

# 16. AI AND TRANSACTION UI BOUNDARIES

Aligned with SELLORA_BUSINESS_RULES_V1:

* AI is not the system of record.
* AI Suggestion ≠ Sale.
* AI Proposal ≠ Confirmed Transaction.
* UI must not confirm sales, mutate inventory/finance, or bypass auth.

Visual hierarchy for AI-assisted transactions may exist in the Design System, but confirmation remains an application concern.

---

# 17. WHAT THIS DOCUMENT DOES NOT LOCK

Do not invent from this document:

* roles / permission matrix
* business statuses
* product / inventory / COGS rules
* sales / purchasing / return / cancellation lifecycles
* discounts / taxes
* order confirmation details
* human handover product details

Those remain governed by SELLORA_BUSINESS_RULES_V1 and future locked rule versions.

---

# 18. RELATIONSHIP TO OTHER LOCKED DOCUMENTS

* `SELLORA_BUSINESS_RULES_V1` — business and security authority
* `SELLORA_DESIGN_SYSTEM_V1` (current locked revision 1.1) — visual, component, and reusable page-pattern authority
* This document — workspace IA, shell, and interaction architecture authority

The design system may define reusable visual and interaction patterns. It must not contradict or silently replace this document’s shell composition, navigation IA, or workspace interaction rules. `SELLORA_UI_DESIGN_SYSTEM_V1` is a retired draft and is not authoritative.

---

**End of SELLORA_UI_UX_ARCHITECTURE_V1**

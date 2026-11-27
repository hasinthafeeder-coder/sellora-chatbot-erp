# SELLORA — DESIGN SYSTEM V1

**Product:** Sellora by FeederDigital  
**Document status:** LOCKED  
**Version:** 1.1  
**Purpose:** Authoritative design-system baseline for Sellora UI primitives, tokens, page patterns, and workspace chrome.

---

# 0. VERSION HISTORY

| Version | Status | Summary |
| --- | --- | --- |
| 1.0 | Locked baseline | Visual tokens, foundation component inventory, shell visual rules, accessibility baseline, blue primary. |
| 1.1 | Locked (current) | Additive patterns from the retired draft `SELLORA_UI_DESIGN_SYSTEM_V1`: concrete token values aligned with `resources/css/app.css`, form/table conventions, standard page patterns, loading/empty/error/success states, responsive and accessibility acceptance criteria, platform-admin UI boundaries. Primary brand color remains locked blue (`#2563eb`). Deep teal proposed in that draft is **not** adopted. |

Versioning follows the repository convention used by `SELLORA_BUSINESS_RULES_V1` and AD-008: significant locked-rule changes create `V1.1` / `V1.2` / `V2.0` rather than silently rewriting history. This file remains the single canonical design-system document; the version number in the header identifies the current locked revision.

---

# 1. DOCUMENT AUTHORITY

This document is the authoritative source for Sellora design-system rules currently locked.

Future implementation tasks must:

1. Follow these tokens and component rules exactly.
2. Extend the design system when a required primitive is missing.
3. Never introduce one-off colors, typography, radii, shadows, buttons, or alerts to work around gaps.
4. Keep domain business rules out of generic UI components.
5. Not contradict `SELLORA_UI_UX_ARCHITECTURE_V1` for shell composition, navigation IA, or workspace interaction architecture.

This document is a specification, not an implementation note. It does not claim that every screen fully conforms, nor that regression coverage for these rules is complete.

## 1.1 Relationship to other documents

| Document | Role |
| --- | --- |
| `SELLORA_BUSINESS_RULES_V1` | Business and security authority. UI must preserve these rules. |
| `SELLORA_UI_UX_ARCHITECTURE_V1` | Workspace IA, shell composition, and interaction architecture authority. Design-system patterns compose inside that shell; they do not replace it. |
| This document | Visual, token, component, and reusable page-pattern authority. |
| `SELLORA_UI_DESIGN_SYSTEM_V1` | **Retired / superseded draft.** Non-authoritative. Historical companion only. |
| `docs/DECISIONS.md` / `docs/ARCHITECTURE.md` / `docs/README.md` | Architecture context, including the implemented frontend stack. |

## 1.2 Does not modify

This document does **not** change, weaken, or reinterpret:

* `SELLORA_BUSINESS_RULES_V1` (tenancy, money, AI boundaries, inventory ownership, soft-deactivate, unlocked §32 items)
* Locked shell / navigation rules in `SELLORA_UI_UX_ARCHITECTURE_V1`

## 1.3 Implementation stack note (current repository)

Observed product UI presentation layer (evidence: `package.json`, `vite.config.js`, `resources/views/**`, `resources/css/app.css`, `resources/js/app.js`):

* Laravel Blade layouts and components
* Alpine.js for local interaction only
* Tailwind CSS v4 via Vite
* REST JSON chat API used by the Conversations Blade UI (`/api/chat/*`)

This design system is stack-agnostic for tokens and patterns. It does **not** require React, TypeScript, or a SPA. Frontend architecture authority for the current stack is recorded in `docs/DECISIONS.md` (AD-009) and `docs/ARCHITECTURE.md`.

---

# 2. DESIGN INTENT

Sellora’s visual language is:

* professional
* calm
* lightweight
* business-first
* blue-primary

Avoid:

* excessive decoration
* heavy shadows as primary hierarchy
* playful or consumer-social styling for the business workspace
* arbitrary one-off component styles
* glow effects or invented alternate brand palettes

**Primary brand color is locked blue.** Do not replace blue with teal or introduce an alternative primary brand color unless a future versioned design-system document explicitly unlocks that change after product-owner approval.

---

# 3. TYPOGRAPHY

## 3.1 Font family

Primary UI font:

```text
Plus Jakarta Sans
```

Fallback:

```text
ui-sans-serif, system-ui, sans-serif
```

## 3.2 Type roles

| Role | Size / line-height | Weight | Usage |
| --- | --- | --- | --- |
| Page title | 1.5rem / 2rem | 600 | Major workspace page headings; tight tracking |
| Section heading | 1.125rem / 1.75rem | 600 | In-page section titles |
| Card heading | 0.9375rem / 1.375rem | 600 | Card / panel titles |
| Body | 0.875rem / 1.5rem | 400 | Default readable copy |
| Label | 0.8125rem / 1.25rem | 500 | Field labels and compact labels |
| Helper | 0.75rem / 1.125rem | 400 | Supporting / muted helper text |
| Table | 0.8125rem / 1.25rem | 400 | Tabular cell text |

Financial figures use tabular numbers and restrained weight for scanability.

---

# 4. COLOR SYSTEM

## 4.1 Primary (brand) — locked blue

Locked blue primary scale (interactive default `600` = `#2563eb`):

```text
50  #eff6ff
100 #dbeafe
200 #bfdbfe
300 #93c5fd
400 #60a5fa
500 #3b82f6
600 #2563eb
700 #1d4ed8
800 #1e40af
900 #1e3a8a
```

* Primary interactive default: `600` (`#2563eb`)
* Stronger press / active: `700`–`800`
* Quiet tint surfaces (active nav, soft chips): `50` with text `700`

## 4.2 Neutral / secondary

Slate-based secondary scale for text, borders, and quiet surfaces:

```text
50  #f8fafc
100 #f1f5f9
200 #e2e8f0
300 #cbd5e1
400 #94a3b8
500 #64748b
600 #475569
700 #334155
800 #1e293b
900 #0f172a
```

## 4.3 Semantic surfaces

| Token | Value | Role |
| --- | --- | --- |
| background | `#f8fafc` | App canvas |
| surface | `#ffffff` | Panels, cards, chrome |
| surface-raised | `#ffffff` | Elevated panels when needed |
| border | `#e2e8f0` | Default dividers and outlines |
| border-strong | `#cbd5e1` | Hover / emphasis borders |
| foreground | `#0f172a` | Primary text |
| muted | `#64748b` | Secondary text |
| inverse | `#ffffff` | Text on solid primary/danger |

## 4.4 Status

| Status | Text / icon | Background | Border |
| --- | --- | --- | --- |
| success | `#059669` | `#ecfdf5` | `#a7f3d0` |
| warning | `#d97706` | `#fffbeb` | `#fde68a` |
| danger | `#dc2626` | `#fef2f2` | `#fecaca` |
| info | `#0284c7` | `#f0f9ff` | `#bae6fd` |

## 4.5 AI accent

AI affordances use a subtle indigo accent distinct from confirmed business success states:

```text
ai         #6366f1
ai-bg      #eef2ff
ai-border  #c7d2fe
```

## 4.6 AI transaction visual hierarchy

Visual states may include:

| Visual state | Color cue |
| --- | --- |
| suggestion | `#6366f1` |
| proposed | `#0284c7` |
| validated | `#0891b2` |
| awaiting confirmation | `#d97706` |
| confirmed | `#059669` |

These are visual semantics only. They do not authorize business confirmation.

---

# 5. RADIUS

Default control/card radius family is approximately 8–12px:

```text
sm    0.375rem
md    0.5rem
lg    0.75rem
xl    1rem
full  9999px   (badges / pills only where the pattern requires)
```

Do not invent new radius styles in feature code.

---

# 6. ELEVATION

Prefer border + surface separation over heavy shadow stacks.

Allowed elevation tokens:

```text
shadow-sm  0 1px 2px 0 rgb(15 23 42 / 0.04)
shadow-md  0 4px 12px -2px rgb(15 23 42 / 0.08)
shadow-lg  0 12px 24px -4px rgb(15 23 42 / 0.12)
```

Use sparingly for overlays, drawers, menus, and toasts.

---

# 7. SPACING AND LAYOUT TOKENS

Spacing scale (4px base):

```text
0   0
1   0.25rem
2   0.5rem
3   0.75rem
4   1rem
5   1.25rem
6   1.5rem
8   2rem
10  2.5rem
12  3rem
16  4rem
```

Locked layout measures:

```text
sidebar width            16rem
sidebar collapsed width  4.5rem
top bar height           3.5rem
```

Spacing must remain consistent with the locked spacing system used by shell and primitives.

Content uses a shared ContentContainer. Width variants may exist when necessary:

* `default` — readable workspace width
* `narrow` — focused forms / detail
* `full` — edge-to-edge only when a module genuinely requires it

Do not hard-code arbitrary max-widths throughout pages.

Shell composition (sidebar, top bar, breadcrumbs, page header) is defined by `SELLORA_UI_UX_ARCHITECTURE_V1`. This document only supplies visual tokens and chrome treatments for that shell.

---

# 8. MOTION

Motion is purposeful and short:

```text
fast    120ms
normal  200ms
ease    cubic-bezier(0.4, 0, 0.2, 1)
```

Respect `prefers-reduced-motion` by minimizing or neutralizing non-essential animation.

---

# 9. ICONOGRAPHY

Use a consistent icon set across navigation and chrome.

Rules:

* Icons support labels; they do not replace accessibility text.
* Collapsed navigation retains accessible names.
* Do not mix unrelated icon styles.

---

# 10. BORDERS AND FOCUS

## 10.1 Borders

* Default control/panel border: `border` token, 1px solid
* Stronger hover border: `border-strong`
* Invalid controls: `danger` border
* Prefer border + surface separation for hierarchy

## 10.2 Focus states

* Visible focus rings are required for keyboard users
* Default focus treatment: 2px solid primary interactive color (`#2563eb`), with offset appropriate to the control
* Invalid fields may use danger-colored focus outline
* Do not remove focus styles without an equally visible replacement
* `:focus-visible` preferred over always-on `:focus` where supported

---

# 11. BREAKPOINTS

Semantic breakpoints (align with common Tailwind defaults unless a project override is later locked):

```text
sm   640px    larger phones / small tablets
md   768px    tablets
lg  1024px    desktop shell (persistent sidebar threshold)
xl  1280px    wide dashboards / multi-column layouts
```

Observed workspace shell uses the large-desktop (`lg`) threshold for persistent sidebar versus mobile drawer, consistent with `SELLORA_UI_UX_ARCHITECTURE_V1`.

---

# 12. COMPONENT INVENTORY (FOUNDATION)

The foundation includes reusable primitives in these families:

## 12.1 UI primitives

* Button
* Badge
* Card
* StatCard
* Money
* Dialog / ConfirmDialog
* AI indicator / AI transaction state badge

## 12.2 Forms

* Input / TextInput
* Search input
* Select
* Textarea
* Checkbox
* Toggle
* FormField
* FormSection

## 12.3 Tables

* DataTable (tables may scroll horizontally)
* Table header / row / cell / actions patterns as shared composition pieces

## 12.4 Feedback

* Alert
* Toast
* LoadingState
* Skeleton
* EmptyState
* ErrorState

## 12.5 Layout / shell

* AppShell
* Sidebar
* TopBar
* BusinessSwitcher
* UserMenu
* Breadcrumbs
* PageHeader
* ContentContainer
* Section

Feature modules must compose these primitives rather than inventing parallel controls.

---

# 13. BUTTON VARIANTS

Locked variants:

| Variant | Use |
| --- | --- |
| primary | Main call to action |
| secondary | Secondary actions with border/surface |
| ghost | Low-emphasis inline actions |
| danger | Destructive actions |
| icon | Icon-only controls (requires accessible name) |

Sizes:

| Size | Typical use |
| --- | --- |
| sm | Compact table / dense toolbars |
| md | Default |
| lg | Emphasized form submit / empty-state CTA |

Required states: default, hover, active/pressed, focus-visible, disabled, loading (`aria-busy` when applicable).

Rules:

* Disabled and loading states must remain visually clear and accessible
* Loading buttons should not lose their accessible name
* Destructive actions that need confirmation use a dialog pattern, not an unlabeled icon alone

---

# 14. FORM CONTROLS, VALIDATION AND ERRORS

## 14.1 Field anatomy

Each field should support:

* Label (visible, associated with control)
* Required indicator that is not color-only (visible marker + accessible text)
* Helper text (optional)
* Inline error text (optional, replaces or outranks helper while invalid)
* Disabled / read-only presentation when the domain forbids edits

## 14.2 Validation presentation

* Client presentation may highlight invalid fields, but **server/domain validation remains authoritative**
* Invalid controls use danger border and `aria-invalid="true"` when invalid
* Error messages use `role="alert"` (or equivalent live announcement pattern) and safe, non-technical copy
* Do not surface stack traces, SQL, provider internals, or secrets

## 14.3 Business-safe form rules

* Purchase cost and selling price are distinct fields conceptually; UI must not conflate them
* Stock quantity must not be mutated from catalog forms when inventory domain ownership forbids it; use read-only presentation and inventory workflows instead
* Soft-deactivated master data should be presented as inactive/deactivated, not as hard-delete UX invented by the UI
* Money inputs/display must preserve fixed decimal precision expectations; no float-looking free invention beyond approved currency rules from `SELLORA_BUSINESS_RULES_V1`

---

# 15. TABLES, SEARCH, FILTERS, SORTING AND PAGINATION

## 15.1 Data table shell

* Surface container with border and radius
* Horizontal scroll allowed for wide tables (no accidental page-level horizontal scroll)
* Loading, empty, and populated states inside the same shell
* Optional footer region for pagination

## 15.2 Columns and actions

* Primary identity column may link to detail/edit
* Status uses badges
* Row actions use ghost/sm buttons or a shared table-actions pattern
* Do not expose internal IDs unless a future feature explicitly requires them

## 15.3 Search

* Search is an explicit control above the table (labelled, including sr-only label when visually implied by placeholder)
* Placeholder text describes searchable fields without promising unimplemented capabilities
* Empty search results use a distinct empty message from “no records exist yet” when the query is non-empty

## 15.4 Filters and sorting

* Filters and sort controls must be shared patterns when introduced
* Do not invent filter semantics that imply unlocked business statuses
* Sort indicators must be keyboard accessible and convey state to assistive tech
* Exact shared sort/filter component APIs may be extended when first needed; do not invent per-page widgets

## 15.5 Pagination

* Pagination belongs in the table footer region
* Preserve query parameters (search/filters) across pages
* Disabled prev/next states must be clear
* Do not paginate in ways that leak cross-business records (server scoping remains authoritative)

---

# 16. CARDS, BADGES, ALERTS, DIALOGS, TOASTS AND STATES

## 16.1 Cards

* Cards are bordered surface containers for grouped content
* Prefer simple border + surface; avoid heavy shadow on resting cards
* Stat cards may show title, value slot, and supporting text
* Do not put fake business numbers in dashboard cards; use skeleton/empty/placeholder states until authoritative data exists

## 16.2 Badges

Tones: neutral, primary, success, warning, danger, info.

Badges communicate status labels only. They do not authorize transitions.

## 16.3 Alerts

Inline alerts support tones: neutral, success, warning, danger, info.

Use for persistent in-page messages. Keep copy actionable and safe.

## 16.4 Dialogs

* Explicit title
* Optional description
* Modal treatment with backdrop
* Escape closes when appropriate
* Focus managed on open; restore on close
* Destructive confirmation uses danger primary action in the footer
* Dialogs must not bypass server authorization by “confirming” forbidden actions in the UI alone

## 16.5 Toasts

* Transient status messages (success/danger/warning/info)
* Dismissible with accessible dismiss control
* Do not rely on toast alone for critical errors that block a workflow

## 16.6 Loading, skeleton, empty, error, success

| State | Purpose |
| --- | --- |
| LoadingState | Explicit busy message for a region |
| Skeleton | Placeholder shape while awaiting authoritative data |
| EmptyState | No data yet / nothing matches; optional CTA |
| ErrorState | Recoverable region failure with safe copy |
| Success | Confirmation of a completed user action (toast or inline alert); never invents business confirmation the domain did not perform |

Rules:

* No fake KPIs
* No fake notifications or fake search results
* User-facing errors omit stack traces, SQL, and provider internals

---

# 17. SHELL VISUAL RULES

Aligned with `SELLORA_UI_UX_ARCHITECTURE_V1` (IA and composition authority):

* Active navigation uses quiet primary-tint treatment (`primary-50` / `primary-700`), not loud decoration.
* Top bar and sidebar use surface + border separation.
* Mobile drawer uses backdrop + elevated panel; Escape closes; body scroll locks while open.
* Search and notifications may appear as disabled/placeholder affordances until real capabilities exist.
* Do not manufacture fake notifications or fake search results in production UI.
* Frontend may display the current business for presentation only; client-supplied `business_id` is never authorization.
* Business switching must be server-checked.
* User menu only wires functionality that exists.

Shared page header supports: title, description, breadcrumbs when depth requires them, primary action, secondary actions.

---

# 18. PLATFORM-ADMIN UI BOUNDARIES

Platform administration uses a **separate layout** from the tenant business workspace.

Requirements:

* Distinct visual framing/header so operators know they are in system administration, not a tenant workspace
* No tenant workspace sidebar IA reused as if admin were “just another business module”
* Admin navigation stays minimal and task-focused (directory/ops tools that actually exist)
* Sign-out / session controls remain available
* Platform-admin is not a substitute for business membership authorization
* Admin views must not casually expose tenant catalog, conversations, credentials, or operational secrets beyond the explicitly authorized admin purpose
* Do not invent admin roles/permission matrices beyond what business rules have locked
* Do not blend admin and tenant primary navigation into one ambiguous menu

Admin may share the same design tokens and primitives for consistency, but must keep layout/IA boundaries distinct.

---

# 19. STANDARD PAGE PATTERNS

These patterns are reusable visual/interaction compositions. Navigation labels, route concepts, and shell structure remain governed by `SELLORA_UI_UX_ARCHITECTURE_V1`. Do not invent unlocked business workflows from these patterns.

## 19.1 List pattern

```text
PageHeader (title, description, primary create action)
Search / filters
DataTable (loading | empty | rows)
Pagination footer
```

## 19.2 Create / edit pattern

```text
PageHeader (title, description, secondary back/cancel as needed)
Form sections
Primary submit + secondary cancel
Validation errors inline + optional page-level alert
```

Rules:

* Edit screens may show read-only authoritative fields the domain forbids changing
* Destructive deactivate actions are explicit and confirmable
* Do not present hard-delete as the default for historically referenced master data

## 19.3 Detail pattern

```text
PageHeader (title, status badge, primary/secondary actions)
Summary sections / cards
Related tables or activity regions as needed
```

Detail pages present domain state; they do not invent lifecycle transitions not locked in business rules.

## 19.4 Dashboard pattern

```text
PageHeader
KPI stat row (skeleton/empty until authoritative data)
Sections: Sales Overview, Recent Sales, Attention Needed (or equivalents from UX architecture)
```

No fabricated business numbers.

## 19.5 Settings pattern

```text
PageHeader
Narrow content width preferred
Form sections for mutable settings
Read-only display for immutable business configuration fields
```

UI must not invent currency/timezone/multi-currency controls beyond locked defaults and authoritative configuration.

## 19.6 Conversation pattern

```text
PageHeader
AI indicator (visual only)
Conversation transcript region
Composer / safe error region
```

Rules:

* Preserve AI Sales Proof / conversation boundaries from business rules
* AI messages are not confirmations
* Safe provider errors only
* Human handover product details remain unlocked — do not invent handover UX beyond existing stubs/docs

---

# 20. RESPONSIVE REQUIREMENTS

## 20.1 Desktop (≥ lg)

* Persistent sidebar
* Full top bar composition (business switcher, placeholders, user menu)
* Multi-column dashboard grids allowed

## 20.2 Tablet

* Usable navigation (drawer or condensed shell without breakage)
* Sensible reduced content width
* Tables may scroll horizontally inside their container

## 20.3 Mobile

* Sidebar becomes a drawer from the top-bar menu control
* Compact top bar: menu control, brand, user affordance
* Content fills the viewport
* No accidental page-level horizontal scrolling
* Touch targets remain usable; dense tables rely on horizontal scroll regions

---

# 21. MONEY AND NUMERIC DISPLAY

* Money display must respect fixed-precision business rules from `SELLORA_BUSINESS_RULES_V1`.
* Default currency context is LKR unless the authoritative business configuration supplies otherwise.
* UI formatting helpers must not invent multi-currency systems.

---

# 22. ACCESSIBILITY REQUIREMENTS

Baseline (V1):

1. Visible focus styles on interactive controls (primary focus treatment)
2. Icon-only controls have accessible names
3. Labels associated with inputs; required state announced
4. Errors announced and associated with fields where practical
5. Dialogs and mobile drawer: keyboard operable, Escape handling, focus management
6. Collapsed navigation does not remove meaningful accessible names
7. Color is not the only channel for status (badges/text accompany color)
8. Respect `prefers-reduced-motion`
9. User-facing errors remain non-technical and safe
10. Do not rely on placeholder text as the only label

Target reference level for future hardening: WCAG 2.2 AA intent for workspace flows. Exact audit tooling and compliance certification are **not claimed** by this document.

---

# 23. TENANT ISOLATION, AUTHORIZATION AND BUSINESS-LOGIC PRESERVATION

UI requirements that preserve `SELLORA_BUSINESS_RULES_V1`:

1. **Multi-business isolation** — never treat client/AI business IDs as authorization. Server resolves User → active membership → BusinessContext → resource.
2. **UI is not source of truth** — authorization, price, stock, finance, and sale confirmation remain server/domain concerns.
3. **AI proposals only** — UI may render suggestions/states; UI must not confirm sales, mutate inventory/finance, or bypass auth.
4. **Money** — fixed-precision presentation; purchase cost ≠ selling price; preserve historical sale values; default currency context `LKR`.
5. **Product ≠ inventory** — stock changes only through auditable inventory domain pathways.
6. **Soft-deactivate** — referenced master data uses deactivate/inactive patterns, not invented hard-delete cascades.
7. **Thin UI** — controllers/domain services own business logic; components stay presentational/compositional.
8. **No unlocked inventions** — roles matrix, taxes, discounts, COGS method, sales/return/cancel lifecycles, order confirmation, and human handover details remain out of scope until locked elsewhere.

---

# 24. UI ACCEPTANCE CRITERIA

A UI change conforms to this design system when:

1. It uses approved tokens/primitives or an approved extension (§25)
2. It follows the correct shell (tenant vs platform-admin)
3. It matches the relevant page pattern where applicable
4. It preserves tenancy/authorization/AI/money/inventory boundaries in §23
5. Interactive states (focus, disabled, loading, invalid) are present and accessible
6. Empty/loading/error states do not fabricate business data
7. Responsive behavior meets §20
8. Copy does not claim unimplemented capabilities
9. It does not contradict `SELLORA_UI_UX_ARCHITECTURE_V1`

Expected verification layers belong to future implementation/QA tasks — this document does not assert those tests have been executed.

---

# 25. EXTENSION RULE

If a required primitive, token, or pattern is missing:

1. Extend this document (or a versioned successor) with the new primitive/token.
2. Reuse existing tokens and composition patterns.
3. Add a shared component in the shared UI layer — not a one-off styled block inside a feature page.
4. Do not introduce parallel color palettes, type scales, button systems, or alert styles.
5. Do not encode domain business rules inside generic primitives (keep them presentational).
6. If a change would alter a locked rule, create a new document version (`V1.2+` / `V2.0`) rather than silently editing history after lock.

### Anti-patterns

* Hard-coded hex colors in feature templates
* Ad-hoc shadow/radius values
* One-off cards that bypass shared Card/Empty/Alert primitives
* Mixing tenant workspace nav into platform-admin shell
* Using AI/success styling to imply a confirmed sale
* Replacing locked blue primary with teal or another brand palette without a versioned PO-approved change

---

# 26. THEME DIRECTION

V1 locks a light theme as the default product theme.

Semantic CSS variables are structured so a future dark theme can override token values without rewriting components. Dark theme itself is not unlocked by this document.

---

# 27. VERSIONING

This document is:

**SELLORA_DESIGN_SYSTEM_V1** (current locked revision: **1.1**)

Future changes must create:

```text
V1.2
...
V2.0
```

according to the significance of the change.

Implementation work must identify which locked revision it follows.

---

# 28. RELATIONSHIP TO OTHER LOCKED DOCUMENTS

* `SELLORA_BUSINESS_RULES_V1` — business and security authority
* `SELLORA_UI_UX_ARCHITECTURE_V1` — workspace IA and interaction architecture
* This document — visual, component, and reusable page-pattern authority
* `SELLORA_UI_DESIGN_SYSTEM_V1` — retired draft; see that file’s supersession notice

---

**End of SELLORA_DESIGN_SYSTEM_V1 (version 1.1)**

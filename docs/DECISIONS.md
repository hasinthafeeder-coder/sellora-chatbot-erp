# Architecture decisions

Significant decisions made during foundation setup.

## AD-001 — Modular monolith, not microservices

**Decision:** Keep Sellora as a single Laravel application with domain folders.

**Why:** Faster delivery for the AI Sales Proof, simpler local development, and clearer ownership for a small team. Microservices can be reconsidered after product-market proof, not before.

## AD-002 — REST API + React SPA (not Inertia) — HISTORICAL

**Status:** Partially superseded. See **AD-009** for the current product UI presentation decision. The REST JSON API requirement below remains in force where APIs exist (notably chat).

**Original decision:** Use Laravel REST JSON endpoints and a React/TypeScript SPA.

**Original why:** The product brief requires a REST JSON API. A SPA keeps the chatbot UI and future operator tools flexible without coupling page rendering to Laravel views beyond a thin shell.

**Supersession note:** The React/TypeScript SPA presentation path was not carried forward as the implemented product workspace UI. AD-002 is retained for traceability and must not be silently deleted or rewritten. Current UI stack authority is **AD-009**.

## AD-003 — Gemini only, behind an internal interface

**Decision:** Implement `AIProviderInterface` with a single `GeminiProvider` calling Gemini's Interactions API (`gemini-3.6-flash` via config). Conversation code depends on the interface; Gemini HTTP details stay inside the provider. Application DB remains conversation source of truth (`store=false`).

**Why:** Gemini is required for the first phase, but provider swap should not force a conversation-engine rewrite later. OpenAI and other providers are intentionally not implemented now.

## AD-004 — AI proposals must be validated by the application

**Decision:** AI output is a proposal only. Persistence happens through validated application services.

**Why:** Prevents invented stock, price, product, or delivery facts from becoming orders.

## AD-005 — Minimum schema for AI Sales Proof only

**Decision:** Migrate only `products`, `product_variants`, `conversations`, `messages`, `orders`, and `order_items` (plus Laravel defaults).

**Why:** Enough to ground chatbot experiments. ERP tables are deferred.

## AD-006 — Prompts live in versioned files

**Decision:** Store prompts under `resources/ai/prompts/{system,sales,extraction,handover}/` with version suffixes such as `_v1.md`.

**Why:** Prompts must be editable without touching controllers, and changes should be reviewable in git.

## AD-007 — Independent product from Feeder ERP

**Decision:** No Feeder ERP imports, databases, auth, or integrations.

**Why:** Sellora is a standalone product.

## AD-008 — Business rules V1 locked

**Decision:** Treat `docs/SELLORA_BUSINESS_RULES_V1.md` as the authoritative locked business-rule baseline. Do not invent unlocked rules (§32). Rule changes require a new document version (V1.1+), not silent edits.

**Why:** Architecture, API, UI, AI, and database work need a single non-negotiable source of truth for tenancy, money, AI boundaries, and domain ownership.

## AD-009 — Blade + Alpine workspace UI; REST retained for chat/API

**Decision:** The implemented product UI is a Laravel **Blade** workspace (layouts/components) with **Alpine.js** for local interaction, **Tailwind CSS v4**, and **Vite**. Do not introduce React, TypeScript, or another SPA framework as the product UI path unless a future ADR explicitly supersedes this decision.

REST JSON API boundaries remain where they exist — notably the chat API used by the Conversations UI (`/api/chat/*`, session-authenticated with active business context). Controllers stay thin; business logic remains in domain/application services.

**Supersedes:** AD-002’s React/TypeScript SPA presentation-layer decision only.  
**Does not supersede:** AD-002’s REST JSON API requirement for applicable API surfaces; AD-001 modular monolith; AD-008 business-rules authority.

**Evidence (repository current state):**

* `package.json` — `alpinejs`, `tailwindcss` v4, Vite; no React/TypeScript dependencies
* `vite.config.js` — inputs `resources/css/app.css`, `resources/js/app.js`
* `resources/views/**` — Blade layouts, tenant shell, platform-admin layout, module pages
* `resources/js/app.js` — Alpine components (shell, dialogs, sales-proof chat client)
* `routes/web.php` — workspace routes; chat API routes under `/api/chat/*` for the Blade Conversations UI

**Why:** Documentation must describe the implemented application, not an older AI Sales Proof plan that assumed a React SPA. Workspace chrome, catalog/ops pages, and conversations already ship as Blade + Alpine. Claiming a React SPA as current architecture is inaccurate and risks incorrect implementation tasks.

**Related UI authorities:**

* `docs/SELLORA_UI_UX_ARCHITECTURE_V1.md` — shell / IA (locked)
* `docs/SELLORA_DESIGN_SYSTEM_V1.md` — visual / component / page patterns (locked, revision 1.1)
* `docs/SELLORA_UI_DESIGN_SYSTEM_V1.md` — retired draft (non-authoritative)

## AD-010 — Design system single authority; draft UI design system retired

**Decision:** Keep `docs/SELLORA_DESIGN_SYSTEM_V1.md` as the sole canonical design-system document. Advance it to locked revision **1.1** by incorporating compatible additions from the retired draft `docs/SELLORA_UI_DESIGN_SYSTEM_V1.md`. Preserve locked blue primary `#2563eb`. Do not adopt the draft’s deep teal primary.

**Why:** Two competing design-system authorities create implementation drift. The draft’s teal proposal conflicted with the locked design system and current CSS tokens. Compatible pattern content (forms, tables, page patterns, states, a11y/responsive criteria, platform-admin boundaries) belongs in the canonical document via an explicit version bump, not a second locked file.

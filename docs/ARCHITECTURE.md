# Architecture

## Style: modular monolith

Sellora uses one deployable Laravel application with clear domain folders.

We do **not** use microservices in this phase.

```text
app/
├── Domain/
│   ├── AI/
│   ├── Conversations/
│   ├── Products/
│   └── Orders/
├── Http/
├── Jobs/
└── Support/
```

## Frontend / backend split (current state)

**Implemented product UI** (see AD-009):

- Laravel **Blade** layouts and components for the business workspace and platform-admin surfaces
- **Alpine.js** for local interaction only (not a domain layer or SPA)
- **Tailwind CSS v4** + **Vite** (`resources/css/app.css`, `resources/js/app.js`)
- Controllers stay thin; business logic lives in Domain services/actions

**REST / API boundaries that exist:**

- Chat REST JSON endpoints under `/api/chat/*` (used by the Conversations Blade UI; session + active business context)
- Other REST JSON surfaces as present in `routes/api.php` / related route files
- Backend remains authoritative for tenancy, authorization, price, stock, and finance

**Historical / not implemented as product UI:**

- AD-002 originally prescribed a React + TypeScript SPA. That presentation path is **not** the current implemented workspace UI. It is superseded for presentation by AD-009 and retained in `docs/DECISIONS.md` for traceability only.
- Do not treat older “React SPA” plan text as evidence that React is in the repository.

## Data ownership

The application/database is the source of truth.

Critical safety flow:

```text
Customer message
  → Gemini (via AIProviderInterface)
  → Structured proposal
  → Application validation
  → Business rules
  → Application service
  → Database
```

The AI may propose intents, products, variants, quantities, and customer fields.  
The AI must never write arbitrary database records.

## Infrastructure

Docker Compose provides:

- `app` — PHP-FPM Laravel app
- `nginx` — HTTP front door
- `postgres` — primary database
- `redis` — cache / sessions / queues
- `queue` — Laravel queue worker

## Current maturity

AI Sales Proof **v0.1** and subsequent workspace foundation include:

- Working chat API + Conversations UI (Blade + Alpine client calling `/api/chat/*`)
- `ConversationManager` turn orchestration
- `ProductKnowledgeService` grounded catalog context
- Gemini via `AIProviderInterface` (`GeminiProvider` → Interactions API, model `gemini-3.6-flash`)
- Seeded Women's Linen Dress TEST DATA
- Automated chatbot tests (Gemini mocked)
- Business workspace shell and shared UI primitives (Blade components; design tokens in CSS)

Still deferred or incomplete relative to full ERP ambitions: broader commerce lifecycles, social integrations, and unlocked business rules in `SELLORA_BUSINESS_RULES_V1` §32.

## UI documentation authorities

| Document | Authority |
| --- | --- |
| `docs/SELLORA_BUSINESS_RULES_V1.md` | Business and security |
| `docs/SELLORA_UI_UX_ARCHITECTURE_V1.md` | Workspace shell / IA |
| `docs/SELLORA_DESIGN_SYSTEM_V1.md` (rev 1.1) | Visual / components / page patterns |
| `docs/SELLORA_UI_DESIGN_SYSTEM_V1.md` | Retired draft — non-authoritative |

# Sellora

Sellora is an AI-powered social-commerce platform.

## Current phase

**Task 31 closed — tenant-secure business workspace in progress.** Status source: [SELLORA_DEVELOPMENT_BACKLOG_V1.md](SELLORA_DEVELOPMENT_BACKLOG_V1.md), summarized in [SELLORA_DEVELOPMENT_ROADMAP_V1.md](SELLORA_DEVELOPMENT_ROADMAP_V1.md) §7.1. Phases A–C are complete for the locked foundation scope. Phase D is partial: customers and draft/`proposed` orders are in place, and sales lifecycle principles LD-1 – LD-17 are locked (documentation only). Task 32 remains **Blocked** pending its implementation specification and explicit release. Confirmation, fulfilment, and delivery are not implemented. Confirmation validates and freezes an order and does not deduct stock.

Local setup for the workspace and chatbot follows. Social-media integrations, and business-rule topics still marked unresolved in [SELLORA_BUSINESS_RULES_V1.md](SELLORA_BUSINESS_RULES_V1.md) §32, remain out of scope.

Repository capabilities include the chatbot proof surface below. Catalog, inventory, suppliers, purchases, customers, draft orders, and expenses are recorded in the backlog and are not repeated here.

- Laravel modular monolith foundation
- Blade + Alpine.js + Tailwind CSS v4 workspace UI (Vite)
- Conversations UI calling the chat REST API
- PostgreSQL + Redis + Docker Compose layout
- Gemini-only AI provider abstraction
- Product / conversation schema + test catalog seed
- `ConversationManager` + `ProductKnowledgeService`
- Chat REST API (`/api/chat/*`)
- Versioned sales prompts

## Stack

| Layer | Choice |
| --- | --- |
| Backend | Laravel 13, PHP 8.3+ |
| API | REST JSON where applicable (notably chat) |
| Frontend | Laravel Blade, Alpine.js, Tailwind CSS v4, Vite |
| Database | PostgreSQL |
| Cache / queues | Redis + Laravel queues |
| AI | Gemini Interactions API (`gemini-3.6-flash`) behind `AIProviderInterface` |
| Infra | Docker, Docker Compose, Nginx |

Frontend presentation authority: [DECISIONS.md](DECISIONS.md) **AD-009** (supersedes AD-002’s React SPA path; REST retained).

## Sign in (local)

Sellora has two login surfaces on the same session guard:

| Role | URL | Dev seeder |
| --- | --- | --- |
| Tenant Owner (workspace) | [/sign-in](http://127.0.0.1:8000/sign-in) | `DevWorkspaceSeeder` → `dev@sellora.test` / `password` |
| System Admin (platform) | [/admin/sign-in](http://127.0.0.1:8000/admin/sign-in) | `DevPlatformAdminSeeder` → `admin@sellora.test` / `password` |

```bash
php artisan migrate
php artisan db:seed --class=DevWorkspaceSeeder
php artisan db:seed --class=DevPlatformAdminSeeder
```

Production / explicit Super Admin provisioning (no default password):

```bash
php artisan sellora:create-platform-admin your@email.com
```

Full steps: [LOCAL_AUTH_SETUP.md](LOCAL_AUTH_SETUP.md)

## Start the chatbot (local)

1. Copy and configure env:

```bash
cp .env.example .env
php artisan key:generate
```

2. Set a real Gemini key in `.env` (server-side only):

```env
GEMINI_API_KEY=your_key_here
```

3. Migrate, seed the Women's Linen Dress **TEST DATA**, and (for workspace UI) the dev account:

```bash
php artisan migrate --seed
php artisan db:seed --class=DevWorkspaceSeeder
```

4. Run API + Vite:

```bash
php artisan serve
npm run dev
```

5. Sign in at [http://127.0.0.1:8000/sign-in](http://127.0.0.1:8000/sign-in), open Conversations in the workspace, then send a message such as:

```text
black colour eka thiyenawada?
```

API health: [http://127.0.0.1:8000/api/health](http://127.0.0.1:8000/api/health)

Manual Gemini checklist: [chatbot/MANUAL_GEMINI_TEST.md](chatbot/MANUAL_GEMINI_TEST.md)

## Docker (optional)

```bash
docker compose up -d --build
docker compose exec app composer install
docker compose exec app php artisan migrate --seed
npm install
npm run dev
```

App: [http://localhost:8080](http://localhost:8080)

## Secrets

Never commit:

- `.env`
- Gemini API keys
- database passwords
- credential JSON files

Use `.env.example` as the only committed template. Real `GEMINI_API_KEY` values stay in local/environment secrets only. Never expose the key to frontend / Vite client environment variables.

## Tests

Automated suite mocks Gemini:

```bash
composer test:with-sqlite
```

Or, with SQLite PHP extensions enabled:

```bash
php artisan test
```

## Documentation

- [docs/SELLORA_BUSINESS_RULES_V1.md](SELLORA_BUSINESS_RULES_V1.md) — **LOCKED** business-rule baseline (Version **1.1**; identifier `SELLORA_BUSINESS_RULES_V1`)
- [docs/SELLORA_UI_UX_ARCHITECTURE_V1.md](SELLORA_UI_UX_ARCHITECTURE_V1.md) — **LOCKED** workspace UI/UX architecture
- [docs/SELLORA_DESIGN_SYSTEM_V1.md](SELLORA_DESIGN_SYSTEM_V1.md) — **LOCKED** design-system baseline (revision **1.1**)
- [docs/SELLORA_UI_DESIGN_SYSTEM_V1.md](SELLORA_UI_DESIGN_SYSTEM_V1.md) — **RETIRED** draft (non-authoritative; see design system 1.1)
- [docs/SELLORA_DEVELOPMENT_ROADMAP_V1.md](SELLORA_DEVELOPMENT_ROADMAP_V1.md) — **LOCKED** development roadmap (phases)
- [docs/SELLORA_DEVELOPMENT_BACKLOG_V1.md](SELLORA_DEVELOPMENT_BACKLOG_V1.md) — active development backlog (tasks + status)
- [docs/SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md](SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md) — Task 31 sales lifecycle addendum (**LOCKED** at business-principle level; implementation details deferred to the Task 32 specification)
- [docs/SELLORA_BILLING_ARCHITECTURE_V1.md](SELLORA_BILLING_ARCHITECTURE_V1.md) — **DRAFT** subscription / AI credits / payments (implementation gated)
- [docs/PROJECT_OVERVIEW.md](PROJECT_OVERVIEW.md)
- [docs/ARCHITECTURE.md](ARCHITECTURE.md)
- [docs/chatbot/CHATBOT_ARCHITECTURE.md](chatbot/CHATBOT_ARCHITECTURE.md)
- [docs/chatbot/CONVERSATION_ENGINE.md](chatbot/CONVERSATION_ENGINE.md)
- [docs/chatbot/MANUAL_GEMINI_TEST.md](chatbot/MANUAL_GEMINI_TEST.md)
- [docs/DECISIONS.md](DECISIONS.md)
- [docs/LOCAL_AUTH_SETUP.md](LOCAL_AUTH_SETUP.md) — local sign-in / dev account

## Independence

Sellora is a standalone product. It does not depend on Feeder ERP or any external ERP codebase.

# Sellora — SaaS Production Foundations V1

**Date:** 2026-12-03  
**Status:** Local implementation foundation (not a production release authorization)  
**Authority:** `SELLORA_BUSINESS_RULES_V1` · hybrid AI usage billing · Task 32 local release docs  

---

## 1. Audit summary (codebase reality)

### Stack (verified)

| Layer | Choice |
| --- | --- |
| Backend | Laravel 13 / PHP 8.3 modular monolith |
| UI | Blade + Alpine.js + Tailwind CSS v4 + Vite |
| DB | PostgreSQL (prod intent); SQLite in-memory tests |
| Cache / queue / session | Redis (Compose) |
| Auth | Session (`web` guard); no Sanctum |
| AI | Gemini via `AIProviderInterface` (server-side only) |
| Billing | Hybrid AI usage ledger (estimates); **no payment-provider checkout** |

### Existing ERP / AI modules (verified)

Businesses + memberships · catalog/variants · inventory movements · customers · suppliers · purchases · expenses · orders (confirm/fulfil/pay Task 32 local) · conversations/chatbot · Meta/WhatsApp webhooks · hybrid AI usage billing · platform admin directory.

### 1. Tenant isolation & RBAC

| Finding | Severity | Notes |
| --- | --- | --- |
| `BusinessContext` + `business.context` middleware + policies | Strong | Client/AI `business_id` is never authorization |
| Cross-tenant regressions covered by automated tests | Strong | Orders, chat, catalog, billing |
| Fine-grained roles (`owner` / `admin` / `member` matrix) | **Blocked** | `SELLORA_BUSINESS_RULES_V1` §32 — do not invent |
| Membership `role` column | Placeholder | Stored as infrastructure label (`member`); not used for permission decisions |
| Platform admin | Separate boundary | `users.is_platform_admin` + `platform.admin` middleware |
| Zero-business shell (post-`/register`) | Hardened | Dashboard empty state; nav hides tenant modules; search hidden; create-business CTA |

### 2. Auth, onboarding, billing, metering, rate limits, audit

| Area | Before this pass | After this pass |
| --- | --- | --- |
| Sign-in | Present (tenant + admin surfaces) | + IP `throttle:auth` |
| Self-serve signup | Missing | `/register` + audit event |
| First-business onboarding | Create-business empty state | + dashboard readiness checklist |
| Subscription payment webhooks | Not invented (billing architecture open) | Still **not** invented |
| AI usage metering | Hybrid ledger | Unchanged + hard-cap refuse on record |
| AI eligibility enforcement | Metered after Gemini call | Config-gated pre-flight + finite-allowance generation lock |
| Chat / OAuth / search rate limits | Present | Unchanged |
| Security audit trail | Ad-hoc logs only | `security_audit_events` append-only (PII/secret hygiene) |

### 3. Secrets / AI mutation safety

| Finding | Status |
| --- | --- |
| `.env` gitignored; secrets in `.env.example` empty | OK |
| Gemini / Meta / Feeder secrets server-side only | OK |
| AI proposes orders; staff confirm; stock at fulfilment | OK (locked) |
| AI cannot mark payments paid | OK |
| Destructive AI writes without confirmation | Not present for finance/inventory |

### 4. Hardening pass findings (launch readiness)

| Finding | Severity | Mitigation |
| --- | --- | --- |
| Concurrent AI turns near a hard cap (`extra_unit_rate=0`) could both pass unlocked pre-flight | High | `AiUsageEligibilityService::withGenerationEligibility` serializes finite-allowance generation under Cache lock + summary `lockForUpdate`; recording refuses hard-cap overage |
| Zero-business users still saw full sidebar / workspace search → `business.context` 403 | Medium | Navigation filtered; search gated; switcher CTA to create business |
| Register audit stored raw email | Low | Actor is `user_id`; metadata omits email/password; sanitizer blocks secrets/PII keys |

---

## 2. What was intentionally **not** implemented

These remain blocked or gated by product decisions:

1. **Role/permission matrix** (`owner` / `admin` / `member` enforcement) — §32 unlocked  
2. **Stripe / PayHere / any card checkout + webhooks** — billing architecture open; gateway not chosen  
3. **Prepaid AI credit packs / earliest-expiry consumption** — draft billing architecture  
4. **Subscription renewal pause / dunning** — hybrid doc remaining  
5. **Live outbound order lifecycle notifications** — Decision 12 kill-switch stays false  
6. **Email verification / invite-member UX** — not required for this foundation pass  

---

## 3. Manual operator checklist (production)

Complete these outside the app code before taking paying customers:

### Environment

- [ ] `APP_ENV=production`, `APP_DEBUG=false`, strong `APP_KEY`
- [ ] PostgreSQL + Redis credentials (never commit)
- [ ] Redis used for `CACHE_STORE` / `QUEUE_CONNECTION` / `SESSION_DRIVER` (finite-allowance AI locks need a real lock store — do not use `array` in production)
- [ ] `SESSION_SECURE_COOKIE=true` behind HTTPS
- [ ] `LOG_CHANNEL` / `LOG_LEVEL` appropriate for production (`stack` + stderr or daily; never log secrets)
- [ ] `GEMINI_API_KEY` set server-side only
- [ ] Meta: `META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN` if WhatsApp is live
- [ ] `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED=false` until separately authorized
- [ ] **`SELLORA_AI_ELIGIBILITY_ENFORCEMENT=true`** after Super Admin assigns plans to tenants

### Super Admin

- [ ] Create at least one active billing plan (included units + extra rate)
- [ ] Assign plans to each paying tenant business
- [ ] Create platform-admin user with `is_platform_admin=true` (never via public register)

### Tenant readiness

- [ ] Tenant signs up → lands on zero-business dashboard → creates business → adds catalog → approves knowledge → activates chatbot
- [ ] Dashboard checklist reaches complete (or remaining items understood)

### Ops

- [ ] Queue worker running for inbound webhook AI jobs (`php artisan queue:work redis` / `sellora-queue` systemd — see `DEPLOYMENT_RUNBOOK_V1.md`)
- [ ] Health checks: `GET /up` and `GET /api/health` return OK after deploy
- [ ] After each VPS update: `bash scripts/deploy/post-deploy-smoke.sh` (read-only; checks env kill-switches)
- [ ] `php artisan queue:failed` empty or understood; retry only after root-cause fix
- [ ] Follow `docs/DEPLOYMENT_RUNBOOK_V1.md` §6A for updating an existing Webmin/Virtualmin build
- [ ] Backups / restore drill (still operator-owned)
- [ ] Do **not** enable live Meta outbound or lifecycle notifications without separate approval
- [ ] Install one `* * * * * cd /home/sellora/app && php artisan schedule:run` cron entry for the `sellora` user (scheduled commands are registered in `routes/console.php`; see `DEPLOYMENT_RUNBOOK_V1.md` §2.5A)

### Verification commands (local / CI)

Prefer `composer test:with-sqlite` on Windows PHP builds that do not load `pdo_sqlite` by default (plain `php artisan test` fails with `could not find driver`).

```bash
composer test:with-sqlite -- --filter=BusinessCreationTest
composer test:with-sqlite -- --filter=RegistrationTest
composer test:with-sqlite -- --filter=AuthThrottleTest
composer test:with-sqlite -- --filter=AiUsageEligibilityTest
composer test:with-sqlite -- --filter=SecurityAuditEventsTest
composer test:with-sqlite -- --filter=AiUsageBillingTest
composer test:with-sqlite -- --filter=ChatTenantIsolationTest
```

---

## 3A. Local Development Setup & Verification Checklist

Use this before deployment work. Completing this checklist does **not** authorize production cutover.

### Local bootstrap

- [ ] Copy `.env.example` → `.env` and run `php artisan key:generate`
- [ ] Start Compose deps: `docker compose up -d postgres redis` (or full stack)
- [ ] Confirm `.env` matches Compose: `DB_CONNECTION=pgsql`, `CACHE_STORE=redis`, `QUEUE_CONNECTION=redis`, `SESSION_DRIVER=redis`
- [ ] Leave `SELLORA_AI_ELIGIBILITY_ENFORCEMENT=false` until Super Admin can assign plans
- [ ] Leave `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED=false` (no live outbound lifecycle notifications)
- [ ] Set `GEMINI_API_KEY` only when exercising live Gemini; never commit it
- [ ] Run migrations: `php artisan migrate`
- [ ] Optional queue worker for webhook AI jobs: `php artisan queue:work redis`

### Single-process local without Redis (dev only)

- [ ] `SESSION_DRIVER=file`, `CACHE_STORE=file`, `QUEUE_CONNECTION=sync`
- [ ] Keep `SELLORA_AI_ELIGIBILITY_ENFORCEMENT=false` (finite-allowance generation locks need Redis/file locks under multi-worker load; `array` is test-only)
- [ ] Do not pretend this mode is production-ready

### Local health / logging assumptions

- [ ] `GET /up` (Laravel health) responds
- [ ] `GET /api/health` returns JSON `{ status: ok, ... }`
- [ ] `LOG_CHANNEL=stack`, `LOG_LEVEL=debug` locally; never log API keys, tokens, or raw customer message bodies in new code
- [ ] Auth abuse: `throttle:auth` (10/min/IP) on sign-in / register / admin sign-in
- [ ] Chat abuse: `throttle:chat` via `AI_CHAT_RATE_LIMIT_PER_MINUTE` (default 20)
- [ ] Gemini timeouts/retries: `GEMINI_TIMEOUT` + `AI_GATEWAY_*` (retryable timeouts/5xx; auth/config failures never retried)

### Local functional smoke

- [ ] `/register` → zero-business dashboard shell → create business → tenant modules appear
- [ ] Cross-tenant switch / product access remains forbidden
- [ ] With enforcement on + hard-capped plan, AI pre-flight blocks without calling Gemini
- [ ] Security audit rows appear for register / login / business create (no email/password in metadata)

### Automated verification (this foundation)

```bash
# Windows PowerShell-safe (pipe filters must not go through cmd.exe via composer):
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit --filter 'BusinessCreationTest|RegistrationTest|AuthThrottleTest|AiUsageEligibilityTest|SecurityAuditEventsTest|AiUsageBillingTest|ChatTenantIsolationTest'

# Or per suite:
composer test:with-sqlite -- --filter=BusinessCreationTest
composer test:with-sqlite -- --filter=RegistrationTest
composer test:with-sqlite -- --filter=AuthThrottleTest
composer test:with-sqlite -- --filter=AiUsageEligibilityTest
composer test:with-sqlite -- --filter=SecurityAuditEventsTest
composer test:with-sqlite -- --filter=AiUsageBillingTest
composer test:with-sqlite -- --filter=ChatTenantIsolationTest
```

### Remaining **deployment-only** steps (not local-code work)

These stay outside the local code phase and require separate authorization:

1. Production `.env`: `APP_ENV=production`, `APP_DEBUG=false`, strong `APP_KEY`, HTTPS cookies
2. Managed PostgreSQL + Redis credentials; workers/schedulers as systemd (or equivalent)
3. `SELLORA_AI_ELIGIBILITY_ENFORCEMENT=true` **after** plans are assigned to tenants
4. Platform-admin bootstrap (never via public `/register`)
5. Live Meta / WhatsApp secrets and webhook URL cutover
6. Enabling any live outbound order-lifecycle notifications (`SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED`)
7. Payment-provider subscriptions/webhooks / prepaid credit packs (still intentionally not invented)
8. Role/permission matrix (`owner` / `admin` / `member`) — still §32 gated
9. Backups, restore drill, and production monitoring/alerting
10. Follow `docs/DEPLOYMENT_RUNBOOK_V1.md` §6A for VPS update (preflight → dry-run → deploy → post-deploy-smoke)
11. Keep `AI_CHAT_RATE_LIMIT_PER_MINUTE` set (default `20`); confirm after `.env` merges

---

## 4. Config reference

| Env | Default | Production recommendation |
| --- | --- | --- |
| `SELLORA_AI_ELIGIBILITY_ENFORCEMENT` | `false` | `true` once plans are assigned |
| `AI_CHAT_RATE_LIMIT_PER_MINUTE` | `20` | Keep or tighten per traffic |
| `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED` | `false` | Stay `false` until authorized |
| `CACHE_STORE` | `redis` in `.env.example` / Compose | `redis` (required for AI eligibility locks under load) |
| `QUEUE_CONNECTION` | `redis` in `.env.example` / Compose | `redis` + worker process |
| `GEMINI_TIMEOUT` / `AI_GATEWAY_*` | see `.env.example` | Keep timeouts under PHP max execution; retries bounded |

---

## 5. Security audit event catalogue (append-only)

| `event_type` | When |
| --- | --- |
| `auth.registered` | Public `/register` success |
| `auth.login_workspace` | Tenant sign-in |
| `auth.login_admin` | Platform admin sign-in |
| `auth.logout` | Sign-out |
| `business.created` | First/additional business create |
| `business.switched` / `business.switch_denied` | Context switch |
| `order.confirmed` | Staff order confirmation |
| `ai.eligibility_blocked` | Pre-flight AI pause under enforcement |

Metadata must never store passwords, tokens, API keys, raw message bodies, or emails/phones. Actor/tenant are `user_id` / `business_id`; request IP and truncated user-agent are stored on the row.

---

## 6. Conformance note

This foundation strengthens SaaS readiness **without** modifying locked business rules and **without** inventing §32 role matrices or payment-provider billing. Payment collection remains an explicit product/architecture decision.

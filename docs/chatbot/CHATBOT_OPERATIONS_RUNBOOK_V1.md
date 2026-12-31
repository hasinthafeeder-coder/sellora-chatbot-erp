# Sellora Chatbot — Operations Runbook

**Document type:** Deployment and operations reference (not business-rules authority)  
**Checked against code:** 2026-11-28  
**Authority:** `SELLORA_BUSINESS_RULES_V1` remains authoritative. Task 32 stays blocked.

## 1. Application runtime

1. Configure `.env` from `.env.example` (PostgreSQL primary; Redis for cache/session/queue in Compose).
2. `composer install` and `npm ci && npm run build` (or `npm run dev`).
3. `php artisan key:generate` when `APP_KEY` is empty.
4. `php artisan migrate` — never reset or truncate production data from this runbook.
5. Serve the app (`php artisan serve`, Docker Compose, or your process manager).

## 2. Queue workers (required for messaging)

Webhook HTTP acceptance must not run AI or outbound Graph calls inline.

| Job | Purpose |
| --- | --- |
| `ProcessPlatformWebhookEvent` | Durable Meta webhook processing + WhatsApp inbound AI path |
| `DispatchWhatsAppOutboundMessage` | WhatsApp Cloud API send after local `queued` persistence |

Run:

```bash
php artisan queue:work --sleep=1 --tries=5 --timeout=120
```

- Default connection: `QUEUE_CONNECTION` (`redis` in Compose / `.env.example`; `sync` in PHPUnit).
- Inbound AI retries: `META_WHATSAPP_INBOUND_AI_JOB_MAX_TRIES` + `META_WHATSAPP_INBOUND_AI_JOB_BACKOFF`.
- Ambiguous outbound (`submitted` without `wamid`) is marked `action_required` — workers must not blind-resend.
- A job must not be treated as successful when required processing failed; transient AI failures rethrow until final attempt.

## 3. Scheduler

The Laravel scheduler is required in production (one `schedule:run` cron entry — see `docs/DEPLOYMENT_RUNBOOK_V1.md` §2.5A). Chatbot-related entries: `ProcessDueConversationFollowUps` every 5 minutes (only businesses with follow-ups enabled). Failed/stuck Meta webhook events are **not** auto-retried by the scheduler; recover them with `php artisan sellora:retry-failed-platform-webhooks --dry-run`, then without `--dry-run`.

Billing reconciliation is **manual / on-demand**:

```bash
php artisan billing:reconcile-ai-usage
# Repair is opt-in and never rewrites the immutable ledger.
php artisan billing:reconcile-ai-usage --repair
```

## 4. AI provider (Gemini)

| Variable | Role |
| --- | --- |
| `GEMINI_API_KEY` | Server-side only |
| `GEMINI_MODEL` | Default `gemini-3.6-flash` |
| `GEMINI_TIMEOUT` / `GEMINI_CONNECT_TIMEOUT` | Request / connect timeouts (keep below PHP `max_execution_time`) |
| `GEMINI_EXTRACTION_TIMEOUT` | Post-reply order extraction timeout (best-effort) |
| `AI_GATEWAY_MAX_RETRIES` / `AI_GATEWAY_TOTAL_BUDGET_MS` | Bounded retries and wall-clock budget per generate() |
| `AI_GATEWAY_*` | Shared AI Gateway retry / backoff / Retry-After caps |

Automated tests mock the provider. Live credentials are not required for CI.

## 5. Meta / WhatsApp Cloud API

| Variable | Role |
| --- | --- |
| `META_APP_ID` / `META_APP_SECRET` | Optional OAuth + **required** webhook signature (server-only; never shown to tenants) |
| `META_WEBHOOK_VERIFY_TOKEN` | GET hub challenge |
| `META_OAUTH_REDIRECT_URI` | Must match Meta app settings when using OAuth |
| `META_GRAPH_VERSION` | Default `v21.0` |
| `META_WHATSAPP_EMBEDDED_SIGNUP_ENABLED` / `META_WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID` | Tech Provider Embedded Signup v4. Default off. |
| `META_WHATSAPP_SERVICE_WINDOW_HOURS` | Default 24 |
| `META_WHATSAPP_FALLBACK_TEMPLATE_NAME` / `_LANGUAGE` | Optional outside-window template |

### Tenant manual connection

1. Tenant opens `/chatbot/platforms/whatsapp_business`.
2. Pastes WABA ID, Phone Number ID, and access token from Meta Developer / WhatsApp Manager.
3. Sellora verifies assets via Graph, encrypts the token on `platform_connections`, and attempts WABA `subscribed_apps`.
4. Disconnect attempts WhatsApp `DELETE /{WABA_ID}/subscribed_apps` when a WABA ID and token are stored, then clears credentials and sets `outbound_enabled=false`; conversation history and billing ledger rows remain.
5. Queued outbound jobs re-check connection status before any Graph send.

Endpoints:

- Manual connect: `POST /chatbot/platforms/whatsapp_business/manual-connect`
- Embedded Signup: `POST /chatbot/platforms/whatsapp_business/embedded-signup`
- Webhook: `GET/POST /integrations/meta/webhook`
- Optional OAuth: `POST /integrations/meta/oauth/{platform}/start`, `GET /integrations/meta/oauth/callback`
- Deauthorize callback: `POST /integrations/meta/deauthorize` (Facebook Login for Business settings)
- Data deletion callback: `POST /integrations/meta/data-deletion` (returns confirmation JSON)
- Data deletion status: `GET /integrations/meta/data-deletion/{confirmationCode}`

Messenger and Instagram OAuth require `META_OAUTH_LIVE_ENABLED` and the per-platform flags. After authorization Sellora stores a long-lived Page token and attempts `POST /{PAGE_ID}/subscribed_apps`. Instagram webhook fields must also be subscribed on the Meta App Dashboard.

## 6. Production readiness gates

Do **not** claim production readiness until:

1. Migrations applied on PostgreSQL.
2. Queue workers running under supervision.
3. Meta app webhook + OAuth redirect verified with a real phone number.
4. Live inbound WhatsApp text → inbox → AI (when active) → outbound accepted.
5. Delivery/read status webhooks observed (accepted ≠ delivered).
6. Gemini key present and Shared AI Gateway health acceptable.
7. Tenant isolation re-checked on `/chatbot`, `/conversations`, `/chatbot/analytics`.

## 7. Logging safety

Never log API credentials, access tokens, raw prompts, or complete customer message bodies. Webhook / AI failure logs are redacted and truncated in code.

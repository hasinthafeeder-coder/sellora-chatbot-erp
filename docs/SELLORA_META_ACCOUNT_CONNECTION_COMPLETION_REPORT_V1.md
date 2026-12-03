# Sellora — Meta Account Connection & OAuth Onboarding Completion Report (V1)

**Date:** 2026-12-02 (implementation) · **Pre-live audit:** 2026-12-03  
**Environment:** Local repository only  
**Authority:** `SELLORA_BUSINESS_RULES_V1` · `SELLORA_SALES_LIFECYCLE_DECISIONS_V1` · `SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1`  
**Verdict:** Local OAuth/onboarding code paths + PostgreSQL hardening verified with mocked Graph evidence · **Pre-live readiness audit complete** · **Not a production release or live Meta authorization** · **Live account verification remains pending**

---

## 0. Pre-live readiness audit (2026-12-03)

**Scope of this pass:** Audit + local verification only. No live Meta calls, real OAuth, account changes, customer messages, production/VPS access, deployment, staging, commits, or pushes. Live OAuth/API flags left disabled. This does **not** authorize a controlled live account connection test.

### 0.1 Environment and secrets

| Variable / setting | Role | Local status (presence only) |
| --- | --- | --- |
| `META_APP_ID` | Facebook Login / Graph client id | **Missing (empty)** |
| `META_APP_SECRET` | Code exchange + webhook HMAC | **Missing (empty)** · server-side `config/meta.php` only |
| `META_WEBHOOK_VERIFY_TOKEN` | Hub challenge | **Missing (empty)** |
| `META_OAUTH_REDIRECT_URI` | Exact redirect for dialog + token exchange | **Missing (empty)** · `.env.example` documents `${APP_URL}/integrations/meta/oauth/callback` |
| `META_GRAPH_VERSION` | Graph API version | Present · default **`v21.0`** |
| `META_OAUTH_LIVE_ENABLED` | Master live OAuth switch | **`false`** |
| `META_MESSENGER_OAUTH_ENABLED` | Messenger OAuth gate | **`false`** |
| `META_INSTAGRAM_OAUTH_ENABLED` | Instagram OAuth gate | **`false`** |
| `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED` | Outbound lifecycle notifications | **`false`** |
| `META_OAUTH_STATE_TTL_SECONDS` | OAuth/pending selection TTL | Default **600** |
| Scopes | WA / Messenger / IG | Config defaults; overridable via `META_*_SCOPES` |

**Secret handling findings**

- App secret, verify token, and connection credentials are loaded server-side only (`env` → `config/meta.php`). Not referenced from `resources/js` / Vite env.
- `.env` is gitignored; `.env.example` lists **empty** placeholders only (no secret values).
- `platform_connections.credentials` and pending selection `assets` use `encrypted:array`; credentials are `$hidden` on the model.
- Setup UI shows variable **names** (e.g. `META_APP_SECRET`) when unset — never values.
- Test fixtures use obvious fake tokens (`EAAG-*`, `test-app-secret`); no production secrets in tracked files.
- **No remediations required** for secret exposure in this pass.

### 0.2 Callback and URL security

| Control | Audit result |
| --- | --- |
| Exact redirect URI | Same `META_OAUTH_REDIRECT_URI` (or configured value) used in dialog + `exchangeAuthorizationCode`; Meta dashboard must match exactly (HTTPS in production) |
| HTTPS requirement | Documented for Meta dashboard; local `APP_URL` is **http** (expected). Code does not invent a separate redirect. OAuth cannot start until credentials + redirect are filled **and** live flags are on |
| OAuth state | UUID, TTL, platform-bound, `lockForUpdate` single-use consume; expired/replay/platform mismatch rejected |
| Session / tenant binding | State stores `business_id` + `user_id`; callback re-checks **active** `BusinessMembership`; never trusts client `business_id` |
| Pending Page/IG selection | Separate UUID token, TTL, single-use, tenant+user+platform bound; UI uses `publicPages()` (no tokens) |
| Open redirect | Authorization URL host allowlisted (`facebook.com` / `www.facebook.com` / `graph.facebook.com`); post-callback redirects are named Sellora routes only (`redirect_path` on state is not used as an open redirect target) |
| Callback errors | Provider denial / invalid state → setup flash errors; unexpected failures → generic message + `report($e)` (no code/token in UI) |
| Auth code / token leaks | Controllers document no secret logging; tests assert tokens absent from logs/rendered HTML; Graph client redacts tokens/secrets in provider error text |
| Throttle | `throttle:meta-oauth` (20/min) on OAuth + manual connect / disconnect / verify |
| CSRF | Web session CSRF applies to OAuth start/select; **only** `integrations/meta/webhook` is CSRF-exempt |

**Residual (non-blocking for local readiness):** OAuth callback sits behind authenticated workspace middleware — expected for tenant bind, but the browser session must survive the Meta round-trip (`SESSION_SAME_SITE=lax` default is appropriate for top-level redirects). Production must use HTTPS + `SESSION_SECURE_COOKIE` as appropriate.

### 0.3 Provider capabilities — implemented vs pending

#### WhatsApp Business Platform

| Implemented (local / mocked) | Pending / not claimed |
| --- | --- |
| Manual connect (WABA ID + Phone Number ID + access token) + Graph verify | Live Meta OAuth / live Graph against real accounts |
| Optional Facebook Login OAuth path (flag-gated) | WhatsApp **Embedded Signup** SDK |
| Conflict refuse for a *different* active phone; failed reconnect preserves credentials | Multi-phone asset picker (OAuth still auto-selects first phone) |
| Attempt `/{waba_id}/subscribed_apps` (honest `webhook_subscribed=false` on failure) | Central Meta App webhook field subscription + public HTTPS reachability |
| Inbound/outbound Cloud API pipeline (queue workers) | Automatic long-lived token refresh |
| Disconnect clears **local** credentials only | Remote Meta asset revocation (intentionally not done) |

**Scopes (config default):** `whatsapp_business_management`, `whatsapp_business_messaging`, `business_management`

**Meta dashboard / eligibility (not executed):** WhatsApp product on central Meta App; Cloud API / WABA + phone assets; Facebook Login product + exact HTTPS redirect allowlist; webhook callback + verify token; subscribe WhatsApp webhook fields (typically `messages`); App Review / Advanced Access for Live multi-tenant use; Business verification as Meta requires.

#### Facebook Messenger

| Implemented (local / mocked) | Pending / not claimed |
| --- | --- |
| Facebook Login OAuth → `/me/accounts` → Page bind (flag-gated) | Live OAuth against real Pages |
| Multi-Page pending selection UI | Automatic Page webhook subscription from tenant flow |
| Page token encrypted; Page ID as `external_account_id` | App Review completion for Live `pages_messaging` |
| Page Messaging inbound/outbound adapters when connection exists | Claiming “messaging ready” from OAuth alone |

**Scopes (config default):** `pages_messaging`, `pages_show_list`, `pages_manage_metadata`

**Meta dashboard / eligibility (not executed):** Messenger product; Page admin eligibility; Facebook Login + redirect; webhook on Page object with messaging fields (e.g. `messages`); App Review / Advanced Access; Business verification as required.

#### Instagram Professional (Page-linked only)

| Implemented (local / mocked) | Pending / not claimed |
| --- | --- |
| Facebook Login → Pages with `instagram_business_account` → bind IG id (flag-gated) | Live OAuth against real IG Professional accounts |
| Multi-account pending selection UI | **Instagram Login** (non-Page) path |
| Stores IG business account id as `external_account_id` (webhook `entry.id`) + Page token | Automatic IG webhook subscription from tenant flow |
| Page Messaging adapters when connection exists | App Review completion for Live IG messaging |

**Scopes (config default):** `instagram_basic`, `instagram_manage_messages`, `pages_show_list`, `pages_messaging`

**Meta dashboard / eligibility (not executed):** Instagram Messaging product; IG Professional linked to a Facebook Page the tenant admins; webhook `object=instagram` messaging fields; App Review / Advanced Access; Business verification as required.

### 0.4 Tenant and reconnect safety

| Check | Result |
| --- | --- |
| Connect / select / reconnect / disconnect authz | `PlatformConnectionPolicy` + active `BusinessContext` membership (no invented role matrix) |
| Cross-tenant claim | Service check + Postgres partial unique on active `(platform, external_account_id)`; concurrency suite covers claim race |
| Failed / conflicting reconnect | Assert before upsert; business-row `lockForUpdate`; working credentials and external IDs untouched on refuse |
| Existing WhatsApp sender | Preserved by conflict rules; this audit made **no** connection mutations against live assets |
| Disconnect | Requires `confirm_disconnect`; clears local credentials / outbound / webhook flags only; **does not** revoke remote Meta assets |

### 0.5 Deployment prerequisites (reviewed in-repo only — no VPS / no deploy)

| Prerequisite | Finding |
| --- | --- |
| HTTPS routes | `GET /integrations/meta/oauth/callback`; `GET/POST /integrations/meta/webhook` must be public HTTPS on the Meta-facing host |
| Reverse proxy / trusted proxies | **No** Laravel `TrustProxies` / trusted-proxy configuration found in-repo. Operators must configure trusted proxies (or equivalent) so HTTPS and client IP are correct behind nginx/Caddy before relying on secure cookies / throttles |
| Secure cookies | `SESSION_SECURE_COOKIE` available via env; must be enabled for HTTPS production |
| CSRF | Webhook path exempt; OAuth mutating routes remain under CSRF |
| Queue / workers | Webhook accept is durable then queued (`ProcessPlatformWebhookEvent`, outbound dispatch jobs). `QUEUE_CONNECTION` + `php artisan queue:work` (or Horizon) required for inbound AI/outbound — sync is test-only |
| Rate limiting | `meta-oauth` 20/min; not a substitute for Meta App rate limits |
| Live flags | Must stay **false** until a separately approved controlled test; keep `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED=false` unless separately approved |

### 0.6 Local verification re-run (2026-12-03)

Flags confirmed before and after runs: `meta.oauth_live_enabled=false`, `meta.messenger_oauth_enabled=false`, `meta.instagram_oauth_enabled=false`, `sellora.notifications.order_lifecycle_outbound_enabled=false`. No live Meta HTTP.

```powershell
$env:DB_CONNECTION='pgsql'; $env:DB_DATABASE='sellora_testing'
Remove-Item Env:RUN_POSTGRES_TESTS -ErrorAction SilentlyContinue

php vendor/bin/phpunit --filter="MetaAccountConnectionTest|MetaPlatformIntegrationTest|IntegrationSetupPresenterTest"
# OK (40 tests, 203 assertions)

php vendor/bin/phpunit
# OK, but some tests were skipped!
# Tests: 787, Assertions: 4506, Skipped: 16, Failures: 0

$env:RUN_POSTGRES_TESTS='1'
php vendor/bin/phpunit --group=postgres
# OK (14 tests, 123 assertions)  — includes MetaAccountConnectionPostgresTest

vendor/bin/pint --dirty
# formatted dirty support worker only (style); no test weakening

npm run build
# vite build OK
```

### 0.7 Explicit live-account statement

**Live account verification remains pending.** This audit does not claim connectivity to Meta, successful real OAuth, webhook delivery from Meta, App Review completion, or messaging readiness. A separately approved controlled test is still required after Meta dashboard prerequisites and explicit authorization to enable live flags.

### 0.8 Remaining blockers before any controlled live Meta test

1. Populate server-side `META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`, and an exact HTTPS `META_OAUTH_REDIRECT_URI` (values never committed).
2. Meta Developer App: WhatsApp / Messenger / Instagram products as needed; Facebook Login redirect allowlist; webhook callback `https://{public-host}/integrations/meta/webhook` + verify token; subscribed fields per product.
3. App Review / Advanced Access / Business verification / asset eligibility as Meta requires for the intended mode.
4. Reachable HTTPS host + reverse-proxy/trusted-proxy + secure session cookies + queue workers.
5. Explicit authorization to enable `META_OAUTH_LIVE_ENABLED` and per-platform OAuth flags for a **controlled** test only; keep lifecycle outbound notifications disabled unless separately approved.
6. Controlled dry-run with rollback plan; preserve existing WhatsApp credentials; do not treat Connected as webhook-ready.

**Docs drift (non-blocking):** `docs/integrations/META_PLATFORM_INTEGRATION_NOTES_V1.md` and `docs/audits/META_TENANT_CHANNEL_CONNECTION_AUDIT.md` still describe Messenger/IG OAuth as stubbed; code + this report supersede those sections for OAuth readiness. Live connectivity claims remain disallowed until real provider verification.

---

## 1. Existing architecture audited

| Area | Finding before this pass |
| --- | --- |
| `PlatformConnection` | Tenant-scoped; `credentials` cast `encrypted:array`; reused for all three platforms |
| WhatsApp | Manual connect + optional Facebook Login OAuth; Embedded Signup **not** implemented; inbound/outbound pipeline mature |
| Messenger / Instagram | Page Messaging **adapters** existed when a connection row was seeded; OAuth providers were honest stubs (`oauth_ready: false`) |
| OAuth security | Single-use `platform_oauth_states` (TTL, replay reject, tenant+user+platform bound) already present for WhatsApp |
| Webhooks | Central `GET/POST /integrations/meta/webhook`; HMAC + verify token; tenant resolved by external asset id |
| UX | Integration cards + setup presenter already honest for incomplete Messenger/IG |
| Docs | `docs/audits/META_TENANT_CHANNEL_CONNECTION_AUDIT.md`, `docs/integrations/META_PLATFORM_INTEGRATION_NOTES_V1.md`, media UX report |

**Gaps addressed locally:** Messenger/Instagram OAuth + Page/IG selection; live-OAuth feature flags (default off); WhatsApp conflict protection (do not replace a different active phone); non-message verify action; disconnect confirmation; verification metadata; honest UI states (Connecting / Setup required / Reauthorization / Connected and verified).

**This hardening pass added:** PostgreSQL lifecycle-event savepoint isolation; tenant business-row lock on connection upsert; opt-in Meta OAuth concurrency suite.

---

## 2. Files changed and migrations added

### Migration (additive)

- `database/migrations/2026_12_02_000013_add_meta_connection_verification_and_oauth_pending.php`
  - `platform_connections`: `verification_status`, `last_verified_at`, `last_error_category`, `granted_scopes`
  - `platform_oauth_pending_selections`: encrypted short-lived Page/IG asset selection payload

### Core domain / providers

- `app/Domain/Chatbot/Integrations/Meta/Providers/MessengerProvider.php` — Facebook Login → `/me/accounts` → Page bind
- `app/Domain/Chatbot/Integrations/Meta/Providers/InstagramMessagingProvider.php` — Page-linked IG Professional bind
- `app/Domain/Chatbot/Integrations/Meta/Providers/WhatsAppCloudProvider.php` — live OAuth flag + conflict refuse
- `app/Domain/Chatbot/Integrations/Meta/Support/MetaFacebookLogin.php`
- `app/Domain/Chatbot/Integrations/Services/PlatformOAuthService.php` — active membership check on callback
- `app/Domain/Chatbot/Integrations/Services/PlatformOAuthPendingSelectionService.php`
- `app/Domain/Chatbot/Services/PlatformConnectionService.php` — confirm disconnect; conflict assert; **business `lockForUpdate` on upsert**
- `app/Domain/Chatbot/Services/PlatformConnectionVerificationService.php` — Graph asset probe, no messages
- `app/Domain/Orders/Services/OrderLifecycleEventService.php` — **nested savepoint around event insert** (Postgres 25P02 hardening)
- Controllers, routes, setup + oauth-select Blade views, `.env.example`, `config/meta.php`

### Tests

- `tests/Feature/Chatbot/MetaAccountConnectionTest.php`
- `tests/Feature/Chatbot/MetaAccountConnectionPostgresTest.php` (**new** opt-in concurrency)
- `tests/Support/meta_oauth_concurrency_worker.php` (**new**)
- `tests/Support/whatsapp_inbound_ai_recovery_concurrency_worker.php` — implement missing `supportsVision()` so existing WA recovery concurrency worker matches `AIProviderInterface`
- Updates: `MetaPlatformIntegrationTest`, `ChatbotControlCenterTest`, `WhatsAppManualConnectionTest`, `IntegrationSetupPresenterTest`, `OrderLifecycleEventsTest` comment

---

## 3. Connection flow for each provider

### WhatsApp Business Platform

1. **Primary:** Manual WABA ID + Phone Number ID + access token → Graph verify → encrypted upsert (unchanged path, plus conflict refuse for a *different* active phone).
2. **Optional OAuth:** Requires `META_OAUTH_LIVE_ENABLED=true` + app credentials + redirect URI → Facebook Login dialog → code exchange → first WABA phone asset → upsert **same** phone only; different phone refused without destroying existing.
3. Embedded Signup SDK **not** implemented (documented prerequisite only).

### Facebook Messenger

1. Enable `META_OAUTH_LIVE_ENABLED` + `META_MESSENGER_OAUTH_ENABLED` + Meta credentials.
2. Tenant starts OAuth → Facebook Login with Messenger scopes → `/me/accounts`.
3. One Page → bind immediately; multiple Pages → pending selection UI (no Connected until submit).
4. Stores Page ID as `external_account_id`, Page token encrypted; `webhook_subscribed=false` until separately configured.

### Instagram Professional (Page-linked path)

1. Enable `META_OAUTH_LIVE_ENABLED` + `META_INSTAGRAM_OAUTH_ENABLED` + Meta credentials.
2. Facebook Login → Pages with `instagram_business_account` only.
3. Stores **Instagram business account id** as `external_account_id` (matches webhook `entry.id`); Page token + page_id in credentials.
4. Instagram Login (non-Page) is **not** claimed.

---

## 4. OAuth security and tenant-isolation safeguards

| Control | Implementation |
| --- | --- |
| Authorization | `PlatformConnectionPolicy` + active `BusinessContext` membership |
| State | Unpredictable UUID, single-use, TTL, platform-bound (`OAuthStateService` + `lockForUpdate`) |
| Callback tenant | Business from OAuth state; **active membership re-checked**; never from client `business_id` |
| Redirect URI | Exact `META_OAUTH_REDIRECT_URI` used for dialog + code exchange |
| Secrets | App secret + tokens server-side only; credentials `encrypted:array`; pending selection assets `encrypted:array` + hidden |
| Logging | No tokens/codes/secrets in OAuth path logs (asserted in tests) |
| Cross-tenant claim | Partial unique index on active `(platform, external_account_id)` (Postgres) + service checks |
| Conflict | Different active external account refused; failed reconnect does not wipe working credentials; upsert serializes on business row lock |
| Throttle | `throttle:meta-oauth` (20/min) on OAuth + connect/disconnect/verify |
| Live default | `META_OAUTH_LIVE_ENABLED=false` — credentials alone do not enable OAuth |

### Security / regression review (this pass)

| Finding | Severity | Status |
| --- | --- | --- |
| OAuth state replay without row lock would accept twice under concurrency | High (mitigated) | `consume()` already uses `lockForUpdate`; concurrency test proves exactly-once |
| Competing reconnects could race past conflict assert (phantom dual-active) | High (fixed) | `upsertActiveConnection` now locks the business row before conflict checks |
| Failed lifecycle event insert poisoned outer Postgres transaction (`25P02`) | Medium (fixed) | Event persistence wrapped in nested transaction/savepoint; production callers remain post-commit |
| Token/selection payloads at rest | Low residual | Encrypted casts present; UI uses `publicPages()` (no tokens) |
| No automatic long-lived token refresh | Known limitation | Documented; verify/reauth path marks expiry without wiping credentials |
| Live Graph / messaging | Out of scope | Flags remain disabled; no live Meta calls in this pass |

---

## 5. PostgreSQL `OrderLifecycleEventsTest` failure — root cause and fix

### Root cause

`OrderLifecycleEventsTest::test_event_failure_never_rolls_back_the_confirmation` drops `order_lifecycle_events` to force an insert failure. Under `RefreshDatabase`, the suite runs inside an outer transaction. On PostgreSQL, a failed `INSERT` aborts that outer transaction (`SQLSTATE 25P02`). `OrderLifecycleEventService` caught the exception, but did **not** roll back to a savepoint, so `$confirmed->fresh()` then failed.

This was **not** a confirmation/inventory correctness bug in production paths (event recording already runs after the confirm transaction commits). It **was** a real PostgreSQL isolation hazard if `record()` ever failed while an outer transaction was open.

### Fix

- Wrap event persistence in `DB::transaction(...)` inside `OrderLifecycleEventService::record()` so a failed insert rolls back only the nested savepoint.
- Keep the drop-table stress assertion; do not delete or weaken the test.

**Classification:** test isolation failure with a small production hardening (savepoint). Not caused by Meta OAuth changes.

---

## 6. Tests and exact results

### Environment note

- Local PHP (`8.3.32`) has **no `pdo_sqlite`**. Suite run against dedicated Postgres DB `sellora_testing` (not the app `sellora` DB).
- No live Meta HTTP; `Http::fake()` only.
- Live flags confirmed via bootstrap: `meta.oauth_live_enabled=false`, `meta.messenger_oauth_enabled=false`, `meta.instagram_oauth_enabled=false`, `sellora.notifications.order_lifecycle_outbound_enabled=false`.

### Exact commands and results

```powershell
# 1) Previously failing test (independent)
$env:DB_CONNECTION='pgsql'; $env:DB_DATABASE='sellora_testing'
php vendor/bin/phpunit --filter="OrderLifecycleEventsTest::test_event_failure_never_rolls_back_the_confirmation"
# OK (1 test, 2 assertions)

# 2) Affected lifecycle group
php vendor/bin/phpunit --filter=OrderLifecycleEventsTest
# OK (9 tests, 47 assertions)

# 3) Meta OAuth feature group (mocked Graph)
php vendor/bin/phpunit --filter="MetaAccountConnectionTest|MetaPlatformIntegrationTest|IntegrationSetupPresenterTest"
# OK (40 tests, 203 assertions)

# 4) Complete suite on sellora_testing (concurrency opt-in skipped)
Remove-Item Env:RUN_POSTGRES_TESTS -ErrorAction SilentlyContinue
php vendor/bin/phpunit
# OK, but some tests were skipped!
# Tests: 787, Assertions: 4506, Skipped: 16, Failures: 0

# 5) Opt-in concurrency (isolated; do not interleave with full suite in same process)
$env:RUN_POSTGRES_TESTS='1'
php vendor/bin/phpunit --group=postgres
# OK (14 tests, 123 assertions)  — includes MetaAccountConnectionPostgresTest (4)

# Meta concurrency alone
php vendor/bin/phpunit --filter=MetaAccountConnectionPostgresTest
# OK (4 tests, 26 assertions)

# 6) Formatting + frontend
vendor/bin/pint --dirty
npm run build
# vite build OK
```

### Concurrency coverage matrix

| Scenario | Result |
| --- | --- |
| Concurrent OAuth state consumption (exactly once) | **Passed** |
| Competing reconnect cannot overwrite working connection | **Passed** |
| Cross-tenant claim of same active external account | **Passed** (one owning business) |
| Existing WhatsApp unchanged after conflicting reconnects | **Passed** |
| Full Meta HTTP OAuth race through real Graph | **Unavailable** (by design — never call real Meta) |
| Interleaving `--group postgres` with full suite in one process | **Unavailable / unsafe** — concurrency tests commit (`connectionsToTransact=[]`) and pollute shared `sellora_testing`; run concurrency **in isolation** |

### Harness repair (unrelated to Meta)

`WhatsAppInboundAiRecoveryPostgresTest` worker crashed under PHP 8.3 because the anonymous `AIProviderInterface` stub lacked `supportsVision()`. Added `supportsVision(): false` so the existing concurrency assertion can run. Test intent unchanged.

---

## 7. Required Meta developer-console configuration

**Platform operator (central Meta App) — not executed in this task:**

1. Create / use Meta Developer App with WhatsApp, Messenger, and Instagram products as needed.
2. Set App ID / App Secret into Sellora env (`META_APP_ID`, `META_APP_SECRET`).
3. Add Facebook Login product; allowlisted redirect URI (see §8).
4. Configure webhook callback URL + verify token (`META_WEBHOOK_VERIFY_TOKEN`).
5. Request Advanced Access / App Review for production scopes as Meta requires.
6. Business verification / asset eligibility remain Meta-side.

---

## 8. Redirect URI configuration checklist

| Item | Value |
| --- | --- |
| Env | `META_OAUTH_REDIRECT_URI="${APP_URL}/integrations/meta/oauth/callback"` |
| Route | `GET /integrations/meta/oauth/callback` (`integrations.meta.oauth.callback`) |
| Meta dashboard | Exact match HTTPS URI (no trailing slash mismatch) |
| Local default | OAuth live **disabled** until `META_OAUTH_LIVE_ENABLED=true` |

---

## 9. Required permissions/scopes and app review dependencies

| Platform | Default scopes (config) | Notes |
| --- | --- | --- |
| WhatsApp | `whatsapp_business_management`, `whatsapp_business_messaging`, `business_management` | Overridable via `META_WHATSAPP_SCOPES` |
| Messenger | `pages_messaging`, `pages_show_list`, `pages_manage_metadata` | App Review typically required for Live multi-tenant use |
| Instagram | `instagram_basic`, `instagram_manage_messages`, `pages_show_list`, `pages_messaging` | Page-linked Professional accounts; Live mode review likely |

Do not treat Connected as App Review complete.

---

## 10. WhatsApp Embedded Signup prerequisites (if / when implemented later)

**Not implemented.** Current paths: manual token/IDs and optional Facebook Login OAuth.

External prerequisites for a future Embedded Signup pass would include Meta Embedded Signup configuration, `FB.login` extras.setup, session info exchange, and phone selection UI — none of which are claimed here.

---

## 11. Webhook verification/registration steps (documented only — not executed)

1. Set `META_APP_SECRET` and `META_WEBHOOK_VERIFY_TOKEN` on the server.
2. In Meta App → Webhooks, set callback to `https://{public-host}/integrations/meta/webhook`.
3. Complete Meta hub challenge (GET verify).
4. Subscribe fields for WhatsApp / Page / Instagram messaging as required.
5. For WhatsApp WABA, `subscribed_apps` may be attempted on connect; failure is recorded honestly (`webhook_subscribed=false`).
6. Messenger/Instagram Page subscription remains a **separate approval-gated** operator step after OAuth.

---

## 12. Token expiry and reconnection behavior

- `token_expires_at` persisted when Meta returns `expires_in`.
- Verify action probes Graph; on auth/revocation marks `Expired` / `reauthorization_required` **without clearing credentials** until explicit Disconnect.
- Failed OAuth/reconnect targeting a different asset does **not** destroy the working connection.
- Disconnect requires `confirm_disconnect=1`; clears local credentials only; does **not** revoke remote Meta assets.
- Existing Sellora WhatsApp sender was **not** disconnected or overwritten by this task.

---

## 13. Local readiness vs live-account verification

| Layer | Status |
| --- | --- |
| Local code + migrations + mocked Graph tests | **Ready** |
| PostgreSQL lifecycle event isolation | **Ready** (previously failing test now passes) |
| Opt-in Meta OAuth concurrency on `sellora_testing` | **Ready** (4/4) |
| Live Meta developer-console OAuth against real accounts | **Not done** — requires flags, App Review, redirect URI, webhooks |
| Production / VPS deploy / outbound lifecycle notifications | **Not authorized / disabled** |

**Local readiness** means the repository can exercise connect/reconnect/verify/disconnect safely with fakes and isolated Postgres.  
**Live-account verification** still requires Meta console work, enabling flags only in a controlled environment, and human confirmation that real Pages/WABA/IG assets bind correctly — none of which was performed here.

---

## 14. Known limitations and outstanding blockers

- No live Meta OAuth, webhook registration, or message sends performed.
- Embedded Signup not implemented.
- WhatsApp OAuth still auto-selects first phone asset (no multi-phone picker).
- Webhook “messaging ready” remains separate from OAuth Connected.
- Automatic long-lived token refresh not implemented.
- Instagram path is Page-linked only (not Instagram Login).
- Local PHP lacks `pdo_sqlite`; default phpunit.xml SQLite suite cannot run on this machine without extension or env override.
- Concurrency tests must run with `RUN_POSTGRES_TESTS=1 --group postgres` in isolation (not interleaved with the full suite in one PHPUnit process).

### Remaining blockers before live Meta use

1. Meta App products + App Review / Advanced Access for required scopes.
2. Exact HTTPS redirect URI allowlist + webhook callback + verify token on a reachable host.
3. Explicit authorization to set `META_OAUTH_LIVE_ENABLED` / platform OAuth flags (keep `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED=false` unless separately approved).
4. Controlled live-account dry-run (Page / WABA / IG Professional) with rollback plan; preserve existing WhatsApp credentials.

---

## 15. Exact local-only verification performed

| Check | Result |
| --- | --- |
| Audit of existing Meta/WhatsApp/PlatformConnection stack | Done |
| Implemented local OAuth/onboarding code + additive migration | Done |
| Postgres lifecycle 25P02 root cause + savepoint fix | Done |
| Business-row lock on connection upsert | Done |
| `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED` / config default | **false** |
| `META_OAUTH_LIVE_ENABLED` / Messenger / Instagram flags default | **false** |
| Previously failing lifecycle test (independent) | Pass |
| OrderLifecycleEventsTest group | Pass (9) |
| MetaAccountConnection + MetaPlatform + presenter | Pass (40) |
| Full suite on `sellora_testing` (no `RUN_POSTGRES_TESTS`) | **787 tests / 4506 assertions / 16 skipped / 0 failed** |
| Opt-in `RUN_POSTGRES_TESTS=1 --group postgres` | **14 passed / 123 assertions** (incl. 4 Meta concurrency) |
| `npm run build` | Pass |
| Pint (`--dirty`) | Pass |
| Live Meta / production / deploy / commit / push | **Not done** |

### Pre-live audit re-verification (2026-12-03)

| Check | Result |
| --- | --- |
| Secrets / flags audit (names only; no secret values printed) | Done — `META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`, `META_OAUTH_REDIRECT_URI` missing/empty; all live flags **false** |
| Callback / tenant / reconnect / disconnect security review | Done (see §0) |
| Provider implemented-vs-pending + dashboard prerequisites | Done (see §0.3–0.8) |
| Deployment prerequisites reviewed without VPS access | Done |
| Meta OAuth feature group on `sellora_testing` | **40 / 203 OK** |
| Full suite on `sellora_testing` (no `RUN_POSTGRES_TESTS`) | **787 / 4506 / 16 skipped / 0 failed** |
| Opt-in `--group postgres` | **14 / 123 OK** |
| Pint `--dirty` + `npm run build` | Pass |
| Live Meta / enable flags / deploy / commit / push | **Not done** |
| Live account verification | **Pending** |

---

**Report path:** `docs/SELLORA_META_ACCOUNT_CONNECTION_COMPLETION_REPORT_V1.md`

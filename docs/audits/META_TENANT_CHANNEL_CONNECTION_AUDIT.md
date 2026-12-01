# Sellora Meta Tenant Channel Connection Audit

**Document type:** Read-only evidence audit (not business-rules authority)  
**Product:** Sellora by FeederDigital  
**Audited on:** 2026-12-01  
**Scope:** Whether a tenant owner can independently connect WhatsApp Business Cloud API and Facebook Page Messenger; what the Sellora platform administrator must configure centrally.  
**Authority unchanged:** `docs/SELLORA_BUSINESS_RULES_V1.md`. Task 32 remains blocked.  
**Method:** Repository inspection + existing PHPUnit (mocked Meta HTTP). No migrations, no live Meta calls, no production access, no secret values disclosed.

**Prior docs reused (not re-invented):**

- `docs/integrations/META_PLATFORM_INTEGRATION_NOTES_V1.md`
- `docs/chatbot/WHATSAPP_MANUAL_CONNECTION_COMPLETION_REPORT_V1.md`
- `docs/chatbot/CHATBOT_OPERATIONS_RUNBOOK_V1.md`
- `docs/chatbot/CHATBOT_MANUAL_E2E_CHECKLIST_V1.md`

---

## A. Executive verdict

| Channel | Tenant self-service onboarding | Messaging pipeline (after a valid connection row) | Overall |
| --- | --- | --- | --- |
| WhatsApp Business Platform (Cloud API) | **PARTIALLY READY** — manual WABA/Phone Number ID/token form + optional Facebook Login OAuth; **Embedded Signup not implemented** | **IMPLEMENTED** in code (webhook → AI → outbound), verified by mocked tests | **PARTIALLY READY** |
| Facebook Page Messenger | **NOT READY** — OAuth stubbed; no tenant connect/bind UI; no manual Page-token form | **IMPLEMENTED** when a `platform_connections` row already exists (tests seed it) | **NOT READY** |

**Combined product verdict for “tenant independently connects WhatsApp + Messenger from Sellora”:** **PARTIALLY READY** (WhatsApp only, with operational caveats) / **NOT READY** for Messenger onboarding.

**Important distinction (Cloud API vs mobile apps):** Sellora integrates the **WhatsApp Business Platform / Cloud API** via Graph (`phone_number_id`, WABA, access token, Meta webhooks). Connecting the consumer WhatsApp app or the WhatsApp Business **mobile** application does **not** enable this chatbot path. Evidence: `WhatsAppCloudProvider`, `WhatsAppManualConnectionService`, `WhatsAppCloudApiClient`.

---

## B. WhatsApp status

### Architecture evidence (local repo)

| Item | Evidence |
| --- | --- |
| Laravel / PHP | `composer.json`: `laravel/framework ^13.0`, PHP `^8.3` |
| Tenant isolation | `BusinessContext` + `ResolveBusinessContext` middleware; membership verified server-side (`app/Domain/Businesses/Services/BusinessContext.php`) |
| Authz for connect | `PlatformConnectionPolicy::connect` — active membership in resolved business (`app/Policies/PlatformConnectionPolicy.php`) |
| Connection store | `platform_connections` with `credentials` cast `encrypted:array` (`app/Domain/Chatbot/Models/PlatformConnection.php`) |
| Primary tenant path | Manual connect form → `POST chatbot.platforms.whatsapp.manual-connect` |
| Optional path | Facebook Login OAuth dialog (not Embedded Signup) when `META_APP_ID` + `META_APP_SECRET` + redirect configured |
| Webhook | Public `GET/POST /integrations/meta/webhook` (CSRF exempt in `bootstrap/app.php`) |

### Step-by-step matrix

| # | Step | Classification | Evidence / gap |
| --- | --- | --- | --- |
| 1 | Tenant owner logs into Sellora | **IMPLEMENTED AND EVIDENCED** | Session auth + workspace routes under `business.context` (`routes/web.php`) |
| 2 | Opens WhatsApp / integrations settings | **IMPLEMENTED AND EVIDENCED** | `GET /chatbot/platforms/{platform}/setup` → `ChatbotControlCenterController::setup` → `resources/views/chatbot/setup.blade.php` |
| 3 | Clicks Connect WhatsApp / Connect with Meta | **PARTIALLY IMPLEMENTED** | Manual form “Verify and connect” always shown for WhatsApp. Optional “Authorize with Meta” only if OAuth configured (`setup.blade.php` ~L44–L195; `IntegrationRegistry::metaAppConfigured`) |
| 4 | Meta Embedded Signup opens | **NOT IMPLEMENTED** | Explicit in docs and code: no Embedded Signup SDK/UI. OAuth uses `facebook.com/{version}/dialog/oauth` (`WhatsAppCloudProvider::buildAuthorizationUrl`) |
| 5 | Tenant authenticates and selects/creates Business Portfolio, WABA, phone | **PARTIALLY IMPLEMENTED** | Manual path: tenant pastes IDs obtained outside Sellora. OAuth path: auto-selects **first** phone asset (`selectFirstPhoneAsset`) — no multi-asset picker |
| 6 | Meta grants permissions / returns auth results | **PARTIALLY IMPLEMENTED** | Manual: tenant-supplied token. OAuth: authorization `code` on callback (`MetaOAuthController::callback`, `PlatformOAuthService::completeFromCallback`) |
| 7 | Sellora exchanges code / processes signup data server-side | **PARTIALLY IMPLEMENTED** | OAuth code exchange: `MetaGraphClient::exchangeAuthorizationCode`. Manual: no code exchange. Embedded Signup session exchange: **NOT IMPLEMENTED** |
| 8 | Obtains/validates credentials & identifiers | **IMPLEMENTED AND EVIDENCED** (manual + OAuth) | Manual: `WhatsAppManualConnectionService::verifyAssetAccess` (phone + WABA + membership of phone under WABA). OAuth: Graph `me/businesses` + phone discovery |
| 9 | Connection associated with correct tenant | **IMPLEMENTED AND EVIDENCED** | Upsert via `PlatformConnectionService::upsertActiveConnection($business, …)`; business from `BusinessContext` / OAuth state — not client `business_id` (`ConnectWhatsAppManualRequest` prohibits `business_id`) |
| 10 | WhatsApp webhook subscriptions configured/verified | **PARTIALLY IMPLEMENTED** | Attempts `POST /{waba_id}/subscribed_apps`; may save `connected` with `webhook_subscribed=false` + note. Central Meta App webhook URL/fields still **CONFIGURATION REQUIRED** |
| 11 | Inbound customer messages → correct tenant chatbot | **IMPLEMENTED AND EVIDENCED** (code + mocked tests) | Signature → durable accept → `ProcessPlatformWebhookEvent` → resolve by `phone_number_id` on `platform_connections` → `WhatsAppInboundProcessor`. Live Meta delivery: **CANNOT VERIFY** locally |
| 12 | Outbound chatbot replies via tenant Cloud API connection | **IMPLEMENTED AND EVIDENCED** (code + mocked tests) | `DispatchWhatsAppOutboundMessage` / `WhatsAppOutboundDispatcher` / `WhatsAppCloudApiClient`. Live send: **CANNOT VERIFY** |
| 13 | Status, errors, token expiry/revocation, reconnect, disconnect | **PARTIALLY IMPLEMENTED** | Disconnect clears credentials (`PlatformConnectionService::disconnect`). Manual reconnect replaces token. Health UI surfaces expiry. **No automatic token refresh**. `allowsOutboundDispatch()` does **not** block on past `token_expires_at` (status still `connected`) |

### WhatsApp onboarding flow that actually exists

```text
Tenant (active business member)
  → Chatbot → WhatsApp setup
  → A) Manual: paste WABA ID + Phone Number ID + Access Token
       → Graph verify → encrypt on platform_connections
       → attempt WABA subscribed_apps
  → B) Optional OAuth (if META_APP_* configured):
       → Facebook Login dialog (scopes from config/meta.php)
       → callback with single-use OAuth state
       → code exchange with META_APP_SECRET
       → pick first WABA phone asset
  → Shared inbound/outbound Cloud API pipeline
```

**Not present:** WhatsApp Embedded Signup (`FB.login` with `extras.setup`, session info exchange, phone selection UI).

---

## C. Facebook Messenger status

### Step-by-step matrix

| # | Step | Classification | Evidence / gap |
| --- | --- | --- | --- |
| 1 | Tenant opens channel settings | **IMPLEMENTED AND EVIDENCED** | Setup page for `facebook_messenger` exists; shows empty/stub state (`IntegrationRegistry` `oauth_ready: false`) |
| 2 | Starts Facebook Login / Meta authorization | **NOT IMPLEMENTED** | `MessengerProvider::isConfigured()` returns `false`; `buildAuthorizationUrl` / `completeOAuth` throw `RuntimeException('Facebook Messenger OAuth is not enabled yet.')` |
| 3 | Authorizes Page + Messenger permissions | **NOT IMPLEMENTED** | Scopes exist in config only (`config/meta.php` `messenger.scopes`); never requested by a live flow |
| 4 | Sellora processes OAuth / obtains Page IDs | **NOT IMPLEMENTED** | No Page selection completion path |
| 5 | Credentials stored + tenant-associated | **NOT IMPLEMENTED** for tenant UI | Model/service can store connections; only tests/seeders create Messenger rows today |
| 6 | Page subscribed to webhook events | **NOT IMPLEMENTED** in tenant flow | No `subscribed_apps` / Page subscription call for Messenger onboarding |
| 7 | Inbound Messenger verified + routed to tenant | **IMPLEMENTED AND EVIDENCED** (pipeline only) | `object=page` → `FacebookMessenger`; resolve `entry[].id` as Page ID (`MetaWebhookIngestService`); `MetaPageMessagingInboundProcessor`. Without connection → `ignored` (`MetaPlatformIntegrationTest`) |
| 8 | Chatbot generates response | **IMPLEMENTED AND EVIDENCED** (when connection exists) | Reuses `ConversationManager` + AI path inside Page Messaging inbound processor |
| 9 | Outbound via Messenger Send API | **IMPLEMENTED AND EVIDENCED** (when connection exists) | `POST /{PAGE_ID}/messages` with Page token (`MetaPageMessagingApiClient`) |
| 10 | Disconnect / revocation / reauth handling | **PARTIALLY IMPLEMENTED** | Generic disconnect works for any `PlatformConnection`. No Messenger reauthorization UI. No Page-token refresh |

**Instagram:** Same pattern as Messenger — adapters under `Meta\PageMessaging`, OAuth stubbed (`InstagramMessagingProvider`). **Do not treat Instagram as tenant-connectable** from this audit.

**Placeholder / simulation:** Messenger OAuth is an honest stub (errors, tests assert unavailable). Messaging tests seed real-shaped connection rows and mock Graph HTTP — they do **not** simulate a successful tenant OAuth connect UI.

---

## D. Platform admin vs tenant responsibilities

| Responsibility | Who | Classification |
| --- | --- | --- |
| Create/configure **central Meta Developer App** (`META_APP_ID`, `META_APP_SECRET`) | Sellora platform admin / developer | **Required centrally** for webhook HMAC (inbound) and optional OAuth |
| Facebook Login product / OAuth redirect URI (`META_OAUTH_REDIRECT_URI`) | Platform admin | **Required only for OAuth path**; manual WhatsApp connect does not need redirect URI |
| WhatsApp product on the Meta App + Cloud API | Platform admin | **Required centrally** for production WhatsApp under Sellora’s app |
| Messenger product + Page messaging permissions | Platform admin | **Required for future Messenger**; current tenant connect **not yet implemented** |
| Webhook callback URL `https://{host}/integrations/meta/webhook` + verify token | Platform admin | **Required centrally** for inbound |
| Webhook subscribed fields (messages, statuses, messaging, etc.) | Platform admin (Meta dashboard) | **Required centrally** — not fully automated per tenant in code beyond WhatsApp `subscribed_apps` attempt |
| App Review / advanced access for production permissions | Platform admin | **Required for Live mode multi-tenant use** — **NOT VERIFIED** in this environment |
| Business verification / eligibility | Meta + asset owners | **Not controlled in Sellora code** — **NOT VERIFIED** |
| System User / long-lived token generation | Tenant (manual path) or platform ops | Manual path expects tenant-pasted token; no System User automation in Sellora |
| Connect admin’s **own** WhatsApp number or Facebook Page as a prerequisite for tenants | **Not required by design/code** | One central Meta **App** is the intended shared platform resource; tenants bind **their** assets. Admin personal Page/number is **not** coded as a gate |
| Paste WABA ID, Phone Number ID, access token | Tenant | WhatsApp manual path |
| Complete Meta OAuth / select assets | Tenant | WhatsApp OAuth optional; Messenger **unavailable** |
| Activate chatbot, knowledge/FAQs | Tenant | Separate Control Center features |

### Critical question answer

**Can a tenant independently connect their own WhatsApp Business and Facebook Page after Sellora’s central Meta application has been configured, or must the platform administrator perform an additional manual action for every tenant?**

- **WhatsApp:** After the central Meta App + webhook + `META_APP_SECRET` / verify token are configured, a tenant **can** complete Sellora’s **manual connect** (or optional OAuth) **without** the admin connecting the admin’s personal number. **Caveat:** live inbound only works if webhook deliveries are signed with Sellora’s configured App Secret (assets/subscriptions must effectively sit under that Meta App). Admin may still need Meta dashboard help for first-time app review, Live mode, or failed `subscribed_apps`.  
- **Messenger:** Tenant **cannot** independently connect today. Admin (or engineer) would have to seed/create a `platform_connections` row or implement the missing OAuth/bind UI — **per-tenant UI self-service is missing**.

---

## E. End-to-end connection flow (as implemented)

### WhatsApp (actual)

1. Authenticated member with active `BusinessContext` opens `/chatbot/platforms/whatsapp_business/setup`.
2. **Primary:** submits WABA ID, Phone Number ID, access token to `ChatbotControlCenterController::connectWhatsAppManual` → `WhatsAppManualConnectionService::connect`.
3. Graph validates phone + WABA; rejects App Secret / client business id on the form.
4. Credentials encrypted on `platform_connections`; `external_account_id` = Phone Number ID.
5. Meta pushes webhooks to Sellora’s public endpoint; `MetaWebhookVerifier` checks `X-Hub-Signature-256` with `META_APP_SECRET`.
6. `MetaWebhookIngestService` dedupes and resolves tenant by Phone Number ID.
7. Queue job runs AI (if allowed) and queues outbound Cloud API send.
8. Disconnect soft-clears credentials and disables outbound.

### Messenger (actual)

1. Setup page explains OAuth is not enabled.
2. `POST /integrations/meta/oauth/facebook_messenger/start` redirects back with OAuth error (honest failure).
3. If a connection row somehow exists, `object=page` webhooks and Page Send API adapters process text.

### What is *not* the implemented flow

- Embedded Signup UI/SDK.
- Per-tenant Meta App creation inside Sellora.
- Messenger/Instagram Page picker.
- Admin “connect once for all tenants” using the admin’s personal Page/number.

---

## F. Security and tenant isolation findings

| ID | Severity | Finding | Evidence | Impact |
| --- | --- | --- | --- | --- |
| S1 | **PASS** | OAuth state single-use, TTL, tenant+user+platform bound; replay rejected | `OAuthStateService`; `MetaPlatformIntegrationTest::test_oauth_callback_rejects_replayed_state` | CSRF/state forgery mitigated for WhatsApp OAuth |
| S2 | **PASS** | Authorization code exchanged server-side with App Secret; secrets not returned to UI | `MetaGraphClient::exchangeAuthorizationCode`; connection `credentials` hidden + encrypted | Reduces secret leakage |
| S3 | **PASS** | Webhook HMAC + hub verify token | `MetaWebhookVerifier`; CSRF exempt only for webhook path | Spoofed unsigned webhooks rejected when secret configured |
| S4 | **PASS** | Tenant resolution from stored `external_account_id`, not client business id | `MetaWebhookIngestService::resolveConnection`; form prohibits `business_id` | Cross-tenant routing via forged business id blocked |
| S5 | **PASS** | Cross-tenant claim of active external account rejected | `PlatformConnectionService::assertExternalAccountAvailable`; unique index on PostgreSQL | Phone/Page ownership conflicts blocked |
| S6 | **PASS** | Connect/disconnect gated by active membership + ownership | `PlatformConnectionPolicy`; tests in `WhatsAppManualConnectionTest` | Unauthorized connect/disconnect blocked |
| S7 | **HIGH** | Inbound webhooks require `META_APP_SECRET`; empty secret ⇒ all POST signatures fail | `MetaWebhookVerifier::signatureIsValid`; local env Meta keys **empty** (presence check 2026-12-01) | Connected tenants still get no inbound until platform secret + Meta webhook configured |
| S8 | **HIGH** | Manual connect can mark Connected with a token from a Meta App that is not Sellora’s signing app | Verification only checks Graph access to IDs; signature always uses Sellora `META_APP_SECRET` | “Connected” ≠ receivable inbound unless asset/webhook affiliation matches Sellora’s Meta App |
| S9 | **MEDIUM** | No automatic token refresh; expiry noted in health but outbound gate ignores `token_expires_at` | `PlatformConnection::allowsOutboundDispatch`; health in `ChatbotControlCenterService` / `PlatformOperationalHealthService` | Expired OAuth tokens may still attempt send until provider fails |
| S10 | **MEDIUM** | WhatsApp OAuth auto-binds first phone asset | `WhatsAppCloudProvider::selectFirstPhoneAsset` | Wrong number possible for multi-asset Meta users |
| S11 | **MEDIUM** | SQLite lacks partial unique index for cross-tenant external accounts (service-layer check only) | Migration `2026_11_27_000004_…` creates unique index only on `pgsql` | Race risk on non-Postgres; production intended PostgreSQL |
| S12 | **LOW** | Duplicate webhook delivery: durable dedupe + inbound `provider_message_id` idempotency | `platform_webhook_events` unique `(platform, dedupe_key)`; messaging tests | At-least-once processing with minimized duplicate effects |
| S13 | **CANNOT VERIFY** | Public HTTPS webhook reachability of hosted Sellora | Audit did not access hosting | Required for live Meta |

**Never printed:** actual tokens, App Secrets, or `.env` values. Local presence only: Meta keys missing/empty; `APP_URL` set and looks like localhost.

---

## G. Configuration checklist

| Variable | Consumed by | Role | Local presence (2026-12-01) |
| --- | --- | --- | --- |
| `META_APP_ID` | `config/meta.php`, `WhatsAppCloudProvider`, IntegrationRegistry | OAuth client id | **MISSING_OR_EMPTY** |
| `META_APP_SECRET` | Webhook HMAC, OAuth code exchange | Server-only | **MISSING_OR_EMPTY** |
| `META_WEBHOOK_VERIFY_TOKEN` | `MetaWebhookVerifier::verifyChallenge` | Hub challenge | **MISSING_OR_EMPTY** |
| `META_OAUTH_REDIRECT_URI` | OAuth redirect; default template uses `APP_URL` | Must match Meta dashboard | **MISSING_OR_EMPTY_OR_TEMPLATE** |
| `META_GRAPH_VERSION` | Graph clients (default `v21.0`) | API version | Present in `.env.example`; local value not required for code readiness |
| `META_WHATSAPP_SCOPES` | WhatsApp OAuth scopes | Optional override | Example commented |
| `META_MESSENGER_SCOPES` / Instagram scopes | Config only until OAuth enabled | Future | Config defaults only |
| `META_WHATSAPP_SERVICE_WINDOW_HOURS` | Service window | Messaging policy | Example default 24 |
| `META_WHATSAPP_FALLBACK_TEMPLATE_*` | Outside-window template | Optional | Empty by design |
| `META_OAUTH_STATE_TTL_SECONDS` | OAuth state TTL | Security | Example 600 |
| `META_HTTP_TIMEOUT` | Graph HTTP | Reliability | Example 20 |
| `APP_URL` | Absolute routes / redirect template | Public base URL | **SET**, **looks localhost** |
| `QUEUE_CONNECTION` | Jobs | Required for real async messaging | **SET** |
| `APP_KEY` | Encrypted casts | Credential encryption | **SET** |

### Readiness layers

| Layer | Status |
| --- | --- |
| Local application **code** readiness (WhatsApp manual + messaging; Messenger adapters) | **Ready for WhatsApp path; Messenger onboarding not coded** |
| Local **configuration** readiness (Meta env) | **Not ready** — Meta keys empty; `APP_URL` localhost |
| Meta Developer **dashboard** readiness | **NOT VERIFIED** (no dashboard access) |
| Public **HTTPS webhook** readiness | **NOT VERIFIED** / localhost cannot receive Meta webhooks without a tunnel |
| Production **hosting** readiness | **NOT CLAIMED** |

---

## H. Live verification requirements

Still require real Meta configuration / assets / public HTTPS (not covered by automated tests):

1. Meta App in a mode that can deliver webhooks to a public HTTPS Sellora URL.
2. `META_APP_SECRET` + `META_WEBHOOK_VERIFY_TOKEN` matching the Meta App webhook settings.
3. WhatsApp product + webhook fields (`messages` / message statuses) subscribed.
4. A real WABA + Phone Number ID whose webhooks are signed by that same Meta App.
5. Valid access token (System User / long-lived) with messaging permissions — for manual path.
6. Optional: Live OAuth with approved scopes + redirect URI allowlist matching non-localhost `META_OAUTH_REDIRECT_URI`.
7. Queue workers running (`ProcessPlatformWebhookEvent`, `DispatchWhatsAppOutboundMessage`).
8. Gemini / AI gateway configured for chatbot replies.
9. End-to-end: customer WhatsApp text → inbox → AI reply → Cloud API `accepted` → status webhooks.
10. Messenger: **after** implementing Page OAuth/bind — Page subscription, `pages_messaging`, inbound `messaging` events, outbound Send API.

**Automated evidence executed this audit (mocked Meta HTTP only):**

```text
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit --filter "WhatsAppManualConnectionTest|MetaPlatformIntegrationTest|MetaPageMessagingTest|WhatsAppMessagingTest"
OK (41 tests, 210 assertions)
```

Classification: **Verified by existing automated tests** (HTTP mocked). Live connectivity: **Requires Meta Developer credentials / external live test**.

---

## I. Minimal next-step plan

Smallest safe sequence to get **one** tenant WhatsApp-connected with real inbound/outbound (reuse existing code; no rewrite):

1. **Platform admin:** Create/configure one Meta Developer App with WhatsApp Cloud API; set webhook to `https://<public-host>/integrations/meta/webhook`; set verify token; put `META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`, public `APP_URL` / `META_OAUTH_REDIRECT_URI` in server env. Do **not** need to use the admin’s personal chat number as a product gate.
2. **Ops:** Ensure `APP_KEY`, queue workers, and Gemini key are live on that host.
3. **Tenant:** Obtain WABA ID, Phone Number ID, and a token that belongs to assets under **that same Meta App**; paste into Chatbot → WhatsApp setup → Verify and connect.
4. Confirm Control Center shows Connected; check `webhook_subscribed` / subscription note; if false, subscribe the app in Meta and retry.
5. Send a real customer text to the connected number; confirm durable webhook row, conversation, AI reply, outbound `accepted`, then delivery status webhook.
6. **Defer Messenger** until a Page OAuth (or explicit manual Page-token) bind UI is implemented; do not claim Messenger tenant self-service before that.

Avoid: implementing Embedded Signup first unless product requires guided WABA creation; avoid inventing per-tenant Meta Apps in Sellora.

---

## J. Explicit final answers

1. **Can a tenant currently connect their own WhatsApp Business account from Sellora?**  
   **Partially yes (code path exists):** via manual WABA ID + Phone Number ID + access token (and optionally Facebook Login OAuth if Meta app env is set). **Not** via Embedded Signup. Live success also depends on central Meta App/webhook configuration and asset affiliation with that app. Local Meta env is currently empty, so this environment is not live-ready.

2. **Can a tenant currently connect their own Facebook Page Messenger from Sellora?**  
   **No.** OAuth is stubbed; there is no working tenant connect/bind UI. Messaging adapters work only if a connection row already exists.

3. **Must the Sellora platform administrator configure a central Meta Developer App first?**  
   **Yes, for real inbound messaging and for OAuth.** Webhook signature verification requires `META_APP_SECRET`. Manual connect form itself does not collect App Secret, but without the central app/webhook config, connected tenants will not receive customer messages.

4. **Does the administrator need to connect their own WhatsApp number or Facebook Page, or is central app configuration sufficient?**  
   **Central Meta App (+ webhook + secrets) is the designed platform prerequisite.** The admin does **not** need to connect a personal number/Page for tenants to use the system. Each tenant binds their own WhatsApp assets (when using the WhatsApp flows). Messenger tenant bind is not available yet.

5. **What exactly must the tenant do in Meta?**  
   For WhatsApp manual path: own/access a WABA and Cloud API phone number; copy **WABA ID** and **Phone Number ID**; create an access token with WhatsApp messaging permissions for assets that can deliver webhooks through Sellora’s Meta App; paste into Sellora. Optionally complete Facebook Login OAuth if enabled (Sellora currently auto-picks the first phone). They must **not** paste Meta App Secret into Sellora.

6. **What is missing before a real customer can message the tenant and receive a Sellora chatbot reply?**  
   Filled Meta env + Live/public HTTPS webhook; Meta dashboard webhook subscription; a valid tenant WhatsApp Cloud API connection under that app; queue workers; AI provider key; chatbot activated for the business. For Messenger: the entire tenant Page authorization/bind flow is still missing.

7. **What should we do next, in order?**  
   (1) Configure central Meta App + public webhook + server env. (2) Connect one WhatsApp tenant via existing manual form. (3) Live-verify inbound → AI → outbound. (4) Only then implement Messenger Page OAuth/bind (and optionally WhatsApp Embedded Signup / asset picker) if product requires one-click Meta onboarding.

---

## Appendix: Key file index

| Area | Paths |
| --- | --- |
| Config | `config/meta.php`, `.env.example` |
| WhatsApp connect | `WhatsAppManualConnectionService.php`, `ConnectWhatsAppManualRequest.php`, `WhatsAppCloudProvider.php` |
| OAuth | `MetaOAuthController.php`, `PlatformOAuthService.php`, `OAuthStateService.php` |
| Webhooks | `MetaWebhookController.php`, `MetaWebhookVerifier.php`, `MetaWebhookIngestService.php`, `ProcessPlatformWebhookEvent.php` |
| WhatsApp messaging | `WhatsAppInboundProcessor.php`, `WhatsAppOutboundDispatcher.php`, `WhatsAppCloudApiClient.php` |
| Messenger/IG messaging | `MessengerProvider.php` (stub OAuth), `MetaPageMessagingInboundProcessor.php`, `MetaPageMessagingOutboundDispatcher.php`, `MetaPageMessagingApiClient.php` |
| UI | `resources/views/chatbot/setup.blade.php`, `ChatbotControlCenterController.php` |
| Tests | `WhatsAppManualConnectionTest.php`, `MetaPlatformIntegrationTest.php`, `MetaPageMessagingTest.php`, `WhatsAppMessagingTest.php` |

---

**Audit complete. Application code was not modified; only this report file was added.**

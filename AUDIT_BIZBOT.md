# BizBot.lk: SaaS readiness audit

- **Date:** 30 December 2026
- **Commit:** `9cdaaa6` on `main`, plus the uncommitted working-tree files listed in 1.5
- **Method:** static code reading only. No tests, migrations, installs, live API calls or database connections were made.

**How to read the labels**

| Label | Meaning |
|---|---|
| WORKING | The full path from UI to external service exists **in code**. It was not run live. |
| PARTIAL | Some of the path exists, but a needed part is missing or broken |
| UI ONLY / MOCK/STUB / MISSING | As named |
| UNVERIFIED | Could not be proven from the repository |

Paths such as `Chatbot/...` are short for `app/Domain/Chatbot/...`. Production settings are UNVERIFIED throughout. "Default" means the value used when the environment variable is not set.

**Verdict: not ready to sell as self-serve SaaS.** Tenant isolation in the web app is consistent, and the order, stock and payment code is careful. The blockers are in message routing, bot on/off control, Meta onboarding, plan limits and team access. See section 12.

---

## 1. Overview

### 1.1 Stack

| Part | Version | Evidence |
|---|---|---|
| PHP | `^8.3` (CI uses 8.3) | `composer.json`, `.github/workflows/ci-tests.yml` |
| Laravel | v13.31.0 | `composer.lock` |
| Stripe PHP | v16.0.0 | `composer.lock` |
| Guzzle / Flysystem | 8.2.0 / 3.36.0 | `composer.lock` |
| PHPUnit (dev) | 12.5.35 | `composer.lock` |
| Alpine.js | 3.17.4 | `package-lock.json` |
| Tailwind CSS | 4.3.3 | `package-lock.json` |
| Vite | 7.3.6 | `package-lock.json` |
| PostgreSQL / Redis (local) | 16 / 7 | `docker-compose.yml` |

The UI is server-rendered Blade. There is no separate frontend app and no public API.

### 1.2 Folder structure

| Path | Content |
|---|---|
| `app/Domain/*` | Business logic by domain: AI, Analytics, Attribution, Billing, Businesses, Chatbot, Commerce, Conversations, Couriers, Customers, Delivery, Expenses, FollowUps, Fulfilment, Integrations/Feeder, Inventory, Media, Orders, Payments, Products, Purchases, Reports, Security, StaffInbox, Suppliers, Users, Workspace and others |
| `app/Http` | Controllers (Admin, Auth, Chat, Integrations, Marketing, Workspace), FormRequests, middleware |
| `app/Policies` | 17 policies |
| `resources/ai/prompts` | AI prompt files |
| `routes/web.php`, `api.php`, `console.php` | Routes and schedule |
| `scripts/deploy` | Deployment scripts |

### 1.3 Workers and scheduled jobs

Queue jobs: `ProcessPlatformWebhookEvent`, `DispatchWhatsAppOutboundMessage`, `DispatchMetaPageOutboundMessage`, `DispatchMetaConversionEvent`, `SyncMetaAdsSpend`, `ProcessDueConversationFollowUps`, `DeliverBillingNotification`, `ProcessFeederWebhookEvent`.

Schedule (`routes/console.php:13-19`):

| Task | Frequency |
|---|---|
| `ProcessDueConversationFollowUps` | 5 min |
| `SyncMetaAdsSpend` | hourly |
| `sellora:expire-stale-credit-reservations` | 5 min |
| `sellora:billing-renewal-reminders` | daily 09:00 Asia/Colombo |
| `sellora:billing-notifications:retry` | 15 min |
| `sellora:meta-conversions:dispatch-due` | 5 min |
| `sellora:feeder-webhooks:process-pending` | 10 min |

**Not scheduled:** `PurgeInboundChatMediaCommand` (so the 72-hour media retention setting is not enforced) and `RetryFailedPlatformWebhooksCommand`.

### 1.4 Third-party services

Meta Graph (WhatsApp Cloud, Messenger, Instagram, Marketing, Conversions API), Google Gemini, Stripe, PayHere, Feeder, Shopify, WooCommerce, SMTP mail. No error-tracking service was found.

### 1.5 Hosting and deployment

- Target is a single VPS managed by Virtualmin, with Apache/PHP-FPM, PostgreSQL, Redis, a systemd queue worker and one cron entry (`docs/DEPLOYMENT_RUNBOOK_V1.md`). The live server state is UNVERIFIED.
- `scripts/deploy/deploy.sh` backs up code and PostgreSQL, migrates, rebuilds caches and restarts workers.
- The newer `scripts/deploy/bizbot-release.sh` stages and switches releases. It blocks when migrations are pending, but does **not** back up the database, migrate or restart workers.
- That script, its test, two docs and both workflow edits were **uncommitted** when audited.

### 1.6 Environment variable names

- **App and infrastructure:** `APP_*`, `BRAND_*`, `BCRYPT_ROUNDS`, `LOG_*`, `DB_*`, `SESSION_*`, `BROADCAST_CONNECTION`, `FILESYSTEM_DISK`, `QUEUE_CONNECTION`, `CACHE_STORE`, `MEMCACHED_HOST`, `REDIS_*`, `REDIS_QUEUE_RETRY_AFTER`, `FORWARD_DB_PORT`, `FORWARD_REDIS_PORT`, `MAIL_*`, `AWS_*`, `TRUSTED_PROXIES`, `VITE_APP_NAME`
- **AI:** `AI_PROVIDER`, `GEMINI_API_KEY`, `GEMINI_MODEL`, `GEMINI_BASE_URL`, `GEMINI_TEMPERATURE`, `GEMINI_MAX_OUTPUT_TOKENS`, `GEMINI_TIMEOUT`, `GEMINI_CONNECT_TIMEOUT`, `GEMINI_EXTRACTION_TIMEOUT`, `AI_GATEWAY_*`, `AI_CHAT_RATE_LIMIT_PER_MINUTE`, `AI_VISION_ENABLED`, `AI_TRANSCRIPTION_DRIVER`
- **Meta:** `META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`, `META_WEBHOOK_RATE_LIMIT_PER_MINUTE`, `META_OAUTH_REDIRECT_URI`, `META_GRAPH_VERSION`, `META_OAUTH_LIVE_ENABLED`, `META_MESSENGER_OAUTH_ENABLED`, `META_INSTAGRAM_OAUTH_ENABLED`, `META_OAUTH_STATE_TTL_SECONDS`, `META_HTTP_TIMEOUT`, `META_WHATSAPP_*`, `META_MESSENGER_SCOPES`, `META_INSTAGRAM_SCOPES`, `META_PAGE_MESSAGING_SERVICE_WINDOW_HOURS`, `META_CAPI_*`
- **Billing:** `STRIPE_*`, `PAYHERE_*`, `SELLORA_SUBSCRIPTION_*`, `SELLORA_AI_ELIGIBILITY_ENFORCEMENT`, `SELLORA_CREDIT_METERING_ENABLED`, `SELLORA_CREDIT_METERING_ENFORCEMENT`, `SELLORA_CREDIT_CONVERSION_*`, `SELLORA_WELCOME_CREDIT_*`, `SELLORA_PURCHASED_CREDIT_EXPIRY_MONTHS`, `SELLORA_LOW_CREDIT_THRESHOLD_PERCENT`, `SELLORA_PAYMENT_TOPUP_ENABLED`, `SELLORA_BILLING_*`, `SELLORA_RENEWAL_REMINDER_DAYS`, `SELLORA_RESERVATION_EXPIRY_GRACE_MINUTES`
- **Other:** `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED`, `SELLORA_INBOUND_*`, `SELLORA_PRODUCT_IMAGE_MAX_BYTES`, `FEEDER_INTEGRATION_*`, `FEEDER_CATALOG_CACHE_TTL_SECONDS`, `FEEDER_WEBHOOK_*`

---

## 2. Database

**Migrations:** 66 files in `database/migrations`. Which are applied in production is UNVERIFIED. Some constraints are created only on PostgreSQL, so SQLite tests do not cover them.

"Parent" means the table has no tenant column and is protected only through its parent row.

### 2.1 Identity, tenancy and framework

| Table | Purpose and key columns | `business_id` | Main indexes |
|---|---|---|---|
| `users` | Accounts, `is_platform_admin` | No (global) | unique `email` |
| `businesses` | Tenants: name, currency, timezone, `is_active`, `billing_owner_id` | Is the tenant | unique `slug` |
| `business_memberships` | User to tenant, `role`, `is_active` | Yes | unique (`business_id`,`user_id`) |
| `business_module_entitlements` | Per-tenant module switches | Yes | unique (`business_id`,`module`) |
| `security_audit_events` | Audit events, IP, metadata | Nullable | event, business and user by date |
| `sessions`, `password_reset_tokens`, `cache`, `cache_locks`, `jobs`, `job_batches`, `failed_jobs` | Framework | No | framework defaults |

`password_reset_tokens` exists, but no reset route uses it.

### 2.2 Conversations, AI and Meta connection

| Table | Purpose and key columns | `business_id` | Main indexes |
|---|---|---|---|
| `conversations` | Thread, channel, status, assignee, `platform_connection_id` | Yes | business + status, needs_human, channel, last_message_at, assignee |
| `messages` | Role, content, `provider_message_id`, delivery status | Parent | partial unique `provider_message_id` (pgsql) |
| `conversation_events` | Handover and agent events | Yes | business + conversation, business + type |
| `chatbot_settings` | Active or paused status | Yes | unique `business_id` |
| `business_knowledge` | Policies, bank details, approval fingerprint | Yes | unique `business_id` |
| `business_faqs`, `business_faq_pending_questions` | Approved answers and unanswered questions | Yes | business + status |
| `platform_connections` | Meta assets, encrypted credentials | Yes | partial unique (`platform`,`external_account_id`) for active rows (pgsql) |
| `platform_oauth_states` | Single-use OAuth state | Yes | unique `state` |
| `platform_oauth_pending_selections` | Encrypted asset choices | Yes | unique `selection_token` |
| `platform_webhook_events` | Raw webhook payloads | Nullable | unique (`platform`,`dedupe_key`) |
| `conversation_follow_up_settings` | Follow-up rules | Yes | unique `business_id` |
| `conversation_follow_ups` | Scheduled follow-ups | Yes | unique `idempotency_key` |
| `staff_inbox_items` | Staff review tasks | Yes | unique per subject and reason |
| `ai_request_events` | AI telemetry | Nullable, no FK | business + date |

### 2.3 ERP

| Table | Purpose and key columns | `business_id` | Main indexes |
|---|---|---|---|
| `categories` | Product groups | Yes | unique (`business_id`,`name`) |
| `products` | Name, SKU, image, external key | Yes | unique (`business_id`,`sku`) |
| `product_variants` | Price, cost, minimum price, stock | Parent | **unique `sku` across all tenants** |
| `stock_movements` | Stock ledger | Yes | unique (`business_id`,`idempotency_key`) |
| `customers`, `suppliers` | Contacts | Yes | business + active, business + name |
| `orders` | Status, totals, delivery fee, payment status | Yes | unique (`business_id`,`idempotency_key`) |
| `order_items` | Price snapshots, fulfilled quantity | Parent | parent FK |
| `order_payments` | COD and bank evidence | Yes | unique reference and idempotency key per business |
| `order_lifecycle_events` | Order history | Yes | business + order |
| `fulfilment_batches` / `fulfilment_batch_lines` | Stock issue batches | Yes / Parent | unique idempotency key per business |
| `order_delivery_outcomes` / `order_delivery_outcome_lines` | Delivered, failed, corrections | Yes / Parent | unique idempotency key; one void per outcome |
| `order_quantity_resolutions` / `order_quantity_resolution_lines` | Quantity that will never be issued | Yes / Parent | unique idempotency key |
| `delivery_fee_rules` | Fee rules | Yes | business + active + priority |
| `purchases` / `purchase_items` | Supplier receipts | Yes / Parent | business + status; unique purchase + variant |
| `expenses` | Expenses | Yes | business + date |
| `courier_connections`, `courier_shipments` | Courier data (not used by any UI) | Yes | unique provider; unique idempotency key |

### 2.4 Integrations and attribution

| Table | Purpose | `business_id` | Main indexes |
|---|---|---|---|
| `commerce_connections` | Shopify/WooCommerce credentials | Yes | unique (`business_id`,`provider`) |
| `commerce_sync_events` | Store webhook events | Yes | unique connection + event |
| `feeder_connections` | Encrypted Feeder grant | Yes | unique `grant_uuid`; one active per business (pgsql) |
| `feeder_webhook_events` | Feeder delivery events | Yes | unique connection + event |
| `feeder_webhook_nonces` | Replay protection | No (global) | unique `nonce_hash` |
| `conversation_attributions`, `order_attributions` | Ad referral and link to order | Yes | `ctwa_clid`, `source_id`; unique `order_id` |
| `meta_marketing_connections` | Ad account token, CAPI dataset | Yes | unique `business_id` |
| `meta_ad_entities`, `meta_ad_insight_days` | Synced ads and daily spend | Yes | unique per connection and entity |
| `meta_conversion_events` | CAPI outbox | Yes | unique order + kind; unique `event_id` |

### 2.5 Billing

| Table | Purpose | `business_id` | Main indexes |
|---|---|---|---|
| `billing_owners` | User who pays for one or more businesses | No (user) | unique `owner_user_id` |
| `billing_plans`, `business_billing_plan_assignments` | Admin-assigned AI allowance plans | No / Yes | unique plan `code` |
| `billing_subscriptions` | Paid periods | Yes | unique idempotency key |
| `billing_credit_allocations`, `billing_credit_reservations`, `billing_credit_ledger_entries` | Prepaid AI credits | Yes | unique idempotency key |
| `ai_provider_usage_attempts` | Cost per AI call | Yes | unique idempotency key |
| `ai_usage_ledger_entries`, `ai_usage_billing_period_summaries` | Allowance usage | Yes | unique period per business |
| `ai_cost_reconciliation_records`, `billing_reporting_daily_summaries` | Cost reporting | Nullable | unique key; unique business + date |
| `ai_model_rate_cards`, `billing_fx_rate_rules` | Cost configuration | No (global) | unique version |
| `billing_low_credit_notifications`, `billing_notifications` | Notices | Yes / Nullable | unique dedupe key |
| `billing_payment_purchases`, `billing_stripe_customers` | Stripe purchases | Yes | unique checkout session |
| `billing_stripe_webhook_events` | Stripe event log | No (global) | unique `stripe_event_id` |
| `billing_payhere_agreements`, `billing_payhere_notifications` | PayHere recurring billing | Yes / Nullable | unique order; one applied row per payment |
| `subscription_enquiries` / `subscription_enquiry_events` | Bank-transfer sales flow | Nullable / Parent | unique `reference` |

---

## 3. Multi-tenancy and authentication

### 3.1 Tenant creation and joining

| Item | Status | Evidence |
|---|---|---|
| Register, then create a business | WORKING | `RegisteredUserController`; `BusinessController::store`; `BusinessService::createWithMembership` |
| Several businesses per user, with switching | WORKING | `SwitchBusinessController`, `BusinessContext::activate` |
| Invite or remove team members | MISSING | No route in `routes/web.php`. `BusinessService::addMembership` is called only when a business is created |
| Password reset | MISSING | No route |
| Email verification | MISSING | `MustVerifyEmail` is commented out in `app/Models/User.php:5` |
| Two-factor login | MISSING | No code found |

### 3.2 Roles and permissions: MISSING

- Every creator gets the role `member` (`BusinessController::CREATOR_ROLE`). Policies never read `role`; `OrderPolicy` and `ConversationPolicy` check active membership and `business_id` only.
- Any member can therefore approve payments, change bank details, connect accounts and export customers.
- Exception: starting Stripe or PayHere billing requires the billing owner (`BillingOwnerService::assertUserOwnsBusinessBilling`).
- Platform admin is a separate flag, checked by `EnsurePlatformAdmin`.
- The project rules list the role matrix as undecided, so this needs an owner decision.

### 3.3 How a request gets its tenant

`BusinessContext::resolveFromRequest` reads a header, route value, input, session or first membership, then **always verifies** active membership and an active business. A client-supplied ID is only a hint.

### 3.4 Route check by group

Every route is listed one by one in **Appendix A**.

**Tenant routes.** All use `auth` + `business.context`. Scoped = query or policy restricted to the current business.

| Routes | Auth | Authorization | Tenant scoped |
|---|---|---|---|
| `GET /workspace/search` | Yes | Membership | Yes |
| `GET /sales`, `/sales/{order}` | Yes | OrderPolicy | Yes |
| `GET /inbox` | Yes | StaffInboxItemPolicy | Yes |
| `GET /conversations`, `/conversations/{id}`, `/conversations/proof`; `POST` claim, takeover, resolve, reopen, reply, notes, resume-ai | Yes | ConversationPolicy | Yes |
| `POST /api/chat/conversations`, `GET /api/chat/conversations/{id}`, `POST .../messages` | Yes | ConversationPolicy, throttled | Yes |
| `GET /billing/usage`, `/billing/top-up`, checkout success/cancel; `POST /billing/checkout/subscription`, `/top-up` | Yes | Membership; POST needs billing owner | Yes |
| `GET /billing/payhere/subscribe`, `/return`, `/cancel`; `POST subscribe`, `cancel-auto-renewal` | Yes | POST needs billing owner | Yes |
| `GET /chatbot`, `/chatbot/analytics`, platform setup; `POST` activate, pause, manual-connect, disconnect, verify | Yes | ChatbotSetting and PlatformConnection policies | Yes |
| `/chatbot/knowledge` (GET, PUT, approve), `/chatbot/faqs*`, `/chatbot/follow-ups` | Yes | Knowledge, FAQ and setting policies | Yes |
| `/integrations/meta/oauth/*` (start, callback, select) | Yes | Policy, plus state bound to user, business and platform | Yes |
| `/products*`, `/categories*`, product and variant images | Yes | Product and Category policies | Yes |
| `/inventory*`, `/suppliers*`, `/purchases*`, `/expenses*` | Yes | Matching policies | Yes |
| `/orders*` including confirm, fulfil, deliveries, void, redeliver, quantity-resolutions, cod-collect, bank-evidence | Yes | OrderPolicy | Yes |
| `POST /payments/{id}/decide`, `GET /payments/{id}/evidence` | Yes | OrderPolicy and `business_id` check | Yes |
| `/customers*`, `/delivery-fees*`, `/settings` | Yes | Matching policies | Yes |
| `/integrations/commerce` (GET, connect, disconnect, pull) | Yes | **Weak:** writes use `viewAny` on Order | Yes |
| `/integrations/meta-ads*` (connect, disconnect, sync, conversions) | Yes | **Weak:** writes use `viewAny` on Order | Yes |
| `/integrations/feeder` (GET, connect, revoke) | Yes | FeederConnectionPolicy | Yes |
| `GET /reports`, `GET /reports/sales.csv` | Yes | OrderPolicy; any member can export | Yes |

**Signed in, without tenant context:** `GET /dashboard`, `GET /businesses/create`, `POST /businesses`, `POST /business/switch` (membership checked), `POST /sign-out`.

**Platform admin (`auth` + `platform.admin`):** all `/admin/*` routes for businesses, modules, analytics, plans, assignments, usage, profitability, Stripe health, enquiries and subscriptions. These are intentionally cross-tenant.

**Public**

| Route | Protection |
|---|---|
| `/`, `/privacy-policy`, `/terms-of-service`, `/session-expired`, `/up`, `GET /api/health` | None needed |
| `/sign-in`, `/register`, `/admin/sign-in` | Guest only; POST limited to 10/min per IP |
| `/pricing/enquire` (GET, POST), `/thanks` | POST throttled |

**Webhooks**

| Route | Authentication | Throttle | How the tenant is found |
|---|---|---|---|
| `GET/POST /integrations/meta/webhook` | Verify token / HMAC-SHA256 | Yes | **Unsafe for batches, see 3.6** |
| `POST /integrations/commerce/shopify/{token}`, `/woocommerce/{token}` | URL token + HMAC | **No** | Connection |
| `POST /integrations/stripe/webhook` | Stripe signature | **No** | Stored purchase |
| `POST /integrations/payhere/notify` | md5sig | Yes | Stored agreement |
| `POST /integrations/feeder/webhook` | HMAC, timestamp, nonce and grant token | Yes | Verified grant |

**Background jobs, files and realtime**

| Item | Tenant scoped |
|---|---|
| Meta inbound job | **No, for batched payloads (3.6)** |
| WhatsApp/Page outbound, follow-ups, ads sync, CAPI, billing email, Feeder jobs | Yes, through the stored row's business |
| Product images, payment evidence | Yes. Private disks, served by checked controllers |
| Inbound customer media | Private disk. No route serves it |
| Realtime channels | None exist |

### 3.5 Database-level isolation: MISSING

No row level security or policies exist in the migrations, and no global tenant scope was found on the models. Isolation depends on every query being written correctly.

### 3.6 Places where one tenant can affect another

1. **Critical: batched Meta webhooks.** `MetaWebhookIngestService::extractExternalAccountId` (lines 219-252) uses only the **first** phone number or Page ID. `WhatsAppInboundProcessor` (from line 93) and `MetaPageMessagingInboundProcessor` (from line 46) then process **every** entry with that one connection. If one delivery contains two tenants, tenant B's messages are stored under, and answered by, tenant A. How often Meta sends such batches is UNVERIFIED.
2. **Medium: variant SKU is unique across all tenants** (`2026_09_13_000001_create_products_tables.php:23`). One tenant's SKU blocks another's, and the error reveals that it exists.
3. **Low: business names are globally unique through `slug`** (`StoreBusinessRequest`), which reveals that a similar name is registered.

No cross-tenant read or write was found in the web controllers.

---

## 4. Meta connection

### 4.1 Linking methods

| Channel | Method | Status | Detail |
|---|---|---|---|
| WhatsApp | Manual paste of WABA ID, phone ID and token | WORKING, with a trap | `WhatsAppManualConnectionService`. Line 66 subscribes **the app that issued the token**. A token from the tenant's own Meta app sends webhooks to that app, not BizBot |
| WhatsApp | Facebook Login OAuth | PARTIAL | Off by default (`META_OAUTH_LIVE_ENABLED`) |
| WhatsApp | Embedded Signup | MISSING | Stated in `WhatsAppCloudProvider.php:27,62` |
| Messenger | Facebook Login | PARTIAL | Off by default. The Page is never subscribed to webhooks, so messages do not arrive without manual setup |
| Instagram | Facebook Login | PARTIAL | Same gap. Sends to `/{instagram id}/messages` (`MetaPageMessagingApiClient.php:46`); whether that works with the stored Page token is UNVERIFIED |
| Any | Facebook Login for Business (`config_id`) | MISSING | Not in `MetaFacebookLogin` |

### 4.2 Scopes

- **WhatsApp:** `whatsapp_business_management`, `whatsapp_business_messaging`, `business_management`
- **Messenger:** `pages_messaging`, `pages_show_list`, `pages_manage_metadata`
- **Instagram:** `instagram_basic`, `instagram_manage_messages`, `pages_show_list`, `pages_messaging`

`granted_scopes` stores the scopes requested, not those actually granted.

### 4.3 Graph API version

| Place | Version |
|---|---|
| `MetaGraphClient`, `MetaFacebookLogin`, `WhatsAppCloudApiClient`, `MetaPageMessagingApiClient`, `MetaConversionsApiClient` | `META_GRAPH_VERSION`, default `v21.0` |
| `MetaAdsSpendSyncService.php:86` and `:153` | **Hard-coded `v21.0`** |

v21.0 dates from late 2024. Whether it is still accepted for each API, especially Marketing, is UNVERIFIED and should be checked in Meta's changelog.

### 4.4 Tokens and disconnect

| Item | Finding |
|---|---|
| Messaging tokens | Encrypted (`PlatformConnection.credentials`) |
| OAuth choices, Feeder grant | Encrypted |
| Ads and store credentials | Encrypted |
| `commerce_connections.webhook_secret` | **Plain text** |
| Long-lived token exchange | MISSING (`fb_exchange_token` not found) |
| Refresh or expiry job | MISSING. `token_expires_at` is only displayed or used for health status |
| `appsecret_proof` | MISSING |
| Disconnect | PARTIAL. Clears local credentials; does not unsubscribe or revoke at Meta |

### 4.5 App Review

| Item | Status |
|---|---|
| Privacy policy, terms | WORKING (`/privacy-policy`, `/terms-of-service`) |
| Data deletion callback | MISSING. The privacy page says so (`privacy-policy.blade.php:349`) and describes a manual request instead |
| Deauthorize callback | MISSING |
| Published privacy contact | Incomplete (`privacy-policy.blade.php:375`) |
| App Review and Business Verification approval | UNVERIFIED |

---

## 5. Messaging pipeline

### 5.1 Receiving

| Item | Status | Evidence |
|---|---|---|
| Signature check | WORKING | `MetaWebhookVerifier`: HMAC-SHA256, constant-time compare, fails closed |
| Store before acknowledging | WORKING | `MetaWebhookController` returns 503 if storing fails |
| Duplicate handling | PARTIAL | Unique event key plus unique `messages.provider_message_id`. The event key joins **all** message IDs into a 255-character column (`MetaWebhookIngestService::extractProviderEventId`). A large batch would fail to store on PostgreSQL, return 503 and be retried |
| Inbound retry | WORKING | `ProcessPlatformWebhookEvent`: 5 tries, 5/15/30/60 s backoff |
| Ordering | MISSING | No per-conversation lock or queue. Quick messages can be answered in parallel or out of order |
| Job timing | PARTIAL | Queue `retry_after` defaults to 90 s (`config/queue.php:71`), but the runbook starts workers with `--timeout=120`. A job running over 90 s can be picked up twice |
| Tenant routing | **Unsafe for batches** | See 3.6 |

### 5.2 Sending

| Item | Status | Evidence |
|---|---|---|
| WhatsApp text | WORKING | `WhatsAppOutboundDispatcher`, `WhatsAppCloudApiClient` |
| Messenger / Instagram text | PARTIAL | Code exists; onboarding is incomplete (4.1) |
| Retry on 429, 5xx or network error | MISSING | Send jobs have `tries = 1`; the message becomes `action_required` for staff |
| WhatsApp 24-hour window | PARTIAL | `WhatsAppMessagingWindow`. When closed, one **global** template (`META_WHATSAPP_FALLBACK_TEMPLATE_NAME`) is sent **instead of** the real text. Templates belong to each tenant's WABA, so a single name will not suit all tenants |
| Template management | MISSING | No UI or sync |
| Messenger/Instagram window | WORKING | `MetaPageMessagingWindow` blocks sends outside it. No message tags |
| WhatsApp delivery status | PARTIAL | sent, delivered, read, failed handled. A status arriving before the message ID is saved is lost |
| Messenger/Instagram status | MISSING | Receipts are ignored |

### 5.3 Outbound messages per customer message

| Case | Messages |
|---|---|
| Normal WhatsApp reply | 1 (an order summary is added to the same message) |
| WhatsApp message that looks like a photo request | 2 (text plus image or "not available" notice) |
| Messenger or Instagram | 1 |
| Conversation with staff | 0 from the bot |
| Later follow-ups | Up to `max_follow_ups`, only if `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED` is on (default off) |

Long replies are not split or length-checked.

### 5.4 Images, voice and comments

| Item | Status | Evidence |
|---|---|---|
| WhatsApp image understanding | WORKING | `InboundMediaMessageService`, Gemini vision |
| WhatsApp voice | MOCK/STUB | Only mock and unavailable drivers (`AppServiceProvider.php:88-95`). By default the customer gets a notice and the chat goes to staff |
| Staff viewing customer images or voice | MISSING | No route or view |
| Messenger/Instagram attachments | MISSING | Internal note only: no reply and no handover |
| WhatsApp location, sticker, document, button | MISSING | `persistUnsupportedInbound`: internal note only |
| Comment replies | MISSING | Module marked "not built yet" (`BusinessModule.php:44`) |

### 5.5 Cases where the customer gets silence

1. **They ask for a human.** The notice is saved with role `system`, and only `assistant` messages are sent (`ConversationManager.php:94`, `WhatsAppInboundProcessor.php:397`).
2. **AI is blocked by credit or plan.** Same cause (`ConversationManager.php:193`).
3. **They return after a chat was resolved.** The same conversation is reused with AI off. It is not reopened or flagged (`PlatformConversationResolver`).
4. **One AI timeout on Messenger/Instagram.** Handover is delayed for retry only on WhatsApp (`ConversationManager.php:246`), so the chat goes to staff and the retry is suppressed.

---

## 6. AI agent

### 6.1 Setup

| Item | Finding |
|---|---|
| Provider | Google Gemini only (`AppServiceProvider.php:75-84`). Default model `gemini-3.6-flash` |
| Prompts in use | `resources/ai/prompts/sales/sales_agent_tenant_v1.md`, `extraction/order_extraction_v1.md` |
| Unused prompts | `sales/sales_agent_v1.md`, `system/sales_agent_v1.md`, `handover/human_handover_v1.md` |
| Per-tenant customisation | WORKING: business knowledge, FAQs, instructions, bank details. Approval is required before activation |
| Tool or function calls | MISSING. Data is placed in the prompt instead |
| Calls per message | 1 reply, plus 1 order-extraction call after a successful reply, plus 1 vision call for images |

### 6.2 On/off control: broken

- **"Pause chatbot" does not stop replies.** `ChatbotControlCenterService::pause` only saves a status. Neither inbound processor nor either dispatcher reads it. They check only the module entitlement, conversation status and connection (`WhatsAppInboundProcessor.php:286-289`, `MetaPageMessagingInboundProcessor.php:159-162`).
- For the same reason, the bot can reply **before activation**, so the knowledge approval gate can be bypassed.
- **Deactivating a tenant does not stop its bot either.** `BusinessService::deactivate` changes only `is_active`, which the message path never checks.
- Controls that do work: disabling the Chatbot module (platform admin only), disconnecting the channel, or taking over each conversation.
- Existing tests check only that the paused status is saved.

### 6.3 Products, stock and price

- `SalesContextService` loads the tenant's active products, variants, prices and stock from the database for every reply.
- **The whole catalogue** and the **whole conversation history** are sent every time, without a limit (`SalesContextService.php:84`, `ConversationManager.php:223`). Cost and delay grow without a ceiling.
- **Can the AI state a wrong price or stock level? Yes.** The prompt forbids it, but the reply text is not checked against the database.
- **Can it create an order with a wrong price? No.** `OrderProposalValidator` and `OrderLineResolver` re-price from the catalogue and enforce the minimum price.

### 6.4 Orders from chat

| Item | Finding |
|---|---|
| Who confirms | AI creates `proposed` only. A signed-in staff member confirms |
| Stock reservation | None. Confirmation checks stock but ignores other confirmed, unfulfilled orders, so overselling is possible. The locked rules say confirmation does not deduct stock |
| Duplicate protection | PARTIAL. An open proposal is reused. After staff confirm it, a later message can create another, because the key is per message (`ChatOrderProposalPipeline.php:137`) |
| Customer changes to an order | Not applied automatically |
| Customer record | Not linked or created; `customer_id` stays empty |

### 6.5 Handover

| Item | Status |
|---|---|
| Triggers | English phrases plus one broad Sinhala phrase, AI failure, unknown photo request, media failure, insufficient stock. No Tamil phrases |
| AI says "a teammate will help" | Does **not** trigger a handover |
| Bot pauses in that conversation | WORKING |
| Resume | Manual (`resumeAi`) |
| Staff notification | MISSING. No email, push or realtime alert; staff must check the inbox |
| Staff reply from phone or Page inbox | Does not pause the bot; echoes are ignored (`MetaPageMessagingInboundProcessor.php:62`) |
| Takeover race | The Messenger/Instagram dispatcher does not recheck for takeover before sending |

### 6.6 Cost, limits and prompt injection

| Item | Finding |
|---|---|
| Cost tracking per tenant | WORKING in code (`ai_provider_usage_attempts`), when metering is on and rate cards exist |
| Limits | **All three switches default to off:** `SELLORA_AI_ELIGIBILITY_ENFORCEMENT`, `SELLORA_CREDIT_METERING_ENABLED`, `SELLORA_CREDIT_METERING_ENFORCEMENT`. Without them AI use is unlimited |
| Prompt injection | PARTIAL. Prompt wording only |
| Secret in the prompt | `lowest_acceptable_price` is included (`SalesContextService.php:260`), so a customer may be able to extract it |

---

## 7. ERP

### 7.1 Features

| Feature | Status | Evidence | Gaps |
|---|---|---|---|
| Products, categories | WORKING | `ProductController`, `ProductCatalogService` | |
| Variants | PARTIAL | `ProductCatalogService` | SKU is unique across all tenants |
| Inventory | WORKING | `StockMovementService`: ledger, row locks, idempotency | No reservation |
| Orders | PARTIAL | `OrderService` | No cancel |
| Customers | WORKING | `CustomerController`, `CustomerInsightService` | Chat orders are not linked |
| Delivery fees | WORKING | `DeliveryFeeRuleService`, `DeliveryFeeResolver` | |
| Fulfilment | WORKING | `FulfilmentService`: partial batches, locks | |
| Delivery outcomes | WORKING | `OrderDeliveryService` | Failed delivery does not restock |
| Courier | MOCK/STUB | `CourierBookingService`; the registry is empty (`AppServiceProvider.php:100`) | No provider, route or UI |
| Returns, refunds | MISSING | No route or status | Excluded by current rules |
| COD and bank payments | WORKING | `OrderPaymentService` | Any member can approve |
| Customer online payment | MISSING | | |
| Invoices, packing slips | MISSING | No route | |
| Purchases, suppliers, expenses | WORKING | Matching controllers and services | |
| Reports | PARTIAL | `BusinessReportService`: sales, stock, expenses, sales CSV | No profit or cost of goods |

### 7.2 State machines

```text
Order:      draft ----> confirmed
            proposed -> confirmed
            (no cancelled, returned or refunded state)

Payment:    COD:   pending -> paid            (after at least 1 unit is fulfilled)
            Bank:  pending -> under_review -> paid | rejected | insufficient
            Order: unpaid | under_review | partially_paid | paid

Fulfilment: none -> partial -> completed      (stock is deducted here)
Delivery:   delivered | failed | redelivered | voided   (append-only history)
Purchase:   draft -> received                 (stock is added here)
```

A proposed or confirmed order cannot be cancelled in the system.

---

## 8. Ads manager and attribution

### 8.1 Ads features

The module is a **read-only spend report**, not an ads manager.

| Feature | Status |
|---|---|
| Connect an ad account | PARTIAL. Token and `act_` ID are pasted and not verified on connect |
| List ad accounts | MISSING |
| Read campaigns, ad sets, ads, daily spend | PARTIAL (`MetaAdsSpendSyncService`) |
| Creatives, budgets | MISSING |
| Create, edit, pause | MISSING |
| Lead Forms, lead retrieval, `leadgen_id` | MISSING (no match in code) |
| Custom audiences | MISSING |
| ROAS report | PARTIAL (`RoasReportingService`) |

Sync defects:
1. **One failure stops it permanently.** A failure sets status `error`, while both the hourly job and manual sync need `connected`. The tenant must reconnect.
2. **Currency is always saved as `LKR`** (line 210). ROAS is wrong for accounts in another currency.
3. **No paging:** 100 entities and 500 insight rows at most.

### 8.2 Attribution

| Item | Status |
|---|---|
| `ctwa_clid` and referral saved from WhatsApp | WORKING (`ConversationAttributionService::captureWhatsAppReferral`) |
| Linked to the order | WORKING (`order_attributions`) |
| Later ad clicks in the same chat | Discarded; first click only |
| Messenger/Instagram referrals | MISSING |

### 8.3 Conversions API

| Item | Finding |
|---|---|
| Business messaging | WORKING in code, **off by default** (`META_CAPI_ENABLED`) and needs per-tenant opt-in |
| Event and timing | `Purchase` only, when a WhatsApp order is fully delivered |
| Deduplication | Unique `event_id`, one event per order, outbox with bounded retries |
| CRM and web events | MISSING |

---

## 9. SaaS business layer

| Item | Status | Finding |
|---|---|---|
| Plans | PARTIAL | One subscription price from configuration (default LKR 2990). Separate AI allowance plans are assigned by an admin |
| Free trial | MISSING | Welcome credits (default 2000, 3 months) are given only after the first **paid** activation |
| Bank transfer | WORKING, manual | Default mode `enquiry`: the customer enquires, then an admin verifies and activates (`SubscriptionEnquiryService`) |
| PayHere recurring | WORKING in code | Signature, amount and replay checks; renewals are confirmed through the PayHere API or held for review (`PayHereNotificationProcessor`). Live status UNVERIFIED |
| Stripe | WORKING in code | Checkout, renewals, disputes and refunds (`StripeWebhookProcessor`). Live status UNVERIFIED |
| Credit top-up | WORKING in code, **off by default** | `SELLORA_PAYMENT_TOPUP_ENABLED` |
| Usage metering | WORKING in code, **off by default** | Reserve, settle, release (`AiCreditMeteringService`) |
| Limit enforcement | WORKING in code, **off by default** | See 6.6 |
| Super-admin panel | WORKING | `/admin/*`: tenants, modules, plans, usage, profitability, enquiries, subscriptions |
| Admin credit adjustment | PARTIAL | `CreditAllocationService::allocateAdminAdjustment` exists, but no admin route uses it |
| Onboarding | PARTIAL | `TenantOnboardingChecklistService` covers product, knowledge, plan and activation. **It has no "connect a channel" step** |
| Audit log | PARTIAL | `SecurityAuditLogger` records sign-in, registration, business creation and switching, module changes, order confirmation, delivery records and corrections, quantity resolutions, AI blocks and billing actions. **Not recorded:** tenant activation/deactivation, plan changes, payment approvals, bank-detail and settings changes, channel connect/disconnect, exports, failed logins. No viewing screen |
| Billing emails | WORKING in code, off by default | `SELLORA_BILLING_EMAIL_ENABLED` |

**What happens on expiry**
- With default settings: nothing is blocked. The billing page still says AI replies are paused, which is untrue.
- With metering and enforcement on: AI stops. The ERP stays fully usable and tenants are never deactivated automatically.

**Billing problems**
1. **Renewals add no AI credits** (`SubscriptionBillingService::activateNextPaidPeriod`). With enforcement on and top-up off, a paying customer loses AI once the welcome credits are used or expire, and has no way to buy more.
2. Welcome credits are keyed per business (`welcome:{business_id}`), not per billing owner. An owner with several businesses may receive them again by activating later periods through another business.
3. Refunding or disputing a Stripe **subscription** payment does not end the paid period. Only top-up credits are restricted.

---

## 10. Integrations

| Item | Status | Finding |
|---|---|---|
| Public API and API keys | MISSING | `routes/api.php` has only `GET /health` |
| Outgoing webhooks to customers | MISSING | |
| Incoming webhooks | See 3.4 | All verify a signature or secret. Stripe and commerce have no rate limit |
| Shopify | PARTIAL | Product pull exists. The webhook secret is randomly generated by BizBot (`CommerceConnectionService.php:56`), but Shopify signs with its own secret, so its webhooks will probably fail with 401 (not tested live). API version fixed at `2024-10` |
| WooCommerce | PARTIAL | Product pull and webhook exist. Webhooks must be created by hand |
| Both stores | PARTIAL | First variant only, at most 50 products, no stock sync, no order sync |

### Feeder

| Capability | Status | Evidence |
|---|---|---|
| Connect, check, revoke with a grant token | WORKING | `FeederConnectionService` |
| Signed API client | WORKING | `FeederIntegrationClient`: HMAC, timestamp, nonce |
| Read the product catalogue | PARTIAL | `FeederCatalogService`: short cache, for chatbot discovery. No screen and no import into products. The catalogue has no stock figure in the normalised product data |
| Delivery webhook (delivered, failed, cancelled) | WORKING in code, off by default | `FeederWebhookReceiver`, `FeederWebhookEventProcessor`: strong authentication, replay protection, tenant taken from the grant |
| Reported cancellation | PARTIAL | Creates a staff review task; changes nothing |
| **Send an order to Feeder** | **MISSING** | The client has no order method |
| Stock, price, tracking and COD settlement sync | MISSING | |

**Main gap:** the delivery webhook matches on BizBot's order number, but BizBot never sends its orders to Feeder. Someone must type that number into Feeder for a match. Orders also need a local product variant, so a Feeder product cannot be ordered through the AI unless it is created in BizBot too.

Whether Feeder's side matches this contract is UNVERIFIED.

---

## 11. Production quality

### 11.1 Security

| Area | Finding |
|---|---|
| SQL injection | None found. Raw expressions are fixed strings or use bindings |
| XSS | None found. Unescaped output is limited to an icon component, a text email and framework pagination |
| **SSRF** | **High.** A tenant-supplied `shop_domain` is requested by the server (`CommerceProductSyncService.php:309,333`) with no check for private or internal addresses |
| File uploads | Good. MIME and size checks, private storage |
| CSV export | Good. Cells are sanitised (`CsvCellSanitizer`) |
| CSRF | Good. Only exact webhook paths are exempt |
| Secrets in git | None found. Only `.env.example` is tracked; common key patterns were searched across all commits. This does not rule out other secret formats |
| Session | Cookie `secure` flag depends on `SESSION_SECURE_COOKIE`; production value UNVERIFIED |
| Login | Throttled. No 2FA, including for platform admins |
| Personal data | Raw webhook payloads are kept with no purge; customer media purge is not scheduled |

### 11.2 Operations

| Area | Status | Finding |
|---|---|---|
| Error handling | WORKING | Failures are caught, redacted and logged |
| Logging | PARTIAL | Local file logging by default |
| Monitoring and alerts | MISSING | No error tracker, queue-depth alert or failed-job alert. `/up` and `/api/health` exist |
| Backups | PARTIAL | PostgreSQL is dumped only when `deploy.sh` migrates. No scheduled, off-server or uploaded-file backup is defined. The new release script takes none |
| Rollback | PARTIAL | The release script restores the previous code, not the database |
| CI | WORKING | Tests and a PostgreSQL concurrency group. Results not checked |

### 11.3 Tests

There are 124 feature and 10 unit test files. They cover tenant isolation, orders, stock concurrency, billing, webhooks and Feeder. None were run. Not covered, based on the code found: a batched webhook with two tenants, a paused chatbot staying silent, and a deactivated tenant staying silent.

### 11.4 Performance risks

1. Full catalogue and full history in every AI prompt.
2. All webhook, AI and sending jobs share the default queue, so one busy tenant can delay everyone.
3. Reports and CSV export load all matching orders into memory (`BusinessReportService`).
4. The follow-up scan (`ConversationFollowUpService::scanBusiness`) always takes the 100 lowest-ID idle AI chats, with no filter for chats already fully followed up, so newer chats can be missed.

### 11.5 Dead or duplicated code

- `IntentDetector`, `ResponseGenerator`: stubs
- `ProductKnowledgeService`: appears to be legacy test-data code
- Three unused prompt files (6.1); `PlaceholderController` has no route
- Courier services and tables have no entry point
- WhatsApp and Page inbound processors repeat most of the same logic, and have already drifted apart (AI failure and takeover handling)
- Two overlapping AI limit systems: allowance plans and prepaid credits
- Two deployment methods with different safety steps

---

## 12. Summary

### 12.1 Feature table

| Feature | Status | Evidence | What is missing |
|---|---|---|---|
| Sign-up and create tenant | WORKING | `BusinessController` | Email verification |
| Team invites | MISSING | `routes/web.php` | Everything |
| Roles and permissions | MISSING | `app/Policies` | Role matrix |
| Password reset | MISSING | `routes/web.php` | Everything |
| Tenant isolation (web) | WORKING | `BusinessContext`, policies | Database-level protection |
| Tenant isolation (webhooks) | PARTIAL | `MetaWebhookIngestService` | Per-entry routing |
| WhatsApp connection | PARTIAL | `WhatsAppManualConnectionService` | Embedded Signup |
| Messenger, Instagram connection | PARTIAL | `MessengerProvider`, `InstagramMessagingProvider` | Page subscription, long-lived tokens |
| WhatsApp AI text replies | WORKING | `WhatsAppInboundProcessor` | Ordering, send retry |
| Messenger, Instagram AI replies | PARTIAL | `MetaPageMessagingInboundProcessor` | Onboarding, attachments, statuses |
| Pause chatbot | UI ONLY | `ChatbotControlCenterService::pause` | Enforcement |
| Image understanding | WORKING | `InboundMediaMessageService` | Staff viewing |
| Voice | MOCK/STUB | `AppServiceProvider.php:88` | A real provider |
| Comment replies | MISSING | `BusinessModule.php:44` | Everything |
| Template messages | PARTIAL | `WhatsAppMessagingWindow` | Per-tenant templates |
| AI order proposals | WORKING | `ChatOrderProposalPipeline` | Duplicate and change handling |
| Human handover | PARTIAL | `HumanHandoverService` | Customer notice, staff alerts |
| Products, inventory, customers | WORKING | `app/Domain` | Variant SKU per tenant |
| Order lifecycle | PARTIAL | `OrderStatus` | Cancel |
| COD and bank payments | WORKING | `OrderPaymentService` | Approval permission |
| Returns, invoices | MISSING | | Everything |
| Courier | MOCK/STUB | `CourierProviderRegistry` | A real courier |
| Reports | PARTIAL | `BusinessReportService` | Profit |
| Ads manager | PARTIAL | `MetaAdsSpendSyncService` | Management, leads, audiences |
| Click-to-WhatsApp attribution | WORKING | `ConversationAttributionService` | Repeat clicks, other channels |
| Conversions API | WORKING, off by default | `MetaConversionDispatcher` | Other events |
| Subscription billing | WORKING in code | `app/Domain/Billing` | Trial, credits on renewal |
| Usage limits | PARTIAL | `config/sellora.php` | Switched on and tested |
| Super-admin panel | WORKING | `/admin/*` | Audit of tenant activation and plan changes |
| Shopify, WooCommerce | PARTIAL | `CommerceProductSyncService` | Variants, stock, working Shopify webhooks |
| Feeder connection and delivery updates | WORKING, webhook off by default | `Integrations/Feeder` | |
| Feeder order sending | MISSING | `FeederIntegrationClient` | Everything |
| Public API | MISSING | `routes/api.php` | Everything |
| Monitoring, scheduled backups | MISSING | `scripts/deploy`, `config/logging.php` | Everything |

### 12.2 Top 20 problems

**Critical**

| # | Problem | File | Suggested fix |
|---|---|---|---|
| 1 | Batched webhooks can put one tenant's messages in another tenant's account | `Chatbot/Integrations/Services/MetaWebhookIngestService.php:219` | Split each delivery by phone number or Page ID and resolve each part. Reject mismatches in both processors. Add a two-tenant test |
| 2 | "Pause chatbot" and "not activated" do not stop AI replies | `Chatbot/Integrations/WhatsApp/WhatsAppInboundProcessor.php:286`, `.../PageMessaging/MetaPageMessagingInboundProcessor.php:159` | Require an active chatbot status in one shared check, used before the AI call and again before sending |
| 3 | A deactivated tenant's bot keeps replying and costing money | `Businesses/Services/BusinessService.php:208` | Check `is_active` in the same shared check |
| 4 | AI limits are off by default, so use is unlimited | `config/sellora.php` (`billing`) | Set up rate cards, test, then enable. Fail deployment if they are off in production |

**High**

| # | Problem | File | Suggested fix |
|---|---|---|---|
| 5 | Messenger/Instagram tokens are not made long-lived, and Pages are not subscribed | `Chatbot/Integrations/Meta/Providers/MessengerProvider.php`, `InstagramMessagingProvider.php` | Exchange tokens, call `subscribed_apps`, check expiry daily |
| 6 | No Embedded Signup; a token from the tenant's own app sends webhooks elsewhere | `Chatbot/Services/WhatsAppManualConnectionService.php:66` | Add Embedded Signup. Until then, reject tokens from other apps using `debug_token` |
| 7 | No data deletion or deauthorize callback | `routes/web.php` | Add both signed callbacks before App Review |
| 8 | No password reset, team invites or roles | `routes/web.php`, `app/Policies` | Add reset and invites now; add roles after the owner decides the matrix |
| 9 | Customers get no reply when they ask for a human or AI is blocked | `Conversations/Services/ConversationManager.php:94,193` | Send an approved handover message |
| 10 | Returning customers are ignored after a chat is resolved | `Chatbot/Integrations/Services/PlatformConversationResolver.php` | Reopen on a new inbound message |
| 11 | Staff are not alerted about handovers | `Conversations/Services/HumanHandoverService.php` | Add email or push alerts |
| 12 | Paying customers can run out of AI credits with no way to buy more | `Billing/Services/SubscriptionBillingService.php` | Decide monthly credits, or enable top-up before enforcement |
| 13 | Server can be made to call internal addresses (SSRF) | `Commerce/Services/CommerceProductSyncService.php:309,333` | Allow only `*.myshopify.com` for Shopify; block private IPs and redirects for WooCommerce |
| 14 | No scheduled or off-server backups, and no monitoring | `scripts/deploy/lib.sh:338`, `config/logging.php` | Daily encrypted off-server backup of database and files, a restore test, an error tracker and queue alerts |
| 15 | Failed sends are not retried, and a job over 90 s can run twice | `Chatbot/Jobs/DispatchWhatsAppOutboundMessage.php:23`, `config/queue.php:71` | Retry only 429 and clearly unsent failures. Set `retry_after` above the worker timeout |

**Medium**

| # | Problem | File | Suggested fix |
|---|---|---|---|
| 16 | Full catalogue and history in every prompt; minimum price exposed to the model | `Chatbot/Services/SalesContextService.php:84,260` | Send relevant products and recent messages only. Keep the minimum price on the server |
| 17 | Orders cannot be cancelled, and confirmed stock can be oversold | `Orders/Enums/OrderStatus.php`, `Orders/Services/OrderService.php:218` | Owner decision, then add cancel and an "available to sell" check |
| 18 | Variant SKU is unique across tenants | `database/migrations/2026_09_13_000001_create_products_tables.php:23` | Add `business_id` to variants and make SKU unique per business |
| 19 | One ads sync failure stops syncing; currency is always LKR; version hard-coded | `Attribution/Services/MetaAdsSpendSyncService.php:86,153,210` | Keep retrying temporary errors, store the account currency, use the configured version |
| 20 | Customer media and raw webhook data are never purged | `routes/console.php`, `PurgeInboundChatMediaCommand.php` | Schedule the purge and add webhook payload retention |

### 12.3 Questions only the owner can answer

**Production**
1. Which values are set in production for the AI limit, live OAuth, CAPI, top-up and Feeder webhook switches?
2. Are all 66 migrations applied, and are the queue worker and cron job running?
3. Do backups exist outside this repository, and has a restore been tested?

**Meta**

4. Are Business Verification and App Review approved, and for which permissions?
5. Will BizBot act as a Tech Provider, and who pays Meta for WhatsApp messages: BizBot or the tenant?

**Product rules**

6. Which roles are needed, and who may approve payments, change bank details, export customers and connect channels?
7. When can an order be cancelled, and what happens to its stock and payment?
8. Should confirmed orders reserve stock?
9. What are the rules for returns and refunds?
10. Must the bot stay silent until a tenant activates it?

**Pricing**

11. How many AI credits come with each monthly renewal, and is there a free trial?
12. After expiry, should only AI stop, or the ERP too?
13. Are welcome credits per person or per business?

**Integrations**

14. How should orders reach Feeder: automatically on confirmation, or by staff? Which system owns stock and price?
15. Which courier comes first?
16. Must version 1 create and edit ads, or is spend reporting enough?
17. Which languages must handover detection and voice support?
18. How long should messages, media and webhook data be kept?

---

## Appendix A. Every route

Taken from `routes/web.php`, `routes/api.php` and the controller or FormRequest each route uses. All tenant routes also pass `business.context` (verified active membership). **weak** = a change that is allowed with only a read permission on orders. Policies check membership and business, not role (3.2).

| Method | Path | Handler | Authentication | Authorization | Tenant scoped |
|---|---|---|---|---|---|
| GET | `/` | `LandingController` | Public | None needed | n/a |
| GET | `/pricing/enquire` | `SubscriptionEnquiryController@create` | Public | None needed | n/a |
| POST | `/pricing/enquire` | `SubscriptionEnquiryController@store` | Public | None needed | n/a |
| GET | `/pricing/enquire/thanks` | `SubscriptionEnquiryController@thanks` | Public | None needed | n/a |
| GET | `/sign-in` | `AuthenticatedSessionController@create` | Guest | None needed | n/a |
| POST | `/sign-in` | `AuthenticatedSessionController@store` | Guest | None needed | n/a |
| GET | `/register` | `RegisteredUserController@create` | Guest | None needed | n/a |
| POST | `/register` | `RegisteredUserController@store` | Guest | None needed | n/a |
| GET | `/admin/sign-in` | `AuthenticatedSessionController@createAdmin` | Guest | None needed | n/a |
| POST | `/admin/sign-in` | `AuthenticatedSessionController@storeAdmin` | Guest | None needed | n/a |
| GET | `/integrations/meta/webhook` | `MetaWebhookController@verify` | Verify token | n/a | n/a |
| POST | `/integrations/meta/webhook` | `MetaWebhookController@receive` | HMAC signature | n/a | **No for batches (3.6)** |
| POST | `/integrations/commerce/shopify/{token}` | `CommerceWebhookController@shopify` | URL token + HMAC | n/a | Yes (connection) |
| POST | `/integrations/commerce/woocommerce/{token}` | `CommerceWebhookController@woocommerce` | URL token + HMAC | n/a | Yes (connection) |
| POST | `/integrations/stripe/webhook` | `StripeWebhookController` | Stripe signature | n/a | Yes (stored purchase) |
| POST | `/integrations/payhere/notify` | `PayHereNotifyController` | md5sig | n/a | Yes (stored agreement) |
| POST | `/integrations/feeder/webhook` | `FeederWebhookController` | HMAC + nonce + grant | n/a | Yes (grant) |
| GET | `/admin` | `AdminLandingController` | Login | Platform admin | Cross-tenant by design |
| GET | `/admin/analytics` | `PlatformAnalyticsController` | Login | Platform admin + `viewUsage(BillingPlan::class)` | Cross-tenant by design |
| GET | `/admin/businesses` | `BusinessDirectoryController@index` | Login | Platform admin | Cross-tenant by design |
| GET | `/admin/businesses/{business}` | `BusinessDirectoryController@show` | Login | Platform admin | Cross-tenant by design |
| PUT | `/admin/businesses/{business}/modules` | `BusinessModuleAccessController@update` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/businesses/{business}/activate` | `BusinessDirectoryController@activate` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/businesses/{business}/deactivate` | `BusinessDirectoryController@deactivate` | Login | Platform admin | Cross-tenant by design |
| GET | `/admin/billing/plans` | `BillingPlanController@index` | Login | Platform admin + `viewAny(BillingPlan::class)` | Cross-tenant by design |
| GET | `/admin/billing/plans/create` | `BillingPlanController@create` | Login | Platform admin + `create(BillingPlan::class)` | Cross-tenant by design |
| POST | `/admin/billing/plans` | `BillingPlanController@store` | Login | Platform admin + `create(BillingPlan::class)` | Cross-tenant by design |
| GET | `/admin/billing/plans/{plan}/edit` | `BillingPlanController@edit` | Login | Platform admin + `update($plan)` | Cross-tenant by design |
| PUT | `/admin/billing/plans/{plan}` | `BillingPlanController@update` | Login | Platform admin + `update($plan)` | Cross-tenant by design |
| POST | `/admin/billing/plans/{plan}/activate` | `BillingPlanController@activate` | Login | Platform admin + `update($plan)` | Cross-tenant by design |
| POST | `/admin/billing/plans/{plan}/deactivate` | `BillingPlanController@deactivate` | Login | Platform admin + `update($plan)` | Cross-tenant by design |
| GET | `/admin/billing/assignments/create` | `BillingAssignmentController@create` | Login | Platform admin + `assign(BillingPlan::class)` | Cross-tenant by design |
| POST | `/admin/billing/assignments` | `BillingAssignmentController@store` | Login | Platform admin + `assign(BillingPlan::class)` | Cross-tenant by design |
| GET | `/admin/billing/usage` | `AdminBillingUsageController@index` | Login | Platform admin + `viewUsage(BillingPlan::class)` | Cross-tenant by design |
| GET | `/admin/billing/profitability` | `BillingProfitabilityController@index` | Login | Platform admin + `viewUsage(BillingPlan::class)` | Cross-tenant by design |
| GET | `/admin/billing/profitability/businesses/{business}` | `BillingProfitabilityController@show` | Login | Platform admin + `viewUsage(BillingPlan::class)` | Cross-tenant by design |
| GET | `/admin/billing/stripe` | `StripeBillingHealthController` | Login | Platform admin | Cross-tenant by design |
| GET | `/admin/billing/enquiries` | `AdminSubscriptionEnquiryController@index` | Login | Platform admin | Cross-tenant by design |
| GET | `/admin/billing/enquiries/{enquiry}` | `AdminSubscriptionEnquiryController@show` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/enquiries/{enquiry}/status` | `AdminSubscriptionEnquiryController@updateStatus` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/enquiries/{enquiry}/notes` | `AdminSubscriptionEnquiryController@addNote` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/enquiries/{enquiry}/assign` | `AdminSubscriptionEnquiryController@assign` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/enquiries/{enquiry}/business` | `AdminSubscriptionEnquiryController@linkBusiness` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/enquiries/{enquiry}/verify-payment` | `AdminSubscriptionEnquiryController@verifyPayment` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/enquiries/{enquiry}/activate` | `AdminSubscriptionEnquiryController@activate` | Login | Platform admin | Cross-tenant by design |
| GET | `/admin/billing/subscriptions` | `AdminSubscriptionBillingController@index` | Login | Platform admin | Cross-tenant by design |
| GET | `/admin/billing/subscriptions/agreements/{agreement}` | `AdminSubscriptionBillingController@showAgreement` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/subscriptions/agreements/{agreement}/cancel-api` | `AdminSubscriptionBillingController@cancelViaApi` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/subscriptions/agreements/{agreement}/mark-cancelled` | `AdminSubscriptionBillingController@markCancelled` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/subscriptions/agreements/{agreement}/retry` | `AdminSubscriptionBillingController@retry` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/subscriptions/agreements/{agreement}/clear-flag` | `AdminSubscriptionBillingController@clearFlag` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/subscriptions/payhere-notifications/{notification}/approve` | `AdminSubscriptionBillingController@approveNotification` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/subscriptions/payhere-notifications/{notification}/dismiss` | `AdminSubscriptionBillingController@dismissNotification` | Login | Platform admin | Cross-tenant by design |
| POST | `/admin/billing/subscriptions/billing-notifications/{billingNotification}/resend` | `AdminSubscriptionBillingController@resendNotification` | Login | Platform admin | Cross-tenant by design |
| POST | `/sign-out` | `AuthenticatedSessionController@destroy` | Login | Any signed-in user | Own account |
| POST | `/business/switch` | `SwitchBusinessController` | Login | Membership checked | Own account |
| GET | `/dashboard` | `DashboardController` | Login | Own memberships | Own account |
| GET | `/businesses/create` | `BusinessController@create` | Login | Any signed-in user | Own account |
| POST | `/businesses` | `BusinessController@store` | Login | Any signed-in user | Own account |
| GET | `/workspace/search` | `WorkspaceSearchController` | Login | Active membership | Yes |
| GET | `/sales` | `SalesController@index` | Login | `viewAny(Order::class)` | Yes |
| GET | `/sales/{order}` | `SalesController@show` | Login | `view($order)` | Yes |
| GET | `/inbox` | `StaffInboxController@index` | Login | `viewAny(StaffInboxItem::class)` | Yes |
| GET | `/conversations/proof` | `ConversationsProofController` | Login | Membership only | No data (static page) |
| POST | `/conversations/{conversation}/resume-ai` | `ConversationInboxController@resumeAi` | Login | `manage($conversation)` | Yes |
| GET | `/conversations` | `ConversationInboxController@index` | Login | `viewAny(Conversation::class)` | Yes |
| GET | `/conversations/{conversation}` | `ConversationInboxController@show` | Login | `view($conversation)` | Yes |
| POST | `/conversations/{conversation}/claim` | `ConversationInboxController@claim` | Login | `manage($conversation)` | Yes |
| POST | `/conversations/{conversation}/takeover` | `ConversationInboxController@takeover` | Login | `manage($conversation)` | Yes |
| POST | `/conversations/{conversation}/resolve` | `ConversationInboxController@resolve` | Login | `manage($conversation)` | Yes |
| POST | `/conversations/{conversation}/reopen` | `ConversationInboxController@reopen` | Login | `manage($conversation)` | Yes |
| POST | `/conversations/{conversation}/reply` | `ConversationInboxController@reply` | Login | `manage($conversation)` | Yes |
| POST | `/conversations/{conversation}/notes` | `ConversationInboxController@note` | Login | `manage($conversation)` | Yes |
| GET | `/billing/usage` | `BillingUsageController@index` | Login | `viewAny(ChatbotSetting::class)` | Yes |
| GET | `/billing/top-up` | `BillingCheckoutController@topUp` | Login | `viewAny(ChatbotSetting::class)` | Yes |
| POST | `/billing/checkout/subscription` | `BillingCheckoutController@startSubscription` | Login | `viewAny(ChatbotSetting::class)` + billing owner | Yes |
| POST | `/billing/checkout/top-up` | `BillingCheckoutController@startTopUp` | Login | `viewAny(ChatbotSetting::class)` + billing owner | Yes |
| GET | `/billing/checkout/success` | `BillingCheckoutController@success` | Login | `viewAny(ChatbotSetting::class)` | Yes |
| GET | `/billing/checkout/cancel` | `BillingCheckoutController@cancel` | Login | `viewAny(ChatbotSetting::class)` | Yes |
| GET | `/billing/payhere/subscribe` | `PayHereSubscriptionController@create` | Login | `viewAny(ChatbotSetting::class)` | Yes |
| POST | `/billing/payhere/subscribe` | `PayHereSubscriptionController@start` | Login | `viewAny(ChatbotSetting::class)` + billing owner | Yes |
| GET | `/billing/payhere/return` | `PayHereSubscriptionController@returned` | Login | `viewAny(ChatbotSetting::class)` | Yes |
| GET | `/billing/payhere/cancel` | `PayHereSubscriptionController@cancel` | Login | `viewAny(ChatbotSetting::class)` | Yes |
| POST | `/billing/payhere/cancel-auto-renewal` | `PayHereSubscriptionController@cancelAutoRenewal` | Login | `viewAny(ChatbotSetting::class)` + billing owner | Yes |
| GET | `/chatbot` | `ChatbotControlCenterController@index` | Login | `viewAny(ChatbotSetting::class)` | Yes |
| GET | `/chatbot/analytics` | `ChatbotAnalyticsController` | Login | `viewAny(ChatbotSetting::class)` | Yes |
| POST | `/chatbot/activate` | `ChatbotControlCenterController@activate` | Login | `manage(ChatbotSetting::class)` | Yes |
| POST | `/chatbot/pause` | `ChatbotControlCenterController@pause` | Login | `manage(ChatbotSetting::class)` | Yes |
| GET | `/chatbot/platforms/{platform}/setup` | `ChatbotControlCenterController@setup` | Login | `viewAny(PlatformConnection::class)` | Yes |
| POST | `/chatbot/platforms/whatsapp_business/manual-connect` | `ChatbotControlCenterController@connectWhatsAppManual` | Login | `connect(PlatformConnection::class)` | Yes |
| POST | `/chatbot/connections/{connection}/disconnect` | `ChatbotControlCenterController@disconnect` | Login | `disconnect($connection)` | Yes |
| POST | `/chatbot/connections/{connection}/verify` | `ChatbotControlCenterController@verify` | Login | `manage($connection)` | Yes |
| GET | `/chatbot/knowledge` | `BusinessKnowledgeController@edit` | Login | `viewAny(BusinessKnowledge::class)` | Yes |
| PUT | `/chatbot/knowledge` | `BusinessKnowledgeController@update` | Login | `manage(BusinessKnowledge::class)` | Yes |
| POST | `/chatbot/knowledge/approve` | `BusinessKnowledgeController@approve` | Login | `approve(BusinessKnowledge::class)` | Yes |
| GET | `/chatbot/faqs` | `BusinessFaqController@index` | Login | `viewAny(BusinessFaq::class)` | Yes |
| POST | `/chatbot/faqs` | `BusinessFaqController@store` | Login | `manage(BusinessFaq::class)` | Yes |
| PUT | `/chatbot/faqs/{faq}` | `BusinessFaqController@update` | Login | `update($faq)` | Yes |
| POST | `/chatbot/faqs/{faq}/activate` | `BusinessFaqController@activate` | Login | `update($faq)` | Yes |
| POST | `/chatbot/faqs/{faq}/deactivate` | `BusinessFaqController@deactivate` | Login | `update($faq)` | Yes |
| POST | `/chatbot/faqs/{faq}/archive` | `BusinessFaqController@archive` | Login | `update($faq)` | Yes |
| POST | `/chatbot/faqs/pending/{pending}/answer` | `BusinessFaqController@answerPending` | Login | `updatePending($pending)` | Yes |
| POST | `/chatbot/faqs/pending/{pending}/dismiss` | `BusinessFaqController@dismissPending` | Login | `updatePending($pending)` | Yes |
| GET | `/chatbot/follow-ups` | `FollowUpSettingsController@edit` | Login | `viewAny(ChatbotSetting::class)` | Yes |
| PUT | `/chatbot/follow-ups` | `FollowUpSettingsController@update` | Login | `manage(ChatbotSetting::class)` | Yes |
| POST | `/integrations/meta/oauth/{platform}/start` | `MetaOAuthController@start` | Login | `connect(PlatformConnection::class)` | Yes |
| GET | `/integrations/meta/oauth/callback` | `MetaOAuthController@callback` | Login | `connect(PlatformConnection::class)` | Yes |
| GET | `/integrations/meta/oauth/{platform}/select/{selection}` | `MetaOAuthController@selectForm` | Login | `connect(PlatformConnection::class)` | Yes |
| POST | `/integrations/meta/oauth/{platform}/select` | `MetaOAuthController@selectSubmit` | Login | `connect(PlatformConnection::class)` | Yes |
| GET | `/products` | `ProductController@index` | Login | `viewAny(Product::class)` | Yes |
| GET | `/products/create` | `ProductController@create` | Login | `create(Product::class)` | Yes |
| POST | `/products` | `ProductController@store` | Login | `create(Product::class)` | Yes |
| GET | `/products/{product}/edit` | `ProductController@edit` | Login | `view($product)` | Yes |
| PUT | `/products/{product}` | `ProductController@update` | Login | `update($product)` | Yes |
| POST | `/products/{product}/deactivate` | `ProductController@deactivate` | Login | `deactivate($product)` | Yes |
| GET | `/products/{product}/image` | `ProductImageController@show` | Login | `view($product)` | Yes |
| POST | `/products/{product}/image` | `ProductImageController@store` | Login | `update($product)` | Yes |
| DELETE | `/products/{product}/image` | `ProductImageController@destroy` | Login | `update($product)` | Yes |
| GET | `/products/{product}/variants/{variant}/image` | `ProductImageController@showVariant` | Login | `view($product)` | Yes |
| POST | `/products/{product}/variants/{variant}/image` | `ProductImageController@storeVariant` | Login | `update($product)` | Yes |
| DELETE | `/products/{product}/variants/{variant}/image` | `ProductImageController@destroyVariant` | Login | `update($product)` | Yes |
| GET | `/categories` | `CategoryController@index` | Login | `viewAny(Category::class)` | Yes |
| GET | `/categories/create` | `CategoryController@create` | Login | `create(Category::class)` | Yes |
| POST | `/categories` | `CategoryController@store` | Login | `create(Category::class)` | Yes |
| GET | `/categories/{category}/edit` | `CategoryController@edit` | Login | `view($category)` | Yes |
| PUT | `/categories/{category}` | `CategoryController@update` | Login | `update($category)` | Yes |
| POST | `/categories/{category}/deactivate` | `CategoryController@deactivate` | Login | `deactivate($category)` | Yes |
| GET | `/inventory` | `InventoryController@index` | Login | `viewAny(StockMovement::class)` | Yes |
| GET | `/inventory/variants/{variant}` | `InventoryController@show` | Login | StockMovementPolicy + variant ownership | Yes |
| POST | `/inventory/variants/{variant}/movements` | `InventoryController@store` | Login | `create(StockMovement::class)` + variant ownership | Yes |
| GET | `/orders` | `OrderController@index` | Login | `viewAny(Order::class)` | Yes |
| GET | `/orders/create` | `OrderController@create` | Login | `create(Order::class)` | Yes |
| POST | `/orders` | `OrderController@store` | Login | `create(Order::class)` | Yes |
| GET | `/orders/{order}` | `OrderController@show` | Login | `view($order)` | Yes |
| POST | `/orders/{order}/confirm` | `OrderController@confirm` | Login | `confirm($order)` | Yes |
| POST | `/orders/{order}/fulfil` | `OrderController@fulfil` | Login | `fulfil($order)` | Yes |
| POST | `/orders/{order}/deliveries` | `OrderDeliveryController@store` | Login | `recordDelivery($order)` | Yes |
| POST | `/orders/{order}/deliveries/{outcome}/void` | `OrderDeliveryController@void` | Login | `correctDelivery($order)` | Yes |
| POST | `/orders/{order}/deliveries/{outcome}/redeliver` | `OrderDeliveryController@redeliver` | Login | `correctDelivery($order)` | Yes |
| POST | `/orders/{order}/quantity-resolutions` | `OrderQuantityResolutionController@store` | Login | `resolveQuantity($order)` | Yes |
| POST | `/orders/{order}/payments/cod-collect` | `OrderPaymentController@codCollect` | Login | `recordPayment($order)` | Yes |
| POST | `/orders/{order}/payments/bank-evidence` | `OrderPaymentController@bankEvidence` | Login | `recordPayment($order)` | Yes |
| POST | `/payments/{payment}/decide` | `OrderPaymentController@decide` | Login | `reviewPayment($order)` | Yes |
| GET | `/payments/{payment}/evidence` | `OrderPaymentController@evidence` | Login | `reviewPayment($order)` | Yes |
| GET | `/customers` | `CustomerController@index` | Login | `viewAny(Customer::class)` | Yes |
| GET | `/customers/create` | `CustomerController@create` | Login | `create(Customer::class)` | Yes |
| POST | `/customers` | `CustomerController@store` | Login | `create(Customer::class)` | Yes |
| GET | `/customers/{customer}` | `CustomerController@show` | Login | `view($customer)` | Yes |
| GET | `/customers/{customer}/edit` | `CustomerController@edit` | Login | `view($customer)` | Yes |
| PUT | `/customers/{customer}` | `CustomerController@update` | Login | `update($customer)` | Yes |
| POST | `/customers/{customer}/deactivate` | `CustomerController@deactivate` | Login | `deactivate($customer)` | Yes |
| GET | `/delivery-fees` | `DeliveryFeeRuleController@index` | Login | `viewAny(Order::class)` | Yes |
| POST | `/delivery-fees` | `DeliveryFeeRuleController@store` | Login | `create(Order::class)` | Yes |
| POST | `/delivery-fees/{deliveryFeeRule}/deactivate` | `DeliveryFeeRuleController@deactivate` | Login | `create(Order::class)` | Yes |
| GET | `/integrations/commerce` | `CommerceConnectionController@index` | Login | `viewAny(Order::class)` | Yes |
| POST | `/integrations/commerce/connect` | `CommerceConnectionController@connect` | Login | `viewAny(Order::class)` **weak** | Yes |
| POST | `/integrations/commerce/disconnect` | `CommerceConnectionController@disconnect` | Login | `viewAny(Order::class)` **weak** | Yes |
| POST | `/integrations/commerce/pull` | `CommerceConnectionController@pull` | Login | `viewAny(Order::class)` **weak** | Yes |
| GET | `/integrations/meta-ads` | `MetaMarketingController@show` | Login | `viewAny(Order::class)` | Yes |
| POST | `/integrations/meta-ads/connect` | `MetaMarketingController@connect` | Login | `viewAny(Order::class)` **weak** | Yes |
| POST | `/integrations/meta-ads/disconnect` | `MetaMarketingController@disconnect` | Login | `viewAny(Order::class)` **weak** | Yes |
| POST | `/integrations/meta-ads/sync` | `MetaMarketingController@sync` | Login | `viewAny(Order::class)` **weak** | Yes |
| POST | `/integrations/meta-ads/conversions/dataset` | `MetaConversionsController@saveDataset` | Login | `viewAny(Order::class)` **weak** | Yes |
| POST | `/integrations/meta-ads/conversions/verify` | `MetaConversionsController@verify` | Login | `viewAny(Order::class)` **weak** | Yes |
| POST | `/integrations/meta-ads/conversions/enable` | `MetaConversionsController@enable` | Login | `viewAny(Order::class)` **weak** | Yes |
| POST | `/integrations/meta-ads/conversions/disable` | `MetaConversionsController@disable` | Login | `viewAny(Order::class)` **weak** | Yes |
| GET | `/suppliers` | `SupplierController@index` | Login | `viewAny(Supplier::class)` | Yes |
| GET | `/suppliers/create` | `SupplierController@create` | Login | `create(Supplier::class)` | Yes |
| POST | `/suppliers` | `SupplierController@store` | Login | `create(Supplier::class)` | Yes |
| GET | `/suppliers/{supplier}/edit` | `SupplierController@edit` | Login | `view($supplier)` | Yes |
| PUT | `/suppliers/{supplier}` | `SupplierController@update` | Login | `update($supplier)` | Yes |
| POST | `/suppliers/{supplier}/deactivate` | `SupplierController@deactivate` | Login | `deactivate($supplier)` | Yes |
| GET | `/purchases` | `PurchaseController@index` | Login | `viewAny(Purchase::class)` | Yes |
| GET | `/purchases/create` | `PurchaseController@create` | Login | `create(Purchase::class)` | Yes |
| POST | `/purchases` | `PurchaseController@store` | Login | `create(Purchase::class)` | Yes |
| GET | `/purchases/{purchase}` | `PurchaseController@show` | Login | `view($purchase)` | Yes |
| POST | `/purchases/{purchase}/receive` | `PurchaseController@receive` | Login | `receive($purchase)` | Yes |
| GET | `/expenses` | `ExpenseController@index` | Login | `viewAny(Expense::class)` | Yes |
| GET | `/expenses/create` | `ExpenseController@create` | Login | `create(Expense::class)` | Yes |
| POST | `/expenses` | `ExpenseController@store` | Login | `create(Expense::class)` | Yes |
| GET | `/expenses/{expense}/edit` | `ExpenseController@edit` | Login | `view($expense)` | Yes |
| PUT | `/expenses/{expense}` | `ExpenseController@update` | Login | `update($expense)` | Yes |
| POST | `/expenses/{expense}/deactivate` | `ExpenseController@deactivate` | Login | `deactivate($expense)` | Yes |
| GET | `/settings` | `SettingsController@edit` | Login | `view($business)` | Yes |
| PUT | `/settings` | `SettingsController@update` | Login | `update($business)` | Yes |
| GET | `/integrations/feeder` | `FeederConnectionController@show` | Login | `viewAny(FeederConnection::class)` | Yes |
| POST | `/integrations/feeder/connect` | `FeederConnectionController@connect` | Login | `connect(FeederConnection::class)` | Yes |
| POST | `/integrations/feeder/revoke` | `FeederConnectionController@revoke` | Login | `revoke($active)` | Yes |
| GET | `/reports` | `ReportController@index` | Login | `viewAny(Order::class)` | Yes |
| GET | `/reports/sales.csv` | `ReportController@exportSalesCsv` | Login | `viewAny(Order::class)` | Yes |
| POST | `/api/chat/conversations` | `ConversationController@store` | Login | `create(Conversation::class)` | Yes |
| GET | `/api/chat/conversations/{conversation}` | `ConversationController@show` | Login | `view($conversation)` | Yes |
| POST | `/api/chat/conversations/{conversation}/messages` | `MessageController@store` | Login | `reply($conversation)` | Yes |
| GET | `/session-expired` | static view | Public | None needed | n/a |
| GET | `/privacy-policy` | static view | Public | None needed | n/a |
| GET | `/terms-of-service` | static view | Public | None needed | n/a |
| GET | `/api/health` | closure in `routes/api.php` | Public | None needed | n/a |
| GET | `/up` | `bootstrap/app.php` | Public | None needed | n/a |

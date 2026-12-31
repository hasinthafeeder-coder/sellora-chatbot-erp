# Meta platform integration notes (Sellora)

**Document type:** Implementation reference (not business-rules authority)
**Checked on:** 2026-11-28
**Scope:** Official WhatsApp Business Platform (Cloud API) end-to-end messaging; **manual tenant connection** (WABA ID + Phone Number ID + access token), optional OAuth, and **WhatsApp Embedded Signup v4** as a Tech Provider when enabled; Messenger and Instagram Page Messaging text inbound/outbound adapters when a `platform_connections` row exists.

## Official documentation URLs (checked 2026-11-27)

| Topic | URL |
| --- | --- |
| WhatsApp Embedded Signup overview | https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/overview |
| Create WhatsApp webhook endpoint (GET challenge + `X-Hub-Signature-256`) | https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/create-webhook-endpoint |
| WhatsApp webhooks overview | https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/overview |
| Send messages / customer service window | https://developers.facebook.com/docs/whatsapp/cloud-api/guides/send-messages |
| messages webhook reference (statuses) | https://developers.facebook.com/documentation/business-messaging/whatsapp/webhooks/reference/messages/ |
| Facebook Login for Business | https://developers.facebook.com/documentation/facebook-login/facebook-login-for-business |
| Messenger Platform send/messages | https://developers.facebook.com/documentation/business-messaging/messenger-platform/send-messages |
| Instagram Messaging API | https://developers.facebook.com/documentation/instagram-platform/instagram-api-with-instagram-login/messaging-api |

## Graph API version

Configured via `META_GRAPH_VERSION` (default `v21.0`). Controllers and clients must not hardcode versions.

Send endpoint: `POST https://graph.facebook.com/{version}/{PHONE_NUMBER_ID}/messages`

## WhatsApp messaging policy (Sellora decisions)

1. **Customer service window:** Free-form (service) text may be sent only while the window is open. Sellora opens/resets the window from `conversations.last_customer_inbound_at` for **24 hours** (`META_WHATSAPP_SERVICE_WINDOW_HOURS`, default 24), matching Meta’s documented customer service window. Config may shorten the window; it cannot lengthen it past 24 hours.
2. **Outside the window:** Only a **configured** approved template may be sent (`META_WHATSAPP_FALLBACK_TEMPLATE_NAME` + language). If unset, Sellora **does not** send free-form text; the message is persisted as `action_required` with a clear agent-visible reason.
3. **No invented templates / no marketing bulk sends** in this task.
4. **Provider HTTP acceptance ≠ delivery.** `accepted` means Meta returned a `wamid`. `sent` / `delivered` / `read` come only from status webhooks.
5. **Internal notes** (`visibility=internal`) are never dispatched.
6. **Unsupported inbound media** are stored as internal pending rows; media download/transcription is a later task.

## Inbound → outbound pipeline

1. `POST /integrations/meta/webhook` verifies `X-Hub-Signature-256` on the raw body.
2. Event is inserted into `platform_webhook_events` (durable accept) then `200 EVENT_RECEIVED`.
3. `ProcessPlatformWebhookEvent` (queue) resolves tenant from `platform_connections` via `phone_number_id`.
4. Text inbound messages are idempotent on `messages.provider_message_id`.
5. If connection outbound-enabled **and** conversation `allowsAutomaticAiReplies()`, `ConversationManager` + `SalesAssistantService` generate a reply; otherwise inbound is stored with AI suppressed.
6. Auto replies are marked `auto_reply=true`, queued (`delivery_status=queued`), then `DispatchWhatsAppOutboundMessage` sends via Cloud API.
7. Status webhooks update the matching outbound row by `provider_message_id`. When Meta includes a `pricing` object, Sellora records billable/category/type for that tenant in `whatsapp_message_costs`. Meta does not send a money amount in the status webhook.
8. **Combined replies:** If a customer asks for a product photo and the assistant reply fits the WhatsApp image caption limit (1024 characters), Sellora sends one image with that caption. A missing-photo notice is appended to the same text reply when it fits the 4096-character text limit. Longer replies still send a second message so text is not dropped.

## Delivery status mapping

| Sellora status | Meaning |
| --- | --- |
| `queued` | Local intent persisted; worker not finished |
| `submitted` | About to / just called provider (ambiguous if crash) |
| `accepted` | Provider returned `wamid` (not delivered) |
| `sent` / `delivered` / `read` | Status webhook |
| `failed` | Permanent provider/client rejection |
| `action_required` | Window closed without template, outbound disabled, ambiguous retry, etc. |
| `cancelled` | Queued auto-reply cancelled on human takeover/resolve |
| `local_only` | Web/internal or non-WhatsApp channel |

## Idempotency / retries

- Webhook dedupe: `(platform, dedupe_key)` unique on `platform_webhook_events`.
- Inbound message dedupe: unique `messages.provider_message_id` (PostgreSQL partial unique).
- Outbound: persist `queued` → atomic `submitted` → HTTP **outside** DB transaction → store `wamid` as `accepted`.
- If status is already `submitted` without `wamid`, Sellora **does not** blind-retry (marks `action_required`).
- Exactly-once external delivery cannot be guaranteed; processing is **at-least-once** with duplicate-send risk minimized.

## Queue / worker requirements

- Default `QUEUE_CONNECTION=database` (or redis). Webhook HTTP must not use long AI/outbound work.
- Run `php artisan queue:work` (or Horizon) so `ProcessPlatformWebhookEvent` and `DispatchWhatsAppOutboundMessage` execute.
- PHPUnit uses `QUEUE_CONNECTION=sync` for deterministic tests.

## WhatsApp Embedded Signup (Tech Provider)

When `META_WHATSAPP_EMBEDDED_SIGNUP_ENABLED=true` and `META_WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID` is set:

1. The business owner opens WhatsApp setup and launches Embedded Signup v4 (`FB.login` with `config_id`, `response_type=code`, `extras.setup`).
2. The page sends the exchangeable code plus session `waba_id` and `phone_number_id` to `POST /chatbot/platforms/whatsapp_business/embedded-signup`. Business context comes from the active membership.
3. Sellora exchanges the code with `GET /oauth/access_token` using `client_id`, `client_secret`, and `code` (no `redirect_uri`), then verifies the phone belongs to the WABA.
4. The business token is stored encrypted on `platform_connections`. Sellora calls `POST /{WABA_ID}/subscribed_apps` and, unless the session event is WhatsApp Business app coexistence, `POST /{PHONE_NUMBER_ID}/register` with a generated two-step PIN stored in the encrypted credentials.
5. Disconnect attempts `DELETE /{WABA_ID}/subscribed_apps`, then clears local credentials.

Tech Provider customers must add a payment method in WhatsApp Manager. Sellora does not share a Solution Partner credit line. Live Meta Embedded Signup is not claimed by automated tests.

Official references (checked 2026-12-31):

- https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/implementation
- https://developers.facebook.com/documentation/business-messaging/whatsapp/embedded-signup/onboarding-customers-as-a-tech-provider
- https://developers.facebook.com/documentation/business-messaging/whatsapp/solution-providers/manage-webhooks

## Manual WhatsApp connection (primary tenant path)

Tenants connect from Chatbot Control Center → WhatsApp setup without Embedded Signup:

1. Enter **WABA ID**, **Phone Number ID**, and **Access Token** (password field; never prefills or returns a saved token).
2. Sellora calls Graph (`META_GRAPH_VERSION`) to verify the token can read the phone number and that the phone belongs to the WABA.
3. On success, credentials are stored encrypted on `platform_connections` (`credentials` cast `encrypted:array`). `external_account_id` = Phone Number ID.
4. Sellora attempts `POST /{WABA_ID}/subscribed_apps`. Failure is reported honestly; connection may still be `connected` with `webhook_subscribed=false`.
5. Meta **App Secret** is never collected from tenants. Platform `META_APP_SECRET` remains server-only for webhook HMAC and optional OAuth.
6. Meta Business ID is **not** required by Sellora messaging and is rejected if submitted.
7. **Connected** ≠ webhook ready ≠ operational messaging health (Control Center keeps these distinct).

Route: `POST /chatbot/platforms/whatsapp_business/manual-connect` (auth + active business membership).

## Endpoints

| Method | Path | Purpose |
| --- | --- | --- |
| POST | `/chatbot/platforms/whatsapp_business/manual-connect` | Manual WhatsApp connect / token replace |
| POST | `/chatbot/platforms/whatsapp_business/embedded-signup` | Complete WhatsApp Embedded Signup v4 |
| POST | `/integrations/meta/oauth/{platform}/start` | OAuth start (optional when Meta app configured) |
| GET | `/integrations/meta/oauth/callback` | OAuth callback |
| GET | `/integrations/meta/webhook` | Hub challenge |
| POST | `/integrations/meta/webhook` | Signed ingest |
| POST | `/integrations/meta/deauthorize` | Facebook Login deauthorize (`signed_request`) |
| POST | `/integrations/meta/data-deletion` | Facebook Login data deletion (`signed_request`) |
| GET | `/integrations/meta/data-deletion/{confirmationCode}` | Public deletion status page |

## Messenger / Instagram Page Messaging

- Webhook object `page` → `facebook_messenger`; object `instagram` → `instagram`.
- Inbound shape: `entry[].messaging[]` with `message.mid` / `message.text` (not WhatsApp `changes[].value.messages`).
- Tenant resolution: `platform_connections.external_account_id` = Page ID (or IG business account id for `object=instagram`).
- Outbound: `POST /{PAGE_ID}/messages` with Page access token (`credentials.page_access_token` or `access_token`), `messaging_type=RESPONSE`. Instagram send uses the linked Facebook Page ID, not the Instagram professional account id.
- After Facebook Login, Sellora exchanges the user token for a long-lived token, stores the long-lived Page token encrypted, and calls `POST /{PAGE_ID}/subscribed_apps`. Messenger subscribes `messages`, `message_echoes`, `message_deliveries`, and `message_reads`. Instagram webhook fields stay on the Meta App Dashboard; the linked Page still has to install the app.
- Standard messaging window enforced (default 24h). Outside the window free-form sends are `action_required` — no invented message tags.
- Customer-visible handover and credit-block notices are sent on Messenger and Instagram. Native Page/Instagram inbox echoes pause the bot. Attachments hand over to staff with a customer notice; vision/transcription is not in this path.
- Without an active connection, Page Messaging events are `ignored` with an explicit “No active platform connection…” reason (never routed through WhatsApp).

## Known limitations

- Messenger / Instagram live OAuth stays behind `META_OAUTH_LIVE_ENABLED` plus the per-platform flags. App Review and a reachable webhook are still required for customers without an app role.
- WhatsApp Embedded Signup is implemented behind `META_WHATSAPP_EMBEDDED_SIGNUP_ENABLED`. Manual token/ID connect remains available.
- WhatsApp OAuth (when configured) still selects the first available phone number asset (no multi-asset picker).
- Template send uses configured name only; no template management UI.
- Media/audio inbound: recorded as unsupported/pending — no download or transcription.
- Production E2E with a live Meta app is **not** claimed by automated tests (HTTP mocked). Live verification: **NOT RUN** unless recorded in the completion report / E2E checklist.
- Without `META_APP_SECRET`, POST webhooks are rejected (platform config — not a tenant form field).
- Control Center “Connected” means token/asset verification succeeded. “Operational” requires durable inbound or provider-accepted outbound evidence.

## Operations docs

- Queue / env / deployment: `docs/chatbot/CHATBOT_OPERATIONS_RUNBOOK_V1.md`
- Manual live verification: `docs/chatbot/CHATBOT_MANUAL_E2E_CHECKLIST_V1.md`

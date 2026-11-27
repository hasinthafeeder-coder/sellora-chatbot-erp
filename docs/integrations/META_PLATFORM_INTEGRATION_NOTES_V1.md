# Meta platform integration notes (Sellora)

**Document type:** Implementation reference (not business-rules authority)  
**Checked on:** 2026-11-27  
**Scope:** Official WhatsApp Business Platform (Cloud API) end-to-end messaging; Messenger and Instagram Messaging share credential/webhook boundaries but remain OAuth-stubbed.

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

1. **Customer service window:** Free-form (service) text may be sent only while the window is open. Sellora opens/resets the window from `conversations.last_customer_inbound_at` for **24 hours** (`META_WHATSAPP_SERVICE_WINDOW_HOURS`, default 24), matching Meta’s documented customer service window.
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
7. Status webhooks update the matching outbound row by `provider_message_id`.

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

## Endpoints

| Method | Path | Purpose |
| --- | --- | --- |
| POST | `/integrations/meta/oauth/{platform}/start` | OAuth start |
| GET | `/integrations/meta/oauth/callback` | OAuth callback |
| GET | `/integrations/meta/webhook` | Hub challenge |
| POST | `/integrations/meta/webhook` | Signed ingest |

## Known limitations

- Messenger / Instagram OAuth completion still stubbed.
- WhatsApp OAuth still selects the first available phone number asset (no multi-asset picker).
- Template send uses configured name only; no template management UI.
- Media/audio inbound: recorded as unsupported/pending — no download or transcription.
- Production E2E with a live Meta app is **not** claimed by automated tests (HTTP mocked).
- Without `META_APP_SECRET`, POST webhooks are rejected.

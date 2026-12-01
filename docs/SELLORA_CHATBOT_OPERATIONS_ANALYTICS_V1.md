# Sellora Chatbot Operations & Analytics V1

**Product:** Sellora by FeederDigital  
**Status:** Implemented (foundation)  
**Date:** 2026-11-27  
**Depends on:** Chatbot Control Center, conversation inbox/handover, WhatsApp webhook ingest, hybrid AI usage billing foundation  
**Does not change:** `SELLORA_BUSINESS_RULES_V1`, Task 32 (remains blocked), billing commercial unit approval

---

## 1. Purpose

Provide accurate, tenant-isolated chatbot operational analytics for Tenant Owners and platform-wide aggregates for Super Admins, using persisted conversation/message/event/connection/billing data — not fabricated values.

---

## 2. Surfaces

| Audience | Route | Auth |
| --- | --- | --- |
| Tenant Owner / active member | `GET /chatbot/analytics` | Session + `business.context` + `ChatbotSettingPolicy::viewAny` |
| Super Admin | `GET /admin/analytics` | Session + `platform.admin` + `BillingPlanPolicy::viewUsage` |

Services:

- `App\Domain\Analytics\Services\TenantChatbotAnalyticsService`
- `App\Domain\Analytics\Services\PlatformChatbotAnalyticsService`
- `App\Domain\Analytics\Services\AiGatewayReliabilityAnalytics`
- `App\Domain\Analytics\Support\AnalyticsDateRange`

---

## 3. Date ranges and timezones

Presets: **Today**, **Last 7 days**, **Last 30 days**, **Custom**.

- Inclusive calendar days in the relevant timezone.
- Converted to UTC instants for `whereBetween` queries.
- Custom range maximum: **90 inclusive days** (server-validated).
- Tenant dashboards use the **business timezone** (default `Asia/Colombo`).
- Super Admin dashboards use platform default **`Asia/Colombo`**.
- Analytics ranges are **independent** of billing calendar-month periods. Allowance / estimated charges always come from `AiUsageBillingService::tenantUsageOverview()` for the current billing month.

---

## 4. Metric definitions

### 4.1 Period events (selected range)

| Metric | Source | Definition |
| --- | --- | --- |
| Conversations created | `conversations.created_at` | Rows created in range for the scoped business (or all businesses for Super Admin totals). |
| Human handovers | `conversation_events` | `event_type = handover_requested` in range. `HumanHandoverService::requestHandover` does not insert a second event when already `needs_human`/`assigned`, so retries do not double-count. |
| Successful AI replies | `messages` + `conversations` | `role=assistant`, `visibility=customer`, `metadata.outcome=success`, not `ai_suppressed`. Aligned with billing eligibility semantics; **`successful_ai_reply` unit remains pending commercial approval**. |
| AI-handled conversations | same as above | Distinct `conversation_id` with ≥1 successful AI reply in range. **Not additive** with successful AI replies. |
| Customer inbound messages | `messages` | `role=customer`, `visibility=customer`. Delivery-status webhooks are not messages. |
| Human agent replies | `messages` | `role=human`, `visibility=customer`. Internal notes excluded. |
| Unsupported inbound | `messages` | Internal system messages with `metadata.unsupported_inbound_type`. |
| AI processing failures | `messages` | Customer messages with `metadata.ai_error = true` (set when provider generation fails after inbound persist). |
| Webhook processing failures | `platform_webhook_events` | `status=failed` in range. Deduped at ingest via `(platform, dedupe_key)` — duplicate deliveries do not create extra rows. |

### 4.2 Current-state snapshots (not period-filtered)

| Metric | Source | Definition |
| --- | --- | --- |
| Awaiting human | `conversations.needs_human` | `true` right now. |
| Active conversations | `conversations.status` | Status ≠ `resolved`. |
| AI handling | `conversations.status` | `ai_handling`. |
| Resolved | `conversations.status` | `resolved`. |
| Chatbot status | `chatbot_settings` or absence | `active` / `paused` / `not_configured`. Active does **not** imply a connected platform. |

### 4.3 Platform connection health

Uses Control Center public connection payloads enriched by `PlatformOperationalHealthService`:

- Connected = `platform_connections.status = connected` (`isSuccessfullyConnected()`). This is **not** the same as operational.
- Operational = connected WhatsApp account with webhook + outbound enabled **and** durable evidence of inbound (`conversations.last_customer_inbound_at`) or provider-accepted outbound (`messages.provider_accepted_at`).
- Connected — awaiting activity = connected WhatsApp without inbound/outbound evidence yet.
- Connected — messaging not enabled = Messenger/Instagram connection metadata (OAuth not enabled for messaging).
- Action required = expired/error credentials, missing webhook/outbound flags, or recent webhook/outbound failures.
- Outbound enabled only when connected **and** `outbound_enabled`.
- Last inbound / last provider accepted / last delivered shown only from persisted timestamps; otherwise **Unavailable** (never fabricated).
- Provider accepted ≠ delivered (delivery requires status webhook `delivered_at`).
- Credentials / tokens never exposed.
- Credentials existing alone never presented as healthy.

### 4.4 Billing usage summary (tenant)

Calendar-month overview from existing billing services:

- Usage units, included/remaining allowance, estimated extra charges.
- Clearly labeled as **estimates**.
- Not recomputed by applying monthly allowance to a custom analytics range.

### 4.5 AI gateway reliability (selected range)

Durable source: `ai_request_events` (one row per finalized `AiGateway::generate()` call, written by `AiRequestTelemetry`). Application log files are **never** parsed on analytics requests.

| Metric | Source | Definition |
| --- | --- | --- |
| AI request attempts | `ai_request_events` | `COUNT(*)` in range for the scoped business (or platform-wide). |
| Successful AI requests | `ai_request_events.outcome = success` | Gateway returned usable text. **Distinct** from persisted `successful_ai_reply` billing units. |
| Failed AI requests | `outcome ≠ success` | Grouped by normalized `AiRequestOutcome` (`timeout`, `rate_limited`, `provider_error`, `invalid_response`, `authentication`, `configuration`, `connection_error`, `unknown`). |
| Timeout / rate-limit counts | `outcome` | Subsets of failed requests. |
| Retry extra attempts | `attempt_count` | `SUM(max(attempt_count - 1, 0))` — extra provider HTTP calls within one generate() chain. WhatsApp recovery re-invocations create separate events and are not double-counted as gateway retries. |
| Success rate | derived | `successful_requests / attempts`. Denominator = AI request attempts. `null` (displayed n/a) when attempts = 0 — not labeled 0%. |
| Provider token usage | `token_usage_source` | Sums **only** when `provider_reported`. Requests with unavailable usage are counted separately; token totals are `null` (Unavailable) when no provider-reported rows exist — never fabricated. Operational only — **not** billable units or currency. |
| Recovery outcomes | `messages.metadata` | `ai_recovered`, `Σ ai_recovery_attempts`, still-failed `ai_error`. WhatsApp recovery layer — distinct from gateway HTTP retries. |

**Explicitly not AI-generation failures:** WhatsApp outbound delivery failures, webhook ingest failures, billing ledger issues.

**Distinctions:**

1. AI request attempt (`ai_request_events`) ≠ persisted assistant reply (`messages`) ≠ billable `successful_ai_reply` ≠ WhatsApp outbound delivery.
2. Gateway HTTP retries (`attempt_count`) ≠ WhatsApp inbound recovery attempts (`ai_recovery_attempts`).

---

## 5. Super Admin aggregates

Platform totals plus a **paginated** tenant table (server-side aggregates):

- Business display name + authorized id/slug
- Chatbot state
- Connected platform count (`status=connected`)
- Conversations / successful AI replies / handovers in period
- AI attempts / AI failures / retry extras / provider-reported tokens in period (joined subquery — no N+1)
- Recent processing warnings (`failed` webhook events in period)

No message bodies, customer names, phones, or credentials.

---

## 6. Performance

Migration `2026_11_27_000007_add_chatbot_analytics_indexes` adds indexes for:

- `conversations (business_id, created_at)`
- `conversation_events (business_id, event_type, created_at)`
- `messages (conversation_id, role, visibility, created_at)`
- `platform_webhook_events (business_id, status, received_at)`

Migration `2026_11_27_000008_create_ai_request_events_table` adds durable gateway telemetry with indexes:

- `(business_id, created_at)` — tenant period scans
- `(business_id, outcome, created_at)` — failure category breakdowns
- `(created_at)` — platform period totals

No denormalized metrics rollup table, cache layer, or background aggregation pipeline. No log-file scanning on page load.

---

## 7. Limitations / unsupported

- Messenger/Instagram messaging analytics limited to connection registry state (no E2E message pipeline yet).
- Legacy `ai_processing_failures` (message `metadata.ai_error`) remain complementary; recovered turns clear `ai_error`, so message metadata alone under-counts historical gateway failures — use `ai_request_events` for reliability.
- Gateway reliability history starts at `ai_request_events` cutover; pre-cutover requests are **not** backfilled and are not invented.
- Queued/failed outbound delivery statuses are **not** treated as AI generation failures or as AI reply success.
- Intermediate gateway HTTP attempts inside one `generate()` call are not separate rows — only final outcome + `attempt_count`.
- `successful_ai_reply` remains pending business approval as a commercial billable unit.
- Task 32 sales lifecycle metrics are out of scope.
- Platform analytics timezone is fixed to Asia/Colombo (not per-tenant mixed boundaries in one chart).

---

## 8. Conformance

- Multi-business isolation via `BusinessContext` for tenant routes; Super Admin never depends on tenant context.
- AI is not system of record; analytics only read persisted domain data.
- Money remains string/decimal via existing billing Money helpers — no float charges invented here.
- Task 32 remains blocked.

---

## 9. Test evidence (this delivery)

```bash
composer test:with-sqlite -- --filter=ChatbotAnalyticsTest
composer test:with-sqlite -- --filter=AiGatewayReliabilityAnalyticsTest
composer test:with-sqlite -- --filter=AiGatewayTest

# PowerShell (opt-in PostgreSQL):
$env:RUN_POSTGRES_TESTS='1'; vendor/bin/phpunit --filter=ChatbotAnalyticsPostgresTest
```

See the latest task report for exact pass counts. Live production verification was **not** performed.

# Sellora Tenant Workspace Dashboard V1

**Status:** Implemented (Slice A0 + A1)  
**Scope:** Local Laravel workspace only. No production deploy, live WhatsApp, or live Meta/Gemini calls.

## A0 — Test baseline and CI

### Local commands

Windows PHP often ships with `pdo_sqlite` / `sqlite3` commented out in `php.ini`. Prefer:

```bash
composer test:with-sqlite
```

This runs `php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit` against the isolated SQLite `:memory:` database configured in `phpunit.xml`.

Plain `composer test` / `php artisan test` works only when those extensions are already loaded.

### CI

Workflow: [`.github/workflows/ci-tests.yml`](../.github/workflows/ci-tests.yml)

- Separate from `deploy-production.yml` (deploy is not triggered or modified by A0).
- Installs PHP 8.3 + `pdo_sqlite` / `sqlite3` and required extensions.
- Runs `vendor/bin/phpunit` with phpunit.xml’s `:memory:` SQLite isolation.
- Does not migrate or touch a shared application database.

### Baseline recorded (local Windows, 2026-12-02, before A1)

```text
composer test:with-sqlite
→ Tests: 552, Assertions: 2987, Skipped: 8, Failures: 0
```

### After A1 (local Windows, 2026-12-02)

```text
composer test:with-sqlite -- --filter=TenantDashboardTest
→ OK (8 tests, 87 assertions)

composer test:with-sqlite
→ Tests: 560, Assertions: 3074, Skipped: 8, Failures: 0
```

Skipped tests are the existing Postgres opt-in / unavailable-extension gates.

## A1 — Premium tenant dashboard V1

### Entry points

| Piece | Path |
| --- | --- |
| Controller | `app/Http/Controllers/Workspace/DashboardController.php` |
| Aggregator | `app/Domain/Analytics/Services/TenantWorkspaceDashboardService.php` |
| View | `resources/views/dashboard/index.blade.php` |
| Date filter | Reuses `AnalyticsDateRange` + `AnalyticsDateRangeRequest` + `<x-analytics.date-filter>` |
| Tests | `tests/Feature/Dashboard/TenantDashboardTest.php` |

Business scoping is server-side via `BusinessContext` / active membership. Client `business_id` values are never authorization.

### Metrics and sources

| Metric | Available? | Source |
| --- | --- | --- |
| Inbound customer messages | Yes | `TenantChatbotAnalyticsService` period `customer_inbound_messages` |
| Successful AI replies (outbound) | Yes | Period `successful_ai_replies` |
| AI processing failures | Yes | Period `ai_processing_failures` |
| Human handovers | Yes | Period `human_handovers` |
| Gateway success / failure | Yes | `ai_reliability` from `AiGatewayReliabilityAnalytics` |
| Awaiting human | Yes | Current-state snapshot (not period-filtered) |
| AI allowance / remaining / estimated extra | Yes when plan assigned | `AiUsageBillingService::tenantUsageOverview` (calendar month; **estimates**) |
| Draft orders created | Yes | `orders` where `status=draft` and `created_at` in range |
| Proposed orders created | Yes | `orders` where `status=proposed` (UI: Pending Staff Review) |
| Recorded expenses | Yes | Active `expenses` with `occurred_on` in range (sum + count) |
| Pending chatbot proposals | Yes (snapshot) | `orders.status=proposed` with conversation/proposal markers |
| Confirmed orders | Yes (period) | `orders.status=confirmed`, `confirmed_at` in range |
| Fulfilment progress | Yes (snapshot) | Confirmed orders by none / partial / fully fulfilled (`Order` scopes) |
| Pending payments | Yes (snapshot) | Confirmed orders with `payment_status` unpaid or under_review (counts only) |
| Completed sales | Yes (period) | Confirmed AND fully fulfilled, `confirmed_at` in range; same query as `/sales` (`CompletedSalesService`) |
| Profit | **No** | COGS rules not locked — shown as Unavailable |
| Low stock | **No** | No reorder/threshold rule in inventory domain — shown as Unavailable |

Empty datasets show honest zeros / empty states. Unavailable metrics are never substituted with silent zeros.

### Explicit non-goals

- No Task 32 confirmation / fulfilment / delivery / COD.
- No multi-store architecture.
- No new billing ledger or package pricing invention.
- No prepaid credits / payment gateway work.
- No production deployment or live messaging.

### Focused verification

```bash
composer test:with-sqlite -- --filter=TenantDashboardTest
composer test:with-sqlite -- --filter='ChatbotAnalyticsTest|AiUsageBillingTest|WhatsAppMessagingTest'
composer test:with-sqlite
```

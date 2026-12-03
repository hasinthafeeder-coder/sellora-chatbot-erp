# Sellora — Task 32 Local Verification (V1)

Conforms to `SELLORA_BUSINESS_RULES_V1`, `SELLORA_SALES_LIFECYCLE_DECISIONS_V1` (LD-1 – LD-17) and `SELLORA_TASK_32_IMPLEMENTATION_SPEC_V1`. This guide is for **local development only**. It does not authorise deploying, enabling live WhatsApp/email, or calling live Gemini/Meta.

## 0. Safety rules for every step

- Use a local database (SQLite for the automated suite, or a throwaway local Postgres). Never point `.env` at production.
- Leave `GEMINI_API_KEY` empty or fake. Automated tests mock Gemini; manual chat checks in §6 are optional and must use a test key only.
- Leave Meta variables (`META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`) empty. Do not connect a real WhatsApp number.
- Keep `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED` unset (default `false`). No outbound dispatcher ships in this release; see the operations notes.
- Use fictional data only (e.g. `DEMO-*` products, `dev@sellora.test`).

## 1. Automated verification (preferred)

All external services are faked (`Mail::fake`, `Http::fake`, `Queue::fake`, mocked Gemini gateway).

```powershell
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit --filter="OrderLifecycleEvents|OrderConfirmTest|OrderFulfilmentTest|OrderPaymentTest"
```

Then the full suite once:

```powershell
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit
```

Postgres-only tests (`*PostgresTest`) skip on SQLite. They only prove concurrency behaviour when run against a local Postgres (see operations notes, residual risks).

Opt-in local Postgres (isolated `sellora_testing` only — never the app `sellora` DB):

```powershell
$env:RUN_POSTGRES_TESTS='1'
php vendor/bin/phpunit --filter="OrderFulfilmentPostgresTest|OrderIdempotencyPostgresTest|StockConcurrencyPostgresTest"
Remove-Item Env:RUN_POSTGRES_TESTS
```

| Area | Test files |
| --- | --- |
| Confirm (Decisions 1–5) | `tests/Feature/Orders/OrderConfirmTest.php` |
| Fulfilment (Decision 7) | `tests/Feature/Orders/OrderFulfilmentTest.php` |
| Fulfilment concurrency (Postgres) | `tests/Feature/Orders/OrderFulfilmentPostgresTest.php` |
| Payments / COD / bank evidence (Decision 9) | `tests/Feature/Orders/OrderPaymentTest.php` |
| Lifecycle events + inbox (Decision 12) | `tests/Feature/Orders/OrderLifecycleEventsTest.php` |
| Chatbot proposals / commercial extras | `tests/Feature/Chatbot/ChatOrderProposalPipelineTest.php`, `ChatbotCommercialExtrasTest.php`, `SalesContextAndAssistantTest.php` |
| Sales workspace (Decision 10) | `tests/Feature/Sales/SalesWorkspaceTest.php` |

Independent gate report: `docs/SELLORA_TASK_32_LOCAL_PRODUCTION_READINESS_VERIFICATION_V1.md`.

## 2. Manual local setup

```powershell
copy .env.example .env
php artisan key:generate
php artisan migrate
php artisan db:seed --class=DevWorkspaceSeeder
php artisan sellora:seed-demo-catalog --business=test-catalog-business
php artisan serve
```

Sign in at `/sign-in` with the dev workspace account (`LOCAL_AUTH_SETUP.md`). Confirm the migration `order_lifecycle_events` ran (`php artisan migrate:status`).

## 3. Confirm (staff only)

1. Add opening stock to a demo variant (Inventory → movement).
2. Orders → New draft order with 2 units → open the order → **Confirm**.
3. Expect: status `confirmed`; **stock unchanged**; payment `unpaid` with a pending record.
4. Repeat Confirm: no error, no duplicate state.
5. Try confirming an order for more than available stock: expect a blocked confirm, an open item at `/inbox`, and **no** stock change.
6. Events: `order.confirmed` (and `order.insufficient_stock_blocked` for step 5) exist in `order_lifecycle_events` with `outbound_delivery_status = disabled`.

## 4. Fulfil

1. On the confirmed order, record a fulfilment batch for part of the quantity.
2. Expect: stock decreases only now, via an inventory `issue` movement; `fulfilled_quantity` updates.
3. Over-fulfil attempt is rejected with no stock change.
4. Event: `order.fulfilment_batch_created` with the batch id.

## 5. Pay (COD and bank transfer)

- **COD:** after at least one unit is fulfilled, record a COD collection. Expect payment `paid` (or partially paid) and event `order.payment_status_changed`.
- **Bank transfer:** attach a small test image/PDF as evidence → payment `under_review` and an open `/inbox` item; staff decides `paid` / `rejected` / `insufficient`. Evidence alone never marks paid. Event is recorded on each decision; replaying the same decision adds none.
- No chatbot or customer route can mark an order paid (covered by `test_chatbot_and_customers_have_no_route_to_mark_paid_and_claims_are_ignored`).

## 6. Chatbot and sales views (mocks only)

- Chatbot: Gemini is mocked in the suite. Do **not** exercise live Gemini in this pass. The chatbot only creates `proposed` orders; staff confirm (LD-1).
- Sales: `/sales` is a read-only view of fulfilled sales; check that an order appears only after fulfilment.

## 7. Staff inbox (`/inbox`)

- Lists open/assigned items for the **active business only**; resolved items are hidden.
- Read-only: no send/notify actions; `POST /inbox` returns 405.
- Switch to a second business and confirm items do not cross tenants.

## 8. Confirm outbound is off

```powershell
php artisan tinker --execute="dump(config('sellora.notifications.order_lifecycle_outbound_enabled'));"
```

Expect `false`. In the database, `order_lifecycle_events.outbound_delivery_status` and `staff_inbox_items.outbound_delivery_status` should be `disabled` for all rows.

## 9. Not covered here

Post-delivery returns/refunds, tax, discounts, COGS, and real WhatsApp/email delivery are out of scope and must not be exercised or invented.

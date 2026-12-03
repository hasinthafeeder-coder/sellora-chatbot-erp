# Sellora — Task 32 Operations Notes (V1)

Production-readiness notes for the Task 32 order lifecycle (confirm → fulfil → pay, lifecycle events, staff inbox). Documentation only: this pass does not deploy, touch production, or enable live outbound messaging. Deployment steps live in [DEPLOYMENT_RUNBOOK_V1.md](DEPLOYMENT_RUNBOOK_V1.md).

## 1. What ships (summary)

- New tables: `staff_inbox_items`, `order_lifecycle_events`, `fulfilment_batches` (+ lines), `order_payments`, plus new columns on `orders`, `order_items`, `product_variants`, `business_knowledge`.
- Lifecycle events are persisted **best-effort after** a successful commit; a failed insert is logged (`Log::warning`, no payload/secrets) and never rolls back stock or money.
- Outbound delivery is **disabled by default**: `sellora.notifications.order_lifecycle_outbound_enabled` = `false`. No WhatsApp/email dispatcher exists in this release, so even `true` only stamps events `pending`.
- `/inbox` is a read-only staff index (membership + `BusinessContext`).

## 2. Backup reminder (before any future release)

Follow [DEPLOYMENT_RUNBOOK_V1.md](DEPLOYMENT_RUNBOOK_V1.md) §2.3 and §8. In short:

- The deploy script takes an application-code archive and a PostgreSQL dump before it migrates; verify both exist under the configured backup directories before running migrations.
- Take an extra manual database dump before the Task 32 migrations, since they add tables and columns. `.env` and `storage/` (including private payment evidence) are **not** in the code archive and need their own backup.
- Do not run `migrate:rollback` casually on production; see §3.

## 3. Rollback

The Task 32 migrations are additive. Rollback is not claimed safe across data written after release: payments, fulfilment batches, stock issue movements and events are financial/audit records.

Preferred, no-schema rollback:

1. **Stop new Task 32 activity without dropping data.** Revert to the previous application commit (DEPLOYMENT_RUNBOOK §8.3), or temporarily disable the routes by removing/commenting the `orders.confirm`, `orders.fulfil`, `orders.payments.*`, `payments.decide` and `inbox.index` route registrations in `routes/web.php` and running `php artisan route:clear` (then `route:cache` if cached). Hiding routes does not undo recorded data.
2. **Outbound:** no action needed; keep `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED` unset/`false`. This is the only notification kill-switch and it defaults to off.
3. **Events only:** `order_lifecycle_events` can be ignored or truncated without affecting orders, stock or payments, because it is informational. Take a dump first.
4. Do not drop `order_payments`, `fulfilment_batches`, `fulfilled_quantity`, or stock movements to "undo" an order; correct through staff-authorised domain actions instead.
5. Restore from the PostgreSQL dump only as a last resort (runbook §8.2), accepting loss of everything written since the dump.

There is no feature flag for confirm/fulfil/pay beyond route removal. Adding one is a product decision and is not invented here.

## 4. Monitoring checklist

Check after each release and daily while the feature is new:

- [ ] **Queue worker** running (`systemctl status sellora-queue`; runbook §2.5). Queue depth not growing.
- [ ] **Failed jobs:** `php artisan queue:failed` is empty or understood; retry with `php artisan queue:retry <id>` only after fixing the cause.
- [ ] **Application log:** search `storage/logs/laravel.log` for `Order lifecycle event could not be recorded` (event insert failures; orders are unaffected but audit gaps need investigation).
- [ ] **Inbox backlog:** open `/inbox` per business; items older than your service target indicate unreviewed bank-transfer evidence or stock-blocked orders. Spot-check with `select business_id, type, count(*) from staff_inbox_items where status <> 'resolved' group by 1,2;`.
- [ ] **Payments under review:** orders with `payment_status = 'under_review'` that stay there too long.
- [ ] **Stock integrity:** no negative `stock_quantity`; every fulfilment line has a `stock_movement_id`.
- [ ] **Outbound off:** `outbound_delivery_status` is `disabled` on all `order_lifecycle_events` and `staff_inbox_items`.
- [ ] **Meta/Gemini health:** use the Chatbot Control Center and `chatbot/CHATBOT_OPERATIONS_RUNBOOK_V1.md`.

## 5. Residual risks

- **SQLite ≠ Postgres concurrency.** The automated suite runs on SQLite, where `lockForUpdate()` is a no-op and tests are effectively serial. Local opt-in evidence now exists on `sellora_testing` for concurrent fulfilment without an idempotency key (`OrderFulfilmentPostgresTest`), order-create idempotency races, and stock receipt races. Confirm and payment recording concurrency under Postgres are still not covered by dedicated suites — run those before production release if added, and keep Postgres opt-in runs isolated from the SQLite suite.
- **Best-effort events:** events can be missing if an insert fails after a commit (logged only). They are not a ledger and must not be used as the system of record for money or stock.
- **No outbound path:** customers and staff are not notified automatically. Staff must watch `/inbox`.
- **No role matrix:** any active business member can confirm, fulfil and decide payments (no roles invented; business rules §32 still unresolved).
- **Private evidence storage:** payment evidence lives on the private disk; back it up and restrict file permissions.
- **Excluded scope:** post-delivery returns/refunds, tax, discounts, COGS and revenue recognition are not implemented.

## 6. External configuration still required (do not enable in this pass)

- **Meta / WhatsApp:** `META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`, OAuth redirect URI, and per-tenant connections. Keep empty locally; never enable live sends here.
- **Gemini:** `GEMINI_API_KEY` server-side only; automated tests mock it. Vision replies require a vision-capable model and `AI_VISION_ENABLED=true` (default true); live vision is not exercised in the automated suite.
- **Transcription:** `AI_TRANSCRIPTION_DRIVER` defaults to `unavailable`. Use `mock` only in tests/local fakes. No live speech-to-text provider ships in this pass.
- **Inbound media retention:** private disk `inbound_chat_media`; purge with `php artisan sellora:purge-inbound-chat-media` (retention hours via `SELLORA_INBOUND_MEDIA_RETENTION_HOURS`, default 72).
- **Product images:** private disk `product_images`; streamed only through authorised workspace routes. WhatsApp product-photo replies upload via the authenticated Cloud API media endpoint when a connection allows outbound.
- **Messenger / Instagram OAuth asset binding:** UI presents incomplete/honest states; live Page asset binding is not enabled. Do not invent scopes or store fake tokens.
- **Outbound notifications:** any future lifecycle dispatcher needs its own approved design, templates and consent handling before `SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED` is ever set to `true`.
- **Commercial pricing/billing plans:** not defined here; no prices are invented.

See also: [SELLORA_TASK_32_LOCAL_VERIFICATION_V1.md](SELLORA_TASK_32_LOCAL_VERIFICATION_V1.md) and [SELLORA_MEDIA_INTEGRATIONS_UX_COMPLETION_REPORT_V1.md](SELLORA_MEDIA_INTEGRATIONS_UX_COMPLETION_REPORT_V1.md).

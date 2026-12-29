# Sellora — PayHere Recurring Billing V1 (operations notes)

Status: **implemented locally, not externally verified.** No real merchant account,
sandbox account, or public callback endpoint was used while building this. Every
behaviour below is covered by automated tests with synthetic, test-only values.
Nothing here claims the integration is live.

Subordinate to `docs/SELLORA_BUSINESS_RULES_V1.md`. Money is `DECIMAL(12,2)`,
currency `LKR`, timezone `Asia/Colombo`.

## 1. Payment modes

`SELLORA_SUBSCRIPTION_ACQUISITION_MODE` plus configuration decide what customers see:

| Mode | When | Customer options |
| --- | --- | --- |
| `payhere` | mode `payhere_recurring`, `PAYHERE_ENABLED=true`, merchant id + secret set, consistent pricing, currency matches | Monthly card subscription via PayHere **and** bank-transfer enquiry |
| `bank_transfer` | default (`enquiry`), or PayHere selected but not fully configured | Bank-transfer enquiry only |
| `stripe` | legacy Stripe checkout enabled and configured | Legacy Stripe flow (code and historical records preserved) |

If PayHere is selected but incomplete, the site falls back to bank-transfer copy and
CTAs. It never shows a broken card button.

## 2. Configuration (environment only)

Real values go only in the deployment environment, never in source, tests, logs or docs.

| Variable | Default | Notes |
| --- | --- | --- |
| `PAYHERE_ENABLED` | `false` | Gates **new** authorizations only. Notifications for existing agreements are processed whenever the merchant secret is set. |
| `PAYHERE_SANDBOX` | `true` | Live mode needs the literal value `false`. Anything unparseable stays in sandbox. |
| `PAYHERE_MERCHANT_ID` | — | Sandbox and live merchant ids differ. |
| `PAYHERE_MERCHANT_SECRET` | — | **Domain/app-specific** secret generated in the PayHere portal for the exact domain that posts checkout. Server-side only. |
| `PAYHERE_NOTIFY_URL` | route on `APP_URL` | Must be public HTTPS, and PayHere must be able to reach it. Localhost does not work. |
| `PAYHERE_CURRENCY` | `LKR` | Must equal `SELLORA_SUBSCRIPTION_CURRENCY`. |
| `PAYHERE_DEFAULT_COUNTRY` | `Sri Lanka` | |
| `PAYHERE_PENDING_TTL_MINUTES` | `60` | Pending authorizations older than this count as abandoned. A late verified success is still honoured. |
| `PAYHERE_APP_ID` / `PAYHERE_APP_SECRET` | — | Subscription Manager API credentials ("Automated Charging API" permission). **Required for automatic renewals:** without them every renewal is held for admin reconciliation. Also enable automatic cancellation and retry. |
| `PAYHERE_API_TIMEOUT_SECONDS` | `15` | |
| `PAYHERE_RENEWAL_ANCHOR_GRACE_DAYS` | `7` | A late successful retry keeps the billing anchor. |
| `PAYHERE_NOTIFY_RATE_LIMIT_PER_MINUTE` | `120` | Per client IP; see §6. |
| `SELLORA_SUBSCRIPTION_PRICE_LKR` | `2990.00` | **Single price source.** |
| `SELLORA_SUBSCRIPTION_CURRENCY` | `LKR` | |
| `STRIPE_SUBSCRIPTION_DISPLAY_AMOUNT` / `STRIPE_SUBSCRIPTION_PLAN_CODE` | unset | Legacy overrides. If set and different, plans are hidden and activation and new agreements are blocked. Leave unset. |
| `SELLORA_RENEWAL_REMINDER_DAYS` | `7` | |
| `SELLORA_BILLING_EMAIL_ENABLED` | `false` | When false, notifications are recorded as "Not sent — follow up manually". Sending real email needs separate authorization. |
| `SELLORA_BILLING_ADMIN_EMAILS` | platform admins | Comma-separated. |
| `BRAND_PRIVACY_CONTACT_EMAIL` | `BRAND_CONTACT_EMAIL` | Shown in the Privacy Policy. |

## 3. Lifecycle

1. The billing owner (first active member) opens *Billing → Pay monthly by card*,
   enters name, phone and address, and accepts the recurring terms.
2. The server creates a `billing_payhere_agreements` row (`pending_authorization`) with
   order id `SLR…` and amount/currency from `SubscriptionPricing`. It renders a
   standalone auto-submitting form to PayHere checkout. The request `hash` is computed
   server-side. The form is `no-store` / `no-referrer`, and the merchant secret never
   reaches the browser.
3. **The browser return URL never activates anything.** Activation happens only on a
   verified `AUTHORIZATION_SUCCESS` notification. It activates one month and allocates
   the one-time welcome credits, idempotently via `payhere_payment:{payment_id}`.
4. Each `RECURRING_INSTALLMENT_SUCCESS` that the Subscription Manager API confirms
   (see §4) extends by one month; anything unconfirmed is held:
   - early or on-time: from the paid-through date (no overlap);
   - late within the anchor grace: from the previous end;
   - otherwise: from the payment time (lapsed time is never back-filled).
5. `RECURRING_INSTALLMENT_FAILED`: the agreement moves to `payment_failed` and the
   customer and admins are notified. **Paid time is never revoked;** access ends
   naturally at paid-through. A later successful retry restores `active`.
6. Cancellation by the customer moves the agreement to `cancel_requested`.
   - With the API configured, PayHere is called and the agreement becomes `cancelled`.
   - Without it, admins are flagged to cancel in the PayHere portal, then *Mark
     cancelled*.
   - Access continues until paid-through.
7. `RECURRING_COMPLETE` / `RECURRING_STOPPED` are recorded and flagged, but they do
   **not** change the agreement state, because `message_type` is unsigned. An admin
   confirms in the PayHere portal and uses *Mark cancelled*.
   Chargebacks (`status_code -3`) are recorded and flagged for admins. Access is
   **not** revoked automatically (owner decision pending).

## 4. Callback security

- Endpoint: `POST /integrations/payhere/notify`. It is CSRF-exempt on that exact path
  only and rate-limited.
- Responses:
  - `503` when not configured.
  - `400` for malformed input.
  - `403` for the wrong merchant or signature; nothing is stored.
  - `200` for processed, duplicate, or signed-but-rejected notifications.
  - `500` on an unexpected error, so PayHere may retry.
- `md5sig = UPPER(md5(merchant_id + order_id + payhere_amount + payhere_currency + status_code + UPPER(md5(secret))))`,
  compared with `hash_equals`.
- Checked against the stored agreement: environment, merchant, currency, exact
  amount, subscription id binding. A mismatch is stored as `rejected` and flagged.
- `payment_id`, `subscription_id`, `message_type` and all `item_rec_*` fields
  (including the installment counter) are **not signed**. Every success callback for
  one agreement therefore has the same `md5sig` and can be replayed with those fields
  changed. Consequences:
  - The initial authorization is applied once per agreement. The signed
    order id + success status proves PayHere charged that order.
  - A renewal is applied only when the Subscription Manager API returns exactly one
    record for that payment id, under the agreement's bound subscription id, with
    the agreement's `order_id`, status `RECEIVED`, and the exact amount and currency.
  - Missing API credentials, no bound subscription id, timeouts, non-2xx responses,
    unparseable bodies, no match, duplicate matches, or any field mismatch mean the
    notification is **held** for reconciliation (*Approve* after checking the PayHere
    portal, or *Dismiss*).
  - The installment counter is recorded but never used to accept or reject a
    payment. `installments_paid` counts applied payments only.
  - A PayHere payment id can be applied once across all agreements: application
    checks plus a partial unique index. Admin approval refuses payment ids that are
    already applied.
  - Payments are applied only while the business's billing owner still matches the
    agreement's owner.
- Unknown statuses or message types are never treated as success.
- Card fields and `md5sig` are discarded. They are never persisted or logged.
- Installments that arrive before authorization are stored as `deferred` and
  re-evaluated after activation.

## 5. Sandbox testing (not yet performed)

Prerequisites:

- A PayHere sandbox merchant account.
- A domain-specific sandbox merchant secret for the exact public domain.
- A public HTTPS URL reaching this app, for example a staging host or a tunnel. Set
  it in `APP_URL` / `PAYHERE_NOTIFY_URL`.

Steps:

1. Set `SELLORA_SUBSCRIPTION_ACQUISITION_MODE=payhere_recurring`, `PAYHERE_ENABLED=true`,
   `PAYHERE_SANDBOX=true`, and the sandbox merchant id and secret.
2. Subscribe as a billing owner with a PayHere sandbox test card. Expect the agreement
   to become `active` only after the notify call arrives, never on the return page.
3. PayHere's sandbox charges the first recurring installment about a minute after
   authorization.
   - **Without API credentials:** expect it to be **held**. Every renewal is held
     without the API. Approve or dismiss it in *Admin → Subscriptions & renewals*.
   - **With sandbox `PAYHERE_APP_ID` / `PAYHERE_APP_SECRET`:** expect it to be
     confirmed and applied. If it is held, read the hold reason. A missing `order_id`
     in the payments response means PayHere's response shape differs from this
     implementation's assumption, and the verifier must be adjusted using that
     evidence.
4. Test a failing card, customer cancellation (with and without API credentials), and
   duplicate delivery (resend from the PayHere portal if available).
5. Things to confirm and record during sandbox testing:
   - PayHere's retry behaviour on non-200 responses;
   - the exact `item_rec_install_paid` semantics (informational only);
   - the `subscription_id` format, and that it is present on `AUTHORIZATION_SUCCESS`;
   - that `/subscription/{id}/payments` returns `payment_id`, `order_id`, `status`,
     `amount` and `currency` per payment, and that installments carry the original
     `order_id`;
   - the `status_code` and `message_type` sent with `RECURRING_STOPPED` /
     `RECURRING_COMPLETE`;
   - the chargeback notification shape.

## 6. Infrastructure assumptions

- **Proxy / client IP:** rate limiting is per client IP. Behind a load balancer or CDN,
  configure `TrustProxies`. Otherwise every request shares the proxy IP.
- **Locks:** subscription periods are serialised with a database row lock on the
  billing owner. Enquiry submission uses `Cache::lock`, so production needs a shared
  cache store that supports atomic locks (database or Redis, not `array`; `file` only
  for a single server).
- **Queue/scheduler:** notifications are dispatched after commit. Run a queue worker,
  plus the scheduler for `sellora:billing-renewal-reminders` (daily 09:00
  Asia/Colombo) and `sellora:billing-notifications:retry` (every 15 minutes).
- **Live Subscription Manager API:** PayHere must whitelist the server's outbound IP.

## 7. Rollout checklist

1. Legal review and approval of the Terms §8 and Privacy Policy changes.
2. Owner decisions in §8 recorded.
3. PayHere live merchant approved. Domain/app registered and its domain-specific live
   secret generated. Subscription Manager API key created and server IP whitelisted.
   Without it, every renewal needs manual admin approval.
4. Successful sandbox run (§5) on staging, with results recorded.
5. Run migrations `2026_12_21_000002`–`000005` on production through the normal
   release process. Take a backup first. **Never roll back
   `2026_12_21_000001_create_subscription_enquiries_tables` against a database that
   contains real enquiries.**
6. `TrustProxies`, the cache store, the queue worker and the scheduler are verified.
7. Set environment variables (§2). Keep `SELLORA_BILLING_EMAIL_ENABLED=false` until
   outbound email is separately authorized.
8. Enable `PAYHERE_ENABLED=true` with `PAYHERE_SANDBOX=false`. Watch the admin console
   for held and rejected notifications during the first renewal cycle.

## 8. Owner, legal and configuration decisions (not invented in code)

- Chargeback policy: whether, and when, to revoke access.
- Refund policy (Terms defer to the commercial agreement).
- Retention period for billing, enquiry and notification records.
- Privacy contact address (`BRAND_PRIVACY_CONTACT_EMAIL`).
- Late-payment anchoring grace (`PAYHERE_RENEWAL_ANCHOR_GRACE_DAYS`).
- Whether to operate without Subscription Manager API credentials, which means
  manually approving every renewal.
- Refund handling: there is no automated refund path. Refunds issued in PayHere do
  not shorten paid periods in Sellora.
- Authorization to send real billing emails.

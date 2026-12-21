# BizBot by FeederGlobal — Stripe staging checklist

**Status:** Implementation shipped in code; live credentials remain external blockers.  
**Do not** commit secrets, push, or deploy production without explicit authorization.

## Required environment variables

```env
APP_NAME=BizBot
BRAND_PRODUCT_NAME=BizBot
BRAND_ATTRIBUTION="BizBot by FeederGlobal"
BRAND_OPERATOR_NAME=FeederGlobal

STRIPE_ENABLED=true
STRIPE_SECRET=sk_test_...
STRIPE_PUBLISHABLE_KEY=pk_test_...
STRIPE_WEBHOOK_SECRET=whsec_...
STRIPE_CURRENCY=LKR
STRIPE_SUBSCRIPTION_ENABLED=true
STRIPE_SUBSCRIPTION_PRICE_ID=price_...
STRIPE_SUBSCRIPTION_DISPLAY_AMOUNT=2990.00

SELLORA_PAYMENT_TOPUP_ENABLED=true
# Configure only approved pack commercial terms — do not invent prices:
# STRIPE_CREDIT_PACK_1_CODE=...
# STRIPE_CREDIT_PACK_1_PRICE_ID=price_...
# STRIPE_CREDIT_PACK_1_CREDIT_AMOUNT=...
# STRIPE_CREDIT_PACK_1_DISPLAY_AMOUNT=...
# STRIPE_CREDIT_PACK_1_CURRENCY=LKR
```

## Stripe Dashboard (test mode)

1. Create a Product/Price for the standard monthly subscription matching the approved LKR 2,990 baseline (or the settlement currency your Stripe account supports).
2. Create Prices for each prepaid credit pack only after pack sizes/prices are commercially approved.
3. Confirm whether LKR is enabled for the merchant account. If not, create Prices in a supported settlement currency and keep display amounts honest in config.
4. Add webhook endpoint: `POST {APP_URL}/integrations/stripe/webhook`
5. Subscribe at least to:
   - `checkout.session.completed`
   - `checkout.session.expired`
   - `invoice.paid`
   - `customer.subscription.updated`
   - `customer.subscription.deleted`
   - `charge.refunded`
   - `charge.dispute.created`
6. Copy the webhook signing secret into `STRIPE_WEBHOOK_SECRET`.

## Application steps

1. `composer install`
2. `php artisan migrate` (additive Stripe tables only; review first)
3. `npm ci && npm run build`
4. Ensure queue worker is running if other jobs are enabled (Stripe webhook handler is synchronous HTTP).
5. Smoke test:
   - Open `/` — BizBot landing
   - Register → create business
   - `/billing/usage` → Subscribe with Stripe (test card)
   - Confirm browser success page does **not** grant credits alone
   - Confirm webhook fulfills subscription + welcome credits once
   - Top-up flow when packs are configured
6. Admin: `/admin/billing/stripe` configuration health (no full secrets)

## Safety notes

- Browser redirects never grant entitlements.
- Webhooks are signature-verified; CSRF is exempt only for `/integrations/stripe/webhook`.
- Duplicate Stripe events are idempotent via `billing_stripe_webhook_events.stripe_event_id` and purchase fulfillment locks.
- Refunds/disputes restrict related credit allocations; they do not silently delete ledger history.
- Manual/admin subscription activation remains available through existing services.

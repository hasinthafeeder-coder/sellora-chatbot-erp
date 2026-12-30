# Sellora Billing Architecture V1.1

**Status:** Revised policy baseline — selected commercial policies approved; remaining open decisions and implementation gates retained  
**Product:** Sellora by FeederDigital  
**Scope:** Single-plan subscription billing, welcome credits, prepaid AI credits, centralized Gemini usage metering, payment processing, and administrator cost/profit reporting  
**Authority:** Complements `SELLORA_BUSINESS_RULES_V1`. Does not modify locked business rules. This revision does not authorize code implementation.

---

## 1. Purpose

Define the approved commercial and billing policy baseline for Sellora, including:

1. One monthly subscription package.
2. One-time promotional welcome credits.
3. Usage-based AI credit charging.
4. Prepaid credit allocation and expiry.
5. Business-level usage attribution and platform-level provider cost accounting.
6. Administrator reporting for estimated gross contribution and estimated net profit.
7. Payment processing, lifecycle controls, security, and implementation gates.

Billing data must remain isolated by business. FeederDigital manages the centralized AI provider integration; Sellora customers do not need to supply their own Gemini API credentials.

This document distinguishes approved policy decisions from proposed policies, open decisions, and proposed architecture. It does not assert that any billing feature is already implemented.

## 2. Relationship to authoritative Sellora documents

| Document                           | Relevance                                                                                                                                                                                         |
| ---------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `SELLORA_BUSINESS_RULES_V1`        | Multi-business isolation, server-resolved `BusinessContext`, fixed-precision monetary values (`DECIMAL(12,2)`), default currency `LKR`, timezone `Asia/Colombo`, and modular monolith boundaries. |
| `ARCHITECTURE.md` / `DECISIONS.md` | Modular Laravel monolith, thin controllers, `AIProviderInterface`, and application database as the conversation source of truth.                                                                  |
| `SELLORA_UI_UX_ARCHITECTURE_V1`    | UI must not own authorization or financial truth.                                                                                                                                                 |
| `SELLORA_DESIGN_SYSTEM_V1`         | Presentation guidance only; does not determine billing policy.                                                                                                                                    |

SaaS subscription billing, prepaid AI credits, and provider costs are separate from future commerce sales, inventory, and business finance domains.

## 3. Approved policy decisions

### 3.1 Commercial subscription

1. Sellora offers **one standard subscription package** at launch.
2. Subscription price: **LKR 2,990 per month**.
3. The package provides access to available platform features without feature-based restrictions between subscription tiers.
4. AI processing remains usage-metered. Platform feature access does not imply unlimited AI processing without sufficient credits.
5. The subscription billing interval is monthly.
6. The subscription price and credit amounts are denominated in LKR for the initial commercial baseline.

No additional Growth or Business subscription tiers are part of this launch baseline.

### 3.2 One-time welcome credits

7. Each eligible new business receives **LKR 2,000 in welcome AI credits once**.
8. Welcome credits are promotional credits and must not be granted again on ordinary subscription renewal.
9. Welcome credits expire after **three months from successful credit allocation**.
10. Welcome credit allocation must be attributable to the relevant business and recorded in the credit ledger.
11. Repeated signup events, webhook retries, subscription renewals, and duplicate allocation attempts must not grant the same welcome benefit more than once.
12. Welcome credits are credit value available for eligible AI usage, not an assertion that Sellora incurs LKR 2,000 in provider costs.

The exact eligibility criteria for a new business, including treatment of deleted, reactivated, or duplicate accounts, remain to be defined.

### 3.3 AI credit conversion

13. The initial AI credit charging multiplier is **2.2× measured provider cost**.
14. The calculation is based on the applicable measured provider cost for a billable AI operation, converted to LKR using the applicable recorded exchange-rate rule.

Initial formula:

`Customer AI credit debit = measured provider cost in LKR × 2.2`

15. The applicable model pricing, exchange rate, cost calculation, and conversion-rule version must be retained with the usage record.
16. Money calculations must use fixed-precision decimal arithmetic, not floating-point arithmetic.
17. Provider usage measurements and estimates must be distinguished from finalized provider billing charges.
18. The multiplier is a usage-pricing rule; it does not guarantee overall business profitability.

The exact provider-rate source, FX source, rounding convention, and treatment of non-AI messaging or infrastructure costs must be specified before implementation.

### 3.4 Purchased prepaid credits

19. Purchased prepaid AI credits expire after three months.
20. The expiry period starts after successful credit allocation following verified payment.
21. Credit consumption follows **earliest-expiry-first**, regardless of credit source.
22. Purchased credit allocation records must include quantity, purchase reference, allocation timestamp, expiry timestamp, and applicable purchase terms.
23. Expired credits cannot be spent unless an authorized correction or restoration policy explicitly permits it.
24. Credits must not be allocated solely because a payment initiation request was received; payment must first be verified.

Platform admins can add purchased credits by hand after checking a payment (LKR 1 paid = 1 credit). The payment reference is required, works once across all tenants, and the action is audited.

### 3.5 Subscription lifecycle

25. Cancellation preserves subscription access through the already-paid billing period.
26. On suspension or subscription expiry, unexpired purchased credits remain recorded, but AI usage is blocked until the business is eligible again.
27. Reactivation restores access to unexpired purchased credits using their original expiry dates.
28. Following failed renewal, automated AI replies pause until payment succeeds, and conversation history is preserved.
29. The one-time welcome-credit benefit is not repeated on subscription renewal.

Approved 2026-12-30: every verified paid renewal adds **LKR 1,500 renewal AI credits** once (`SELLORA_RENEWAL_CREDIT_AMOUNT`). The first paid period adds welcome credits only. Renewal credits expire three months after allocation and are not cash revenue. The LKR 2,000 welcome allowance must not be treated as a recurring monthly allowance.

### 3.6 Centralized AI provider

30. FeederDigital manages the centralized Gemini integration.
31. Sellora customers do not need to provide their own Gemini API credentials.
32. Provider credentials remain server-side and must never be exposed to browsers or business users.
33. Customer credit accounting and provider-cost accounting must remain separate.
34. AI usage and provider costs must be attributable to the correct business.

### 3.7 AI eligibility and low-credit handling

35. Automated AI replies pause when a business is not eligible, including insufficient spendable credits, subscription expiry, suspension, or failed renewal.
36. AI must not silently create negative customer credit balances.
37. The business owner should be notified when approximately **90% of the available credit allowance has been consumed**.
38. At credit exhaustion, automated AI processing pauses and the owner is prompted to top up where the connected channel and interface permit.
39. Incoming messages and conversation history should be preserved where the connected channel permits, even when AI processing cannot proceed.
40. Failed or retried requests must not result in duplicate customer credit deductions.

The notification threshold and delivery mechanism must be configurable and duplicate notifications must be controlled. Exact retry schedules remain open.

The owner gets one warning at 90% and one when credits are used up, per credit cycle. A renewal or top-up starts a new cycle. Warnings are always recorded and are emailed when `SELLORA_BILLING_EMAIL_ENABLED=true`. Credit limits are on by default; AI also stays paused until prices are loaded with `php artisan sellora:sync-ai-prices`.

### 3.8 Administrator cost and profitability reporting

41. The FeederDigital administrator dashboard must provide platform-level subscription revenue, prepaid credit purchase revenue, AI usage, provider cost, and profitability reporting.
42. The dashboard must distinguish **estimated provider cost** from **actual or reconciled provider cost**.
43. The dashboard must report both:

- Estimated gross contribution.
- Estimated net profit.

44. Reporting must use recorded billing and usage data, not browser-calculated values or user-supplied business identifiers.
45. Dashboard values must identify their reporting period and calculation basis.
46. Provider costs must be attributable to the relevant business and model wherever the available provider measurements support this attribution.

Gross contribution and estimated net profit must not be presented as interchangeable metrics.

Definitions:

- **Recognized subscription revenue:** subscription revenue recognized for the reporting period under the accounting policy to be established.
- **Prepaid credit revenue:** verified credit-purchase revenue, adjusted for applicable refunds and the selected accounting treatment.
- **Estimated AI/provider cost:** recorded provider usage multiplied by the applicable versioned provider rates and FX assumptions.
- **Estimated gross contribution:** recognized revenue minus the costs classified as direct service-delivery costs.
- **Estimated net profit:** recognized revenue minus all included operating costs and other applicable expenses.

The exact revenue-recognition method, accounting treatment of unspent credits, and classification of direct versus operating costs remain open. Until those policies are defined, dashboard calculations must be clearly labelled as estimates rather than audited profit.

## 4. Proposed policies — awaiting explicit approval

The following policies from the original baseline remain proposals unless separately approved.

### 4.1 Refunds and payment failures

- Refund eligible unused prepaid packs under a published policy and applicable law.
- Refund the unused portion of partially used packs where permitted.
- Temporarily restrict affected credits and necessary AI billing access during chargeback review.
- Retry failed subscription payments according to a defined schedule and notify the owner.
- No AI grace period after failed renewal.
- No automatic prorated subscription refund; access continues through the paid period, subject to applicable law.

### 4.2 AI usage charging and reconciliation

- No customer debit if a failed request produces no billable result; provider-side costs are tracked separately.
- Idempotency prevents duplicate customer charges, while the actual cost of every provider attempt is reconciled.
- Do not call Gemini when the business has insufficient credits; pause AI and prompt the owner to top up.
- Use versioned, model-specific conversion rules and retain the applicable version on each usage record.
- Reserve sufficient credits before expensive processing, settle the final eligible charge using available usage measurements, and release unused reservations.
- Define handling for provider usage that is reported late, missing, or corrected after initial settlement.

### 4.3 Credit exhaustion and operational safeguards

- Retain incoming messages and conversation history where the connected channel permits.
- Do not automatically replay messages without valid authorization.
- Allow manual replies where channel capabilities and permissions permit.
- Enforce per-business spending limits and a platform-wide emergency spending cap.
- Only authorized FeederDigital administrators may adjust credits, with a recorded reason and an audit entry.
- Use append-only correction entries that preserve original transactions.

### 4.4 Welcome-credit eligibility and abuse prevention

- Define how to identify an eligible new business.
- Prevent duplicate promotional allocation across retries and repeated onboarding events.
- Establish a documented procedure for correcting promotional credit allocations.
- Determine whether welcome credits may be restored following account recovery or administrative correction.

## 5. Open decisions

The following remain unresolved and must not be invented by implementation agents.

1. Prepaid credit pack sizes and selling prices.
2. Payment gateway and supported payment methods.
3. Authoritative provider pricing source and exact Gemini model identifiers.
4. FX source, refresh frequency, and exchange-rate versioning.
5. Rounding rules for credit debits and minimum debit precision.
6. (Resolved 2026-12-30, see 3.5) Recurring monthly AI allowance: LKR 1,500 per verified paid renewal.
7. Per-business quotas and platform-wide emergency spending cap amounts.
8. Tax, invoice, receipt, and applicable accounting requirements.
9. Renewal retry schedule and notification delivery channels.
10. Exact expiry timestamp convention, timezone handling, and equal-expiry tie-break.
11. Billing permission matrix and authorized FeederDigital administrator identity.
12. Refund, chargeback, and failed-request policy approval.
13. Subscription upgrade/downgrade and proration rules if the commercial model changes later.
14. Billing currency versus business currency behavior.
15. Retention and access rules for financial and usage records beyond existing conversation-history requirements.
16. Expiry-reminder schedule.
17. Welcome-credit eligibility rules and abuse-prevention controls.
18. Accounting treatment for prepaid credit sales, unused balances, promotional credits, refunds, and subscription revenue.
19. Definition of direct service-delivery costs versus operating costs for gross contribution and net profit.
20. Treatment of Meta messaging fees, hosting, database, storage, media processing, payment fees, and other platform costs in the profitability model.
21. Reconciliation schedule and handling of delayed or adjusted provider billing data.

## 6. Proposed architecture (not existing implementation)

All schema, module, and runtime details below remain proposed design. They are not assertions about existing production code.

### 6.1 Modular boundary

- Keep billing within the existing Laravel modular monolith.
- Proposed domain boundary: `app/Domain/Billing`.
- Controllers remain thin; billing domain/application services own billing logic.
- Reuse existing business context and server-side authorization patterns.

```text
Authenticated User
        ↓
Active Business Membership
        ↓
BusinessContext
        ↓
Billing / AI Usage Resource
```

Browser-supplied business identifiers must never establish billing authority.

### 6.2 Separation from commerce finance

Keep Sellora SaaS billing separate from commerce sales, inventory, stock movement, and general business finance. AI credits must not be recorded as product stock or sales-order balances.

### 6.3 Credit accounting

Maintain auditable records for:

- Subscription allocations and resets, if a recurring allowance is approved.
- One-time promotional welcome-credit allocation.
- Prepaid-credit purchases and allocations after verified payment.
- Credit reservations, settlements, and releases.
- Usage debits, expirations, refunds, and authorized adjustments.

Historical transactions must not be silently overwritten. Corrections use append-only compensating entries.

### 6.4 Credit consumption

The approved consumption rule is earliest-expiry-first across eligible credit sources.

Reservations must be transactionally safe under concurrent requests. A request must not spend the same credits twice. Expiry and tie-breaking details must follow the rules approved before implementation.

### 6.5 AI usage metering and cost attribution

For each relevant AI operation, record where available:

- Business ID and request idempotency key.
- Conversation and channel reference.
- Provider and model identifier.
- Available input, output, audio, image, and other usage measurements.
- Applicable provider pricing and FX versions.
- Estimated provider cost and later reconciled cost.
- Applicable 2.2× conversion-rule version.
- Credit reservation, final debit, and any released balance.
- Processing outcome and retry information.

The exact measurements depend on the selected model and provider response. Missing measurements must not be silently represented as verified actual cost.

### 6.6 Admin dashboard architecture

The administrator dashboard should be backed by server-side billing and usage records.

It should provide:

- Subscription and verified top-up revenue for a selected period.
- AI request counts and usage by model and media type.
- Estimated and reconciled provider costs.
- Estimated gross contribution and estimated net profit.
- Per-business cost and usage breakdowns for authorized administrators.
- Failed requests, retries, reconciliation differences, and credit adjustments.
- Clear timestamps, reporting periods, currency, and estimation status.

Do not expose provider credentials or allow the dashboard to alter financial truth through client-side calculations.

### 6.7 Payment processing

- Do not grant purchased credits until payment is verified.
- Verify payment-provider notifications and process them idempotently.
- Store provider transaction references and reconciliation status.
- Handle duplicate notifications, delayed confirmations, failed payments, refunds, and chargebacks safely, subject to approved payment policies.
- Select a payment provider only after confirming supported currencies, fees, refunds, settlement, and applicable requirements.

The payment gateway remains open.

### 6.8 Money, concurrency, and credentials

- Use fixed-precision monetary values aligned with `DECIMAL(12,2)` and the platform's monetary conventions.
- Never use floating-point arithmetic for money.
- Design for concurrent reservations, verified payment events, and duplicate-request protection.
- Preserve historical price and conversion-rule versions applicable to each transaction.
- Keep provider credentials server-side.
- Enforce per-business authorization for billing records and operations.
- Do not invent roles or permissions while the billing permission matrix remains unresolved.

## 7. Implementation gates

These gates remain mandatory. Approval of this policy baseline does not mean implementation has started.

| Gate | Name                                                      | Condition                                                                                                |
| ---- | --------------------------------------------------------- | -------------------------------------------------------------------------------------------------------- |
| B0   | Policy and architecture approval                          | Commercial baseline approved; remaining decisions required for the next implementation phase identified. |
| B1   | Schema design                                             | Only after B0 approval and repository/architecture review.                                               |
| B2   | Ledger and concurrency controls                           | After schema approval.                                                                                   |
| B3   | AI usage integration                                      | After provider pricing, FX, rounding, and charging rules are implementation-ready.                       |
| B4   | Payment gateway and prepaid packs                         | After gateway and payment policies are approved.                                                         |
| B5   | Subscription lifecycle, notifications, and admin controls | After relevant policies and permissions are approved.                                                    |
| B6   | Refunds, chargebacks, and reconciliation                  | After policy and applicable legal requirements are reviewed.                                             |

Before implementation begins, review the existing Sellora repository and architecture documents; identify reusable components, proposed schema changes, dependencies, security risks, and required tests.

Do not begin unrelated Catalog or business modules as part of billing work.

## 8. Required implementation safeguards

When implementation is authorized:

- Keep SaaS credit accounting separate from Sales, Inventory, and general business Finance domains.
- Keep subscription status, business eligibility, credit balance, provider cost, and revenue reporting distinct.
- Use atomic transactions or equivalent concurrency controls for reservations and settlements.
- Preserve historical price and conversion-rule versions.
- Ensure provider failures and retries cannot cause duplicate customer credit deductions.
- Make welcome-credit allocation idempotent.
- Test cross-business access, concurrent spending, expiry, renewal, duplicate webhooks, failed payments, cost reconciliation, and credit adjustments.
- Verify behavior against PostgreSQL and the selected payment provider before production.
- Test that dashboard totals reconcile to their underlying ledger and usage records.
- Label estimates accurately and do not present unverified estimates as actual costs or audited profit.

## 9. Versioning

This revision establishes the single-package commercial baseline, one-time welcome-credit amount and expiry, initial AI credit multiplier, and admin profitability reporting requirements.

All other unresolved decisions remain open, and previously proposed policies remain proposed unless explicitly approved.

Any later changes to package pricing, credit conversion, expiry, payment, accounting, or authorization policies require an explicit policy revision.

**Implementation status:** No code changes, migrations, payment capture, credit allocation, or production billing changes are authorized by this document alone.

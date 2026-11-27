# Sellora Billing Architecture V1

**Status:** Draft — approved policy baseline recorded; proposed policies and open decisions remain unapproved; implementation gated  
**Product:** Sellora by FeederDigital  
**Scope:** Subscription billing, prepaid AI credits, centralized Gemini usage, payment processing and cost controls  
**Authority:** Complements `SELLORA_BUSINESS_RULES_V1`. Does not modify locked business rules. Does not authorize implementation.

---

## 1. Purpose

Define the billing architecture and policy baseline required before implementing Sellora subscriptions, prepaid AI credit packs, payment processing and AI usage metering.

This document records:

1. **Approved policy decisions** — may be treated as the billing policy baseline.
2. **Proposed policies** — awaiting explicit approval; not locked.
3. **Open decisions** — unresolved; must not be invented by implementation.
4. **Proposed architecture** — design intent only; not existing implementation.
5. **Implementation gates** — phase order only; not authorization to begin any phase.

Billing data must be isolated by business. FeederDigital manages the centralized AI provider integration; Sellora customers do not need to supply their own Gemini API credentials.

---

## 2. Relationship to authoritative Sellora documents

| Document | Relevance to billing |
| --- | --- |
| `SELLORA_BUSINESS_RULES_V1` | Multi-business isolation; server-resolved BusinessContext; money as fixed-precision decimal (`DECIMAL(12,2)`); AI is not system of record; defaults currency `LKR`, timezone `Asia/Colombo`; modular monolith; unlocked roles/permissions (§32). |
| `ARCHITECTURE.md` / `DECISIONS.md` | Modular Laravel monolith; thin controllers; Gemini behind `AIProviderInterface`; application DB as conversation source of truth. |
| `SELLORA_UI_UX_ARCHITECTURE_V1` | UI must not own authorization or financial truth; workspace Settings/Administration may later surface billing UX without inventing permissions. |
| `SELLORA_DESIGN_SYSTEM_V1` | Presentation only; no billing policy authority. |

**Conformance note:** SaaS billing (subscriptions, prepaid AI credits, provider cost) is separate from future commerce sales, inventory and business finance domains. Billing must not invent unlocked rules from `SELLORA_BUSINESS_RULES_V1` §32 (roles, taxes, discounts, sales lifecycle, human handover, etc.).

---

## 3. Approved policy decisions

These are the approved billing policy baseline. Commercial amounts, gateway choice and other open items in §5 remain unresolved.

### 3.1 Subscription-included credits

1. Subscription-included credits reset at each renewal.
2. Unused included credits do not roll over.

Supporting baseline (not commercial values): each subscription plan may include an explicitly defined AI credit allowance attributable to a specific business and subscription period. Allowance amounts remain open (§5).

### 3.2 Purchased prepaid credits

3. Purchased prepaid AI credits expire after three months.
4. The expiry period starts after successful credit allocation following verified payment.
5. Credit consumption follows **earliest-expiry-first** ordering regardless of credit source.
6. The exact timestamp convention, time zone and equal-expiry tie-break remain open (see §5).

Supporting baseline: businesses may purchase additional AI credit packs; each allocation must record quantity, purchase reference, allocation time, expiry time and applicable purchase terms; expired credits cannot be spent unless an authorized correction or restoration policy explicitly permits it. Pack sizes and prices remain open (§5).

### 3.3 Subscription lifecycle

7. Cancellation preserves subscription access through the already-paid billing period.
8. On suspension or subscription expiry, unexpired purchased credits remain recorded, but AI use is blocked until the business is eligible again.
9. Reactivation restores access to unexpired purchased credits using their original expiry dates.
10. Following failed renewal, automated AI replies pause until payment succeeds, and conversation history is preserved.

### 3.4 Centralized AI provider

11. FeederDigital manages the centralized Gemini integration.
12. Sellora customers do not need to supply their own Gemini API credentials.

Supporting baseline: provider credentials remain server-side and must never be exposed to browsers or business users; AI usage and provider costs must be attributable to the relevant business; customer credit accounting and provider-cost accounting must be recorded separately.

### 3.5 Usage eligibility (approved baseline only)

- Automated AI replies pause when the business is not eligible (including insufficient spendable credits, suspension, subscription expiry, or failed renewal as above).
- AI must not silently create negative customer credit balances.
- Conversation history remains preserved under the lifecycle rules above.

Operational details such as low-balance notification thresholds, inbound retention under channel limits, manual replies and spending-cap amounts are **proposed or open**, not approved (see §4 and §5).

---

## 4. Proposed policies — awaiting explicit approval

The following are **not** locked or approved. Do not implement them as settled rules.

### 4.1 Refunds and payment failures

- Refund eligible unused prepaid packs under a published policy and applicable law.
- Refund the unused portion of partially used packs where permitted.
- Temporarily restrict affected credits and necessary AI billing access during chargeback review.
- Retry failed subscription payments according to a defined schedule and notify the owner.
- No AI grace period after failed renewal.
- No automatic prorated subscription refund; access continues through the paid period, subject to applicable law.

### 4.2 AI usage charging

- No customer debit if a failed request produces no billable result; provider-side charges are tracked separately.
- Idempotency prevents duplicate customer charges, while the actual cost of every provider attempt is reconciled.
- Do not call Gemini when the business has insufficient credits; pause AI and prompt the owner to top up or upgrade.
- Use versioned, model-specific conversion rules and retain the applicable version on each usage record.

### 4.3 Credit exhaustion and operations

- Notify owners at 20%, 10% and 0% of usable credits.
- Retain incoming messages and conversation history where the connected channel permits.
- Do not automatically replay messages without valid authorization.
- Allow manual replies where channel capabilities and permissions permit.
- Enforce per-business spending limits and a platform-wide emergency spending cap.
- Only authorized FeederDigital administrators may adjust credits, with a recorded reason and an audit entry.
- Use append-only correction entries that preserve original transactions.

---

## 5. Open decisions

The following remain unresolved and must not be invented by implementation agents:

1. Subscription tiers, prices, billing intervals and included-credit allowances.
2. Prepaid pack sizes and selling prices.
3. Credit conversion formula and initial conversion-rule version.
4. Per-business quotas and platform-wide spending cap amounts.
5. Payment gateway and supported currencies.
6. Tax, invoice and receipt requirements.
7. Renewal retry schedule and notification delivery channels.
8. Exact three-month expiry timestamp convention and time zone.
9. Equal-expiry tie-breaking.
10. Billing permission matrix and authorized FeederDigital administrator identity.
11. Refund, chargeback and failed-request policy approval (see §4.1–§4.2).
12. Subscription upgrade/downgrade and proration rules.
13. Billing currency versus business currency behavior.
14. Retention and access rules for financial and usage records (beyond conversation-history preservation already approved).
15. Expiry-reminder schedule (distinct from low-balance proposals in §4.3).

---

## 6. Proposed architecture (not existing implementation)

All schema, module and runtime details below are **proposed design**. They are not present as a billing implementation today and must not be treated as shipped behavior.

### 6.1 Modular boundary

- Keep billing within the existing Laravel modular monolith.
- Proposed domain boundary: `app/Domain/Billing`.
- Controllers remain thin; billing domain/application services own billing logic.
- Reuse existing business context and server-side authorization patterns:

```text
Authenticated User
        ↓
Active Business Membership
        ↓
BusinessContext
        ↓
Billing / AI usage resource
```

- Browser-supplied business identifiers never establish billing authority.

### 6.2 Separation from commerce finance

- Keep Sellora SaaS billing (subscriptions, prepaid AI credits, provider cost) separate from future commerce sales and inventory finance.
- Do not mix SaaS credit ledgers with product stock, sale confirmation or business expense ledgers.

### 6.3 Core concepts (keep distinct)

| Concept | Meaning |
| --- | --- |
| Subscription status | Plan period and lifecycle state for the business. |
| Business eligibility | Whether the business may consume AI (subscription/access gates). |
| Credit balance | Spendable customer credits under approved consumption rules. |
| Provider cost | FeederDigital’s cost of Gemini (and related) usage — separate from customer credits. |

### 6.4 Credit accounting

Maintain auditable records for:

- Subscription-credit allocations and resets.
- Prepaid-credit purchases and allocations (after verified payment).
- Credit **reservation**, **settlement** and **release**.
- Usage debits, expirations, refunds and authorized adjustments.

Historical transactions must not be silently overwritten. Corrections use append-only compensating entries that preserve original transactions.

### 6.5 Credit consumption (approved rule)

**Only documented consumption rule:** earliest-expiry-first, regardless of whether credits originated from subscription inclusion or prepaid purchase.

Equal-expiry tie-break and exact expiry timestamp/time-zone conventions remain open (§5).

Reservations must be transactionally safe under concurrent requests. A request must not spend the same credits twice.

### 6.6 AI usage metering (design intent)

- Attribute billing and AI usage to the correct business.
- Record business, request, conversation/channel, model, available provider usage measurements, credit conversion version and resulting customer credit debit — once conversion rules are approved.
- Distinguish estimated costs from actual provider-reported charges.
- Maintain separate customer credit accounting and provider-cost accounting.
- Enforce per-request limits, per-business quotas and a platform-wide spending safeguard **after** quota/cap amounts are approved.

### 6.7 Payment processing (design intent)

- Do not grant purchased credits until payment is verified.
- Verify payment-provider notifications and process them idempotently.
- Store provider transaction references and reconciliation status.
- Handle duplicate notifications, delayed confirmations, failed payments, refunds and chargebacks safely — subject to approved payment and refund policies.
- Select a payment provider only after confirming supported currencies, fees, refunds, settlement and applicable requirements (**gateway remains open**).

### 6.8 Money, concurrency and credentials

- Use fixed-precision monetary values (align with platform `DECIMAL(12,2)` / fixed-precision standard); never floating-point arithmetic for money.
- Design for concurrent reservations, verified idempotent payment events and duplicate request protection.
- Treat PostgreSQL concurrency behavior as a required verification target before production.
- Keep provider credentials server-side only.
- Use per-business authorization for all billing records and operations.
- Billing permission matrix remains open; do not invent roles (see `SELLORA_BUSINESS_RULES_V1` §4 / §32).

### 6.9 Proposed schema note

Any tables, ledgers, webhook stores or admin adjustment records described for billing are **proposed design only**. Schema design is gated (see §7 gate B1) and must not be invented as production schema in this document beyond the conceptual requirements above.

---

## 7. Implementation gates

These are **proposed phase gates**, not authorization to begin any phase.

| Gate | Name | Condition |
| --- | --- | --- |
| **B0** | Policy and architecture approval | Required before billing implementation. |
| **B1** | Schema design | Only after B0 approval. |
| **B2** | Ledger and concurrency controls | Only after schema approval. |
| **B3** | AI usage integration | Only after credit conversion and charging rules are approved. |
| **B4** | Payment gateway and prepaid packs | Only after the provider and payment policies are approved. |
| **B5** | Subscription lifecycle, notifications and administrative controls | After their relevant policies are approved. |
| **B6** | Refunds, chargebacks and reconciliation | After policy and applicable legal requirements are reviewed. |

Do not implement production billing, payment capture, credit expiry automation or automatic renewal until B0 (and subsequent applicable gates) are explicitly approved.

Do not begin Catalog or unrelated business modules as part of billing work.

Before implementation begins under an approved gate: review the existing Sellora repository and architecture documents; identify reusable components; report proposed schema changes, dependencies, security risks and tests.

---

## 8. Required implementation safeguards (when authorized)

- Keep credit accounting separate from Sales, Inventory and general business Finance domains.
- Keep subscription status, business eligibility, credit balance and provider cost as separate concepts.
- Use atomic transactions or equivalent concurrency controls for reservations and settlements.
- Preserve historical price and conversion-rule versions applicable to each transaction (once conversion rules are approved).
- Ensure provider failures and retries cannot cause duplicate customer credit deductions.
- Include tests for cross-business access, concurrent spending, expiry, renewal, duplicate webhooks, refunds and payment failures.
- Verify behavior against PostgreSQL and the supported payment provider before production launch (provider selection remains open).

---

## 9. Versioning

This document records the approved billing policy baseline, explicitly unapproved proposals, open decisions and proposed architecture.

Once open rules needed for a gate are approved, publish an implementation-ready revision and treat subsequent changes as explicit policy revisions. Do not silently convert proposed or open items into approved rules.

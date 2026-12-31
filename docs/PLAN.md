# BizBot completion plan (updated 31 Dec 2026)

## How to work (වැඩ කරන විදිහ)

1. එක task එකකට අලුත් Cursor chat එකක්. මේක විතරක් type කරන්න: `Read docs/PLAN.md and do task <ID> only.`
2. Cursor plan එක පෙන්නුවම බලලා OK කියන්න.
3. Tests pass වුණාම commit කරලා box එක tick කරන්න.

## Rules for every task

- Read AUDIT_BIZBOT.md, this file and the .cursor rules before working.
- Work only on the task asked. First check what already exists. Show a plan and files, then wait for OK.
- Every query, job and webhook is scoped to the business. Test that business A cannot touch business B.
- Show migrations and wait for OK. Never delete data, deploy or touch production without asking.
- Never print or commit secrets.
- For Meta and Gemini APIs, check current official docs.
- Every new page follows the owner / manager / agent permissions.
- Finish with tests and build, and report what you could not verify.

## Done

- [x] T1 Webhook tenant routing
- [x] T2 Pause stops automatic replies
- [x] T2b Human takeover re-check (Messenger/Instagram)
- [x] T3 Deactivated tenants
- [x] T4 AI credits and limits
- [x] T5 Password reset
- [x] T6 Roles and invites
- [x] T7 Bank transfer billing
- [x] T7b Missed-while-paused marker
- [x] T8 Meta deletion and deauthorize callbacks
- [x] T9 WhatsApp Embedded Signup
- [x] T10 Facebook and Instagram messaging
- [x] T11 WhatsApp message cost
- [x] T12 Ad and lead attribution
- [x] T13 Order cancel and return

---

# Part A: Implementation

## [ ] C1 Check earlier items (first)

Report DONE / PARTIAL / MISSING with file evidence, then fix only what I approve:

- Credits: 1,000 per month for LKR 2,990, no rollover; top-ups 500 (LKR 1,750) and 1,000 (LKR 3,000); trial 50; every AI reply = 1.
- Voice and image replies on WhatsApp, Messenger and Instagram. Voice in Sinhala/Singlish/English. Images match only this business's products. A payment slip never marks an order paid.
- Price and stock filtering done in code, not by the model (benchmark showed a 15,900 item listed as under 15,000).
- Replies use the customer's language and script. Tamil is allowed only when the customer writes Tamil. Kannada never. If a reply fails the check, regenerate once, then hand to staff. Do not strip characters. Product names stay as they are.
- Retry on 503/timeouts, then a configurable fallback model, without double replies or charges.

## [ ] T14 Auto orders from chat

- Flow: collect items, variant, name, phone, address > show summary with delivery fee > customer confirms > create order.
- Per-business setting: auto-confirm or staff review (default staff review).
- Prices and stock come from the database. Reserve stock in a transaction.
- Same confirmation or retried webhook never creates a second order.
- Unclear answers or changes go back to the summary or to a human.

## [ ] T19 Many accounts per business

- Any number of Facebook Pages, Instagram accounts and WhatsApp numbers.
- Report where code or database assumes one per channel, then fix.
- Replies always go from the account that received the message.
- Per-account on/off, inbox filter and attribution. One account belongs to one business only.

## [ ] T16 Send order outcomes to Meta

- Instant Form leads: Conversions API for CRM with lead stages, successful and unsuccessful.
- Click-to-WhatsApp/Messenger/Instagram: Conversions API for Business Messaging. Send only supported events; tell me if unsuccessful outcomes cannot be sent.
- Triggered by order status changes, including changes that will come from an external system later.
- Dataset per business/account, deduplication, retries, Meta time limits, sent/failed log.

## [ ] T17 Ads manager: view and control

- Ad accounts, campaigns, ad sets, ads with spend, results and delivered orders.
- Pause, resume and budget edit with confirmation and audit log. Owner/manager only.

## [ ] T18 Ads manager: create

- Click-to-WhatsApp, click-to-Messenger and lead form campaigns: audience, budget, schedule, creative.
- Always created paused; user activates after a review screen showing the budget.
- Show Meta rejection errors clearly.

## [ ] T20 Comment moderation (Facebook and Instagram, including ad comments)

- Off by default, settings per account.
- Free rules first (banned words, links, phone numbers), AI only for the rest.
- Default action is hide (reversible); delete only if the business enables it.
- Complaints that are not abusive are never hidden; flag for staff.
- Action log with undo. Ignore our own comments. Test Sinhala and Singlish examples.

## [ ] T21 Automatic comment replies

- Keyword rules with fixed text, optional AI reply using real product data.
- Optional one private message to the commenter within Meta's time limit.
- No duplicates, rate limited, stops when paused or out of credits.

## [ ] T22 Credits for every AI feature

- One credit service for every AI call; log feature, tokens, cost, credits.
- Customer reply (text/voice/image) 1; AI comment check 0.1; AI comment reply 1; AI ad text 2; rules, failures and manual replies 0.
- Editable by super-admin. Usage breakdown for the business. A test fails if an AI call bypasses the service.

## [ ] T15 Invoices

- Order invoices: print and PDF, per-business name, logo and numbering.

## [ ] S1 Security review

- Report only: tenant isolation, webhooks, permissions, uploads, rate limits, secrets. Run PostgreSQL test group. Then fix what I approve.

---

# Part B: Feeder connection

## [ ] F0 (Feeder repo, can be done any time)

Read AUDIT_FEEDER.md. Fix only: committed env files (list variable names to rotate, do not rewrite history); password reset code shown on screen; courier file marking unknown statuses as Returned; phone lookup showing other resellers' orders. Explain the invoice double deduction and write a read-only check, no code change. Plan first, tests, no deploy.

## [ ] F-doc (BizBot repo)

Owner first copies AUDIT_FEEDER.md to docs/integrations/AUDIT_FEEDER.md.
Write docs/integrations/FEEDER_INTEGRATION.md for a Cursor agent in the Feeder repo:

- Reseller connects by API key/secret issued in the Feeder reseller portal; one reseller = one BizBot business.
- Extend the existing signed integration API (check whether "Sellora" there means this product).
- Endpoints: products, variants, stock, images, reseller selling price (never supplier cost, only assigned products), idempotent create order with stock reservation, order lookup.
- Signed status webhooks with outbox and retries from OrderStatusService::transition; include delivery time.
- Errors, sample requests and responses, Feeder files and migrations to change, acceptance tests.
- Mark anything not confirmed from the audit.

## [ ] F1 (Feeder repo)

Owner copies FEEDER_INTEGRATION.md into the Feeder repo. Compare it with the real code, list mismatches, show a plan, wait for OK, then implement with tests. No deploy.

## [ ] B1 (BizBot repo)

Build the BizBot side of FEEDER_INTEGRATION.md (updated with F1's changes): connect screen, product/stock sync, send confirmed orders, receive status webhooks (signature, duplicates, out of order), trigger T16. Test with a fake Feeder.

## [ ] B2 End to end (local or staging for both)

Connect one reseller > sync products > chat order > appears in Feeder > mark delivered > BizBot updates > Meta event queued. Then returned and cancelled cases.

---

# Part C: Meta test app

## [ ] M1 Guide

Write docs/META_TEST_GUIDE.md: create the test app, products, permissions, webhook fields, HTTPS staging URL, .env names, test accounts, and a checklist for every feature above.

## [ ] M2 Test (owner)

Several accounts, chat order, voice, image, lead form, Events Manager test events, paused campaign, hidden comment, credit deductions, two-business isolation, Feeder order. Fix one bug per chat.

## Before public launch

- [ ] Staging, backups (restore tested), secrets rotated, error monitoring, working mail
- [ ] Meta Business Verification and App Review
- [ ] Onboarding wizard, help pages, landing and pricing page

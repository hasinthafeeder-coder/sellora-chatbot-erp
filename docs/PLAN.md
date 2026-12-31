BizBot completion plan
වැඩ කරන විදිහ
මේ file එක BizBot repo එකේ docs/PLAN.md විදිහට තියන්න.
පහළ Rules කොටස .cursor/rules/bizbot.mdc විදිහට save කරන්න.
එක task එකකට අලුත් Cursor chat එකක්. Task prompt එක paste කරන්න.
Cursor plan එක පෙන්නුවම බලන්න (සැක නම් Claude ට paste කරන්න), ඊට පස්සේ "OK" කියන්න.
Staging එකේ ඔයාම test කරන්න. හරි නම් commit / merge කරලා checklist එක tick කරන්න.
Task 0: පටන් ගන්න කලින් (ඔයා කරන්න)
[ ] දැනට git status එකේ තියෙන uncommitted changes බලලා commit කරන්න
[ ] වෙනම staging server එකක් සහ staging database එකක්
[ ] Production database backup එකක් ගන්න, restore වෙනවද බලන්න
[ ] BizBot සහ Feeder secrets rotate කරන්න
Rules (.cursor/rules/bizbot.mdc)

---

## alwaysApply: true

- Read AUDIT_BIZBOT.md and docs/PLAN.md before working.
- Work only on the task asked. No unrelated refactoring.
- First show a short plan and the files to change, then wait for OK.
- Every query and job must be scoped to the tenant. Add a test proving tenant A cannot touch tenant B.
- Ask before any database migration. Migrations must not delete data.
- Never print or commit secrets. Never deploy or touch the production database.
- For Meta APIs, check the current official documentation; do not rely on memory.
- Finish by running tests and build, and report what you could not verify.
- The product is pre-launch with no active businesses. Backward compatibility with old data is not required; prefer the clean design. Schema changes are allowed, but show the migration and wait for OK. Never delete data or deploy without asking.
  Milestone 1: Safety
  [x] T1 Fix webhook routing: one delivery can contain several tenants. Route every entry, change and message to its own tenant; log and ignore unknown accounts. Add a two-tenant test.
  [x] T2 Make "Pause chatbot" and the not-yet-activated state stop all automatic replies and follow-ups. Still save incoming messages.
  [x] T2b Messenger/Instagram sender must re-check human takeover right before sending, like WhatsApp.
  [x] T3 Deactivated tenants must get no replies, no follow-ups and no AI cost.
  [x] T4 Explain how AI credits, renewals, top-up and limits work now. Then make renewal grant the plan's credits, enable limits by default, block AI after expiry, and warn the tenant when credits are low.
  ඔයා තීරණය කරන්න: renewal එකකට credits කීයද?
  Milestone 2: SaaS basics
  [x] T5 Add secure password reset by email: single-use expiring token, rate limited, no account enumeration.
  [x] T6 Add team invites and roles (owner, manager, agent). Enforce permissions on the server for all routes, using the route appendix in the audit.
  [x] T7 Complete manual bank-transfer billing: payment request, super-admin approval, activation, renewal, expiry reminders, payment history, audit log.
  [x] T7b Show messages received while the bot was paused as needs attention.
  Milestone 3: Meta (අනිත් tenants ලට අවශ්‍යයි)
  [x] T8 Add Meta data deletion and deauthorize callbacks, verify signatures, and check the privacy policy and terms pages cover the data we use.
  [x] T9 Implement WhatsApp Embedded Signup as a Tech Provider: connect, token storage encrypted, webhook subscribe, disconnect.
  [x] T10 Complete Facebook Page and Instagram connection and messaging end to end, with human handover.
  [ ] T11 Reduce billed WhatsApp messages: combine replies to one customer message into one where possible, respect the 24-hour window, record message cost per tenant.
  [ ] T12 Save ctwa_clid, ad referral data and leadgen_id on the first contact and link them to the order.
  ඔයා කරන්න: Meta Business Verification, T8–T10 හරි ගියාම App Review submit කරන්න (screen recordings එක්ක).
  Milestone 4: Orders
  [ ] T13 Add order cancel and return with stock restore and a clear state machine.
  [ ] T14 Auto-place orders after the customer confirms in chat, with a per-tenant setting: auto-confirm or staff review (default: staff review). Prevent duplicate orders and overselling.
  [ ] T15 Add invoices for orders (print and PDF).
  ➜ Pilot launch මෙතන

Feeder resellers 3–5 දෙනෙක් එක්ක. App Review approve වෙනකම් Meta app එකේ role එකක් දීපු අයට විතරයි connect කරන්න පුළුවන්.

Milestone 5: Feeder integration

Feeder repo එකේ (එකටත් ඉහළ rules එකම දාන්න, file නම් වෙනස් කරලා):

[ ] F0 Roadmap file එකේ Prompt B (security සහ money bugs)
[ ] F1 Extend the existing signed integration API with stock, image URLs and the reseller's selling price. Never expose supplier cost. Only assigned products.
[ ] F2 Add an idempotent create-order endpoint that reserves stock and creates the order as pending confirmation.
[ ] F3 Add signed status webhooks with an outbox and retries, hooked into OrderStatusService::transition.

BizBot repo එකේ:

[ ] B1 Using Feeder's API contract (I will paste it), send confirmed orders to Feeder and apply status webhooks safely (signature check, duplicates, out-of-order).
Milestone 6: Meta quality feedback
[ ] T16 Send order and Delivered events to Meta: Conversions API for Business Messaging for click-to-message ads, and Conversions API for CRM for Instant Form leads. Deduplicate, retry, per-tenant dataset. Check current Meta docs for allowed events and time limits first.
Milestone 7: Ads manager (launch එකට පස්සේ)
[ ] T17 Add pause/resume and budget edit for existing campaigns, with confirmation and audit log.
[ ] T18 Add campaign creation for click-to-WhatsApp and lead form ads. New ads are created paused.
Paid launch එකට කලින්
[ ] Do a security review of tenant isolation, webhooks, file uploads and rate limits. Report only, then fix what I approve.
[ ] Error monitoring, daily backups, uptime alert
[ ] App Review approved
[ ] Sign up → pay → connect → chat → order → delivered: අලුත් account එකකින් සම්පූර්ණයෙන් test කරන්න

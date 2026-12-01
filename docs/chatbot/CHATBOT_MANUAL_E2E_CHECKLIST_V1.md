# Sellora Chatbot — Manual End-to-End Verification Checklist

**Document type:** Manual verification guide  
**Automated coverage:** Mocked Meta Graph + Gemini HTTP in PHPUnit. This checklist covers live configuration beyond mocks.

Mark each item pass/fail. Separate mocked CI results from live Meta/Gemini verification.

## A. Automated (mocked) — no live credentials

```bash
composer test:with-sqlite -- --filter='Chatbot|ConversationInbox|AiUsage|AiGateway|MetaPlatform|WhatsApp'
```

Optional PostgreSQL:

```bash
# Windows PowerShell example
$env:RUN_POSTGRES_TESTS=1
vendor/bin/phpunit --group=postgres --filter='Chatbot|WhatsApp|AiUsage|ConversationHandover'
```

## B. Live environment prerequisites

- [ ] PostgreSQL migrated (`php artisan migrate`)
- [ ] Queue worker running (`php artisan queue:work`)
- [ ] `GEMINI_API_KEY` set
- [ ] `META_APP_ID`, `META_APP_SECRET`, `META_WEBHOOK_VERIFY_TOKEN`, `META_OAUTH_REDIRECT_URI` set
- [ ] Meta app webhook points at `https://<host>/integrations/meta/webhook`
- [ ] WhatsApp product + phone number eligible for Cloud API

## C. Tenant chatbot setup

1. [ ] Sign in as tenant owner/member with active business context.
2. [ ] Open `/chatbot` — status shows Not Configured / Active / Paused correctly.
3. [ ] Activate chatbot; flash success appears; status Active.
4. [ ] Pause chatbot; status Paused; conversation history preserved.
5. [ ] Setup checklist shows incomplete Meta/WhatsApp steps until connected.

## D. Business knowledge

1. [ ] Open `/chatbot/knowledge`.
2. [ ] Save description, hours, delivery areas/fee, COD, return policy, FAQs, assistant instructions.
3. [ ] Reload page — values persist.
4. [ ] Leave optional fields empty — save succeeds; AI conversations do not crash.

## D2. FAQ learning

1. [ ] Open `/chatbot/faqs` (Control Center → FAQ learning).
2. [ ] Ask the bot a business-specific question with no configured answer → pending row appears under Questions to review (not for greetings).
3. [ ] Approve and activate an answer → future equivalent question receives the approved text.
4. [ ] Draft / deactivated / archived FAQs do not answer customers.
5. [ ] Edit an active FAQ → status returns to draft until re-approved.
6. [ ] Tenant isolation: another business’s FAQs/pending questions are not visible.

## E. WhatsApp connect

1. [ ] `/chatbot/platforms/whatsapp_business` shows the **manual** connection form (WABA ID, Phone Number ID, Access Token) with guidance on where to find values in Meta.
2. [ ] Meta App Secret is **not** requested. Password-style token field never prefills a saved token.
3. [ ] Submit valid IDs + token (live Meta) → connection saved as Connected; webhook subscription result reported honestly if it fails.
4. [ ] Control Center shows Connected — awaiting activity (not Operational yet) until inbound/outbound evidence exists.
5. [ ] Credentials never appear in HTML/JSON/logs. Replacing the token requires pasting a new token.
6. [ ] Optional: Authorize with Meta appears only when `META_APP_ID` / `META_APP_SECRET` / redirect are configured.
7. [ ] Disconnect clears credentials, stops outbound, preserves conversation history and billing records.
8. [ ] Live Meta verification status: mark **NOT RUN** if credentials/tunnel unavailable.

## F. Inbound WhatsApp text (live)

1. [ ] Send a WhatsApp text to the connected number.
2. [ ] Webhook accepted (`platform_webhook_events` status progresses; worker processes event).
3. [ ] Conversation appears in `/conversations` with customer message.
4. [ ] If chatbot Active and not in human handover: AI assistant reply generated.
5. [ ] Outbound reaches `accepted` (provider `wamid`); later `sent`/`delivered`/`read` only after status webhooks.
6. [ ] Control Center health moves toward Operational after inbound evidence.

## G. AI failure recovery

1. [ ] Simulate/transiently break Gemini (invalid key or timeout) then restore.
2. [ ] Inbound customer message remains once; no duplicate `provider_message_id`.
3. [ ] Transient failure retries via queue; eventual success does not create duplicate assistant replies or duplicate `ai_reply:{message_id}` ledger rows.
4. [ ] Permanent auth failure terminates within configured tries; event not left falsely successful.

## H. Human handover and manual reply

1. [ ] Claim/assign conversation; AI suppressed while needs human / assigned.
2. [ ] Internal note never appears as customer-visible and is never dispatched.
3. [ ] Manual human reply queues WhatsApp outbound; UI must not claim Delivered until status webhook.
4. [ ] Resume AI only when allowed; resolve/reopen behave as designed.
5. [ ] Audit events recorded without secrets/raw prompts.

## I. Duplicate webhook / concurrency

1. [ ] Replay the same inbound webhook — still one customer message.
2. [ ] Concurrent recovery (PostgreSQL) does not duplicate assistant reply or billing ledger entry.

## J. Proposed order from chat (Task 36 — local)

1. [ ] With an active catalog variant, chat (or WhatsApp) a clear buy request with quantity.
2. [ ] Assistant reply succeeds; when extraction is ready, a `proposed` order exists (Orders UI / DB).
3. [ ] Order `status` is `proposed` only — never confirmed; stock quantity unchanged.
4. [ ] Incomplete browse turns do not create orders.
5. [ ] Extraction AI calls are not billable (only customer-visible assistant replies bill).

## K. Billing

1. [ ] Only successful persisted customer-visible assistant replies bill (`successful_ai_reply`).
2. [ ] Inbound, status webhooks, human replies, notes, suppressed/failed AI are not billable.
3. [ ] Tenant `/billing/usage` estimates only; Super Admin ledger immutable.
4. [ ] `php artisan billing:reconcile-ai-usage` dry-run by default.

## L. Analytics

1. [ ] Tenant `/chatbot/analytics` date filters + timezone (`Asia/Colombo` default).
2. [ ] AI reliability from `ai_request_events`; success rate n/a when attempts = 0.
3. [ ] WhatsApp outbound delivery failures not counted as AI-generation failures.
4. [ ] Super Admin `/admin/analytics` paginated; Tenant A cannot see Tenant B.

## M. Paused / unconfigured / disconnect

1. [ ] Paused or not configured: inbound stored; AI suppressed.
2. [ ] Disconnect WhatsApp: outbound stopped; further AI auto-replies appropriately suppressed for that transport.

## N. Queue exhaustion

1. [ ] Exhaust inbound AI retries — job stops; event not marked processed as success on permanent failure path.
2. [ ] Ambiguous outbound submission marked `action_required`, not silently successful.

## External blockers (document if unmet)

- Meta app review / permissions / phone eligibility
- Instagram/Messenger messaging OAuth not enabled in Sellora
- Live Gemini quota / regional availability
- Production TLS + public webhook URL

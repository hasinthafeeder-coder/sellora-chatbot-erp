# WhatsApp Manual Connection — Completion Report V1

**Product:** Sellora by FeederDigital  
**Date:** 2026-11-28  
**Authority:** `SELLORA_BUSINESS_RULES_V1` (unchanged)  
**Task 32:** Remains **BLOCKED** — no confirmation / fulfilment / delivery / COD work in this pass.  
**Scope:** Simple manual WhatsApp Cloud API connection for tenants (no Embedded Signup / OAuth onboarding requirement).

---

## 1. Verdict

**Local implementation: COMPLETE (automated).**  
**Live Meta verification: NOT RUN.**  
**Production readiness: NOT CLAIMED.**

Tenants can connect WhatsApp by pasting WABA ID, Phone Number ID, and an access token. Sellora verifies assets via Graph, encrypts the token on `platform_connections`, and reuses the existing webhook / outbound / health stack. Automated tests mock Meta HTTP; they are not live verification.

---

## 2. Files changed

### Application

| Path | Change |
| --- | --- |
| `app/Domain/Chatbot/Services/WhatsAppManualConnectionService.php` | **New** — verify WABA/phone via Graph, subscribe apps, upsert connection |
| `app/Domain/Chatbot/Integrations/Meta/MetaGraphException.php` | **New** — safe Graph failures (status / retryable / redacted) |
| `app/Domain/Chatbot/Integrations/Meta/MetaGraphClient.php` | Richer error mapping; never logs tokens/secrets |
| `app/Domain/Chatbot/Integrations/Meta/Providers/WhatsAppCloudProvider.php` | Prerequisites updated for manual path |
| `app/Domain/Chatbot/Support/IntegrationRegistry.php` | Setup notes mention manual connect without OAuth |
| `app/Domain/Chatbot/Integrations/WhatsApp/WhatsAppOutboundDispatcher.php` | Explicit connection re-check before provider HTTP |
| `app/Http/Requests/Chatbot/ConnectWhatsAppManualRequest.php` | **New** — validation; prohibits app secret / client business_id |
| `app/Http/Controllers/Workspace/ChatbotControlCenterController.php` | Manual connect action; safe connection payload; disconnect → setup |
| `routes/web.php` | `chatbot.platforms.whatsapp.manual-connect` |
| `resources/views/chatbot/setup.blade.php` | Manual form + Meta guidance; password token; never prefills token |

### Tests

| Path | Change |
| --- | --- |
| `tests/Feature/Chatbot/WhatsAppManualConnectionTest.php` | **New** — auth, isolation, verify failures, encryption, disconnect/outbound |
| `tests/Feature/Chatbot/ChatbotControlCenterTest.php` | Setup page expects manual form; disconnect redirects to WhatsApp setup |

### Docs / env

| Path | Change |
| --- | --- |
| `docs/chatbot/WHATSAPP_MANUAL_CONNECTION_COMPLETION_REPORT_V1.md` | This report |
| `docs/integrations/META_PLATFORM_INTEGRATION_NOTES_V1.md` | Manual connection section |
| `docs/chatbot/CHATBOT_OPERATIONS_RUNBOOK_V1.md` | Ops steps for manual connect |
| `docs/chatbot/CHATBOT_MANUAL_E2E_CHECKLIST_V1.md` | Live checklist updated |
| `docs/SELLORA_COMPLETION_AUDIT.md` | Status + test counts |
| `docs/LOCAL_DEVELOPMENT_COMPLETION_REPORT_V1.md` | Pass evidence |
| `.env.example` | Non-secret comments only (manual connect vs server `META_APP_SECRET`) |

**Not changed:** `docs/SELLORA_BUSINESS_RULES_V1.md`; Task 32 workflows; Embedded Signup.

---

## 3. Security controls

| Control | Behaviour |
| --- | --- |
| Auth | Session auth + `business.context` middleware |
| Membership | Active membership required (`PlatformConnectionPolicy::connect`) |
| Tenant ownership | Upsert / disconnect scoped to resolved BusinessContext; cross-tenant claim rejected |
| Secrets | Access token encrypted (`encrypted:array`); hidden from serialization; never returned or prefills |
| App Secret | Prohibited on tenant form; platform `META_APP_SECRET` stays server-side |
| Logging | Graph / outbound errors redact token-like strings |
| Verification | Graph must resolve phone + WABA and confirm phone ∈ WABA before Connected |
| Disconnect | Clears credentials, `outbound_enabled=false`; preserves conversations and billing |
| Queued outbound | Re-checks `allowsOutboundDispatch()` in prepare + perform paths |

---

## 4. Required tenant-side Meta setup

1. Meta Developer App with WhatsApp / Cloud API (or existing WABA).
2. Copy **WhatsApp Business Account ID (WABA ID)** from WhatsApp Manager / Business Suite / API Setup.
3. Copy **Phone Number ID** from Developer App → WhatsApp → API Setup (not the dialable number alone).
4. Create a temporary or System User **access token** with WhatsApp messaging permissions.
5. Paste values into Sellora Chatbot → WhatsApp setup → Verify and connect.
6. Ensure platform operators configured webhook callback URL + `META_WEBHOOK_VERIFY_TOKEN` + `META_APP_SECRET` on the Sellora server so inbound POST signatures verify.
7. Do **not** enter Meta App Secret into Sellora as a tenant. Meta Business ID is not required.

---

## 5. Test results (executed)

### Focused

```text
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit --filter "WhatsAppManualConnectionTest|ChatbotControlCenterTest"
OK (29 tests, 186 assertions)
```

### WhatsApp / Meta / inbox regressions

```text
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit --filter "WhatsApp|MetaPlatform|MetaPage|ConversationInbox|ChatbotControlCenter"
OK, but some tests were skipped! Tests: 77, Assertions: 405, Skipped: 2
```

### Full supported SQLite suite

```text
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit
OK, but some tests were skipped! Tests: 479, Assertions: 2546, Skipped: 8
```

### Opt-in PostgreSQL

```text
$env:RUN_POSTGRES_TESTS='1'; vendor/bin/phpunit --group postgres
OK (8 tests, 81 assertions)
```

### Frontend build

**NOT RUN** — no Vite/JS/CSS asset changes (Blade only).

### Live Meta E2E

**NOT RUN** — no live WABA / phone / token / public HTTPS webhook exercised in this pass. Automated Meta HTTP was mocked only.

---

## 6. Status distinctions (honest)

| Signal | Meaning |
| --- | --- |
| Connected | Token + WABA/phone verification succeeded; row persisted |
| webhook_subscribed | `subscribed_apps` succeeded (may be false with explicit note) |
| Operational | Requires inbound or provider-accepted outbound evidence (unchanged Control Center health) |
| Outbound enabled | Cleared on disconnect; queued jobs refuse send |

---

## 7. Residual risks / gaps

- Live token validity, permission grants, and webhook delivery unproven without Meta credentials + public HTTPS.
- Temporary Meta tokens expire; tenants must paste a replacement (no silent refresh).
- Embedded Signup / multi-asset picker still absent (by design for this task).
- Messenger/Instagram OAuth UI still stubbed.
- Task 32 remains blocked.

---

## 8. Conformance

- Reused `platform_connections`, Laravel encrypted credentials, `MetaGraphClient`, webhook registration attempt, outbound dispatcher, connection health, and tenant authorization.
- No inventing Graph API versions (uses `config('meta.graph_version')`).
- No platform Meta app secret exposure.
- No Task 32 confirmation/fulfilment implementation.

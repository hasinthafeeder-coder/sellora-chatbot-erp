# SELLORA — AI Sales & Order E2E Completion Report V1

**Date:** 2026-11-27  
**Authority:** `SELLORA_BUSINESS_RULES_V1` (v1.1)  
**Sales lifecycle principles:** `SELLORA_SALES_LIFECYCLE_DECISIONS_V1.md` (LD-1 – LD-17)  
**Task 32:** Remains **BLOCKED** — no ERP confirmation / fulfilment / delivery / COD / stock-at-confirm work performed or claimed.

---

## 1. Verdict

**PARTIALLY COMPLETE — approved path verified to `proposed` order only.**

The customer journey is verified end-to-end through:

```text
Platform inbound (tenant-resolved)
  → ConversationManager + SalesAssistant (tenant knowledge)
  → Explicit customer confirmation of itemized summary
  → ChatOrderProposalPipeline gate (5 customer fields + confirm)
  → OrderProposalValidator + CreateProposedOrderAction
  → OrderService::createProposed (status = proposed, stock unchanged)
```

**Customer confirmation → ERP confirmed sale is NOT verified and must not be claimed.**  
LD-1: only an authorized authenticated business member may confirm. AI and customers cannot. Task 32 implementation specification + release are still required.

---

## 2. Actual customer journey and verified transitions

| Step | Transition | Status | Evidence |
| --- | --- | --- | --- |
| 1 | Inbound webhook → durable `platform_webhook_events` | Verified | MetaWebhookIngestService + signature verify |
| 2 | Tenant resolve via `platform_connections` | Verified | Never from client/AI business id |
| 3 | Conversation thread + multi-turn state | Verified | PlatformConversationResolver + messages |
| 4 | Tenant catalog / knowledge / prices / COD policy text | Verified | SalesContextService (informational COD/fees) |
| 5 | Product Q&A + variant/qty discussion | Verified | SalesAssistantService + prompts |
| 6 | Collect 5 customer fields | Verified (gate) | name, address, postal_code, phone, phone_secondary |
| 7 | Itemized summary + explicit customer confirm | Verified (gate) | `customer_confirmed` required before persist |
| 8 | Cancel / edit before confirm | Verified | Missing confirm → no persist; corrections keep gate closed |
| 9 | Create **proposed** ERP order | Verified | `CreateProposedOrderAction` → `OrderService::createProposed` |
| 10 | Duplicate webhook / confirm / concurrent | Verified | provider_message_id + idempotency + existing-proposal skip |
| 11 | Human handover + AI suppression | Verified | HumanHandoverService + ConversationManager |
| 12 | AI recovery after provider failure | Verified | WhatsAppInboundAiRecovery* |
| 13 | Staff ERP confirm / freeze | **Blocked** | Task 32 |
| 14 | Stock deduction | **Not at confirm**; issue-time only (Task 32) | LD-2 / LD-6 preserved |

---

## 3. Existing functionality reused

- `ConversationManager`, `SalesAssistantService`, `SalesContextService`
- `AiGateway` / Gemini provider + order extraction prompt
- `OrderExtractionService`, `OrderProposalValidator`, `OrderLineResolver`, `Money`
- `CreateProposedOrderAction` / `OrderService::createProposed`
- WhatsApp Cloud inbound/outbound + durable webhook ingest
- Human handover inbox foundation
- Hybrid AI usage billing (successful AI reply only; extraction not billed)

---

## 4. Gaps closed in this pass

1. **Chat persistence gate** — require explicit `customer_confirmed` + five customer detail fields before `proposed` create.
2. **Order detail columns** — `postal_code`, `customer_phone_secondary` persisted on orders.
3. **Duplicate confirmation** — reuse open `proposed` for conversation. `replace_existing_proposal=true` is accepted for intent metadata but does not supersede/create a second open proposal until a business rule is approved (Phase 4B).
4. **Messenger / Instagram text adapters** — Page Messaging inbound + Send API outbound when a connection exists (OAuth UI still stubbed).
5. **Channel outbound router** — agent replies dispatch via WhatsApp or Page Messaging by channel.

---

## 5. Files changed (selected) and reasons

### Created

| File | Reason |
| --- | --- |
| `database/migrations/2026_11_27_000010_add_order_customer_detail_fields.php` | Persist postal + secondary phone |
| `app/Domain/Chatbot/Integrations/Meta/PageMessaging/*` | Messenger/IG text inbound/outbound |
| `app/Domain/Chatbot/Jobs/DispatchMetaPageOutboundMessage.php` | Async Page Send API |
| `app/Domain/Chatbot/Services/PlatformOutboundRouter.php` | Channel outbound routing |
| `tests/Feature/Chatbot/MetaPageMessagingTest.php` | Messenger/IG regression |
| `docs/AI_SALES_ORDER_E2E_COMPLETION_REPORT_V1.md` | This report |

### Modified (selected)

| File | Reason |
| --- | --- |
| `ChatOrderProposalPipeline.php` | Confirmation + detail gate; existing-proposal skip |
| `Order.php` / `OrderService` / `OrderProposalValidator` / `OrderExtractionService` | New fields |
| `order_extraction_v1.md` / `sales_agent_tenant_v1.md` | Collect 5 fields; require confirm; propose-only |
| `ProcessPlatformWebhookEvent.php` | Route Page Messaging separately from WhatsApp |
| `ConversationAgentService.php` | Use PlatformOutboundRouter |
| `IntegrationRegistry.php` / Meta notes / ORDER_EXTRACTION.md | Honest platform status |
| `ChatOrderProposalPipelineTest.php` | Gate + duplicate-confirm coverage |
| `MetaPlatformIntegrationTest.php` | No-connection Messenger ignore reason |

---

## 6. ERP order-creation entry point

**Approved path used by AI chat:**

```text
ChatOrderProposalPipeline
  → CreateProposedOrderAction::handle
  → OrderService::createProposed
  → OrderProposalValidator::validate
  → OrderService::persistValidatedProposed / persistOrder
  → orders.status = proposed
```

Stock is **not** mutated. Status remains `proposed`.  
There is **no** `confirm()` / `confirmed_at` path in application code (Task 32 blocked).

---

## 7. Database changes

Migration `2026_11_27_000010_add_order_customer_detail_fields`:

- `orders.postal_code` nullable string
- `orders.customer_phone_secondary` nullable string

No fulfilment / delivery / COD / payment tables (Task 32).

---

## 8. Channel status

| Channel | Inbound text | AI reply | Outbound | OAuth UI | Live Meta verify |
| --- | --- | --- | --- | --- | --- |
| WhatsApp Cloud | Complete (code) | Complete | Complete | Complete when Meta env set | Deployment-only |
| Facebook Messenger | Complete when connection exists | Same sales pipeline | Page Send API | Stubbed | Deployment-only |
| Instagram Messaging | Complete when connection exists | Same sales pipeline | Page Send API | Stubbed | Deployment-only |

Media/transcription remains unsupported/pending on all channels.

---

## 9. Test commands and results

### Focused (executed)

```bash
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/phpunit/phpunit/phpunit --filter="ChatOrderProposalPipelineTest|MetaPageMessagingTest|MetaPlatformIntegrationTest::test_messenger"
```

**Result:** `OK (13 tests, 60 assertions)`

### Chatbot / order regression (executed)

```bash
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/phpunit/phpunit/phpunit --filter="ChatOrderProposalPipelineTest|MetaPageMessagingTest|MetaPlatformIntegrationTest|WhatsAppMessagingTest|WhatsAppInboundAiRecoveryTest|ConversationInboxHandoverTest|SalesContextAndAssistantTest|OrderProposalValidationTest|AiGatewayReliabilityTest|ChatMessageApiTest|ConversationManagerTest"
```

**Result:** `OK (78 tests, 412 assertions)`

### Full SQLite suite (executed)

```bash
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/phpunit/phpunit/phpunit
```

**Result:** `OK, but some tests were skipped! Tests: 458, Assertions: 2399, Skipped: 8`  
Skipped: PostgreSQL `@group postgres` without `RUN_POSTGRES_TESTS=1` (expected).

### Opt-in PostgreSQL (executed)

```powershell
$env:RUN_POSTGRES_TESTS='1'
php vendor/phpunit/phpunit/phpunit --filter "ChatbotControlCenterPostgresTest|ChatbotAnalyticsPostgresTest|BusinessKnowledgePostgresTest|WhatsAppInboundAiRecoveryPostgresTest|AiUsageBillingPostgresTest|ConversationHandoverPostgresTest|StockConcurrencyPostgresTest"
```

**Result:** `OK (8 tests, 81 assertions)`

### Frontend build (executed)

```bash
npm run build
```

**Result:** Vite build succeeded (`public/build/manifest.json` written).

No assertions were weakened. Live Meta/Gemini traffic was not executed.

---

## 10. Remaining blockers and deployment-only checks

### Business-rule blockers

1. **Task 32** — ERP confirmation / freeze / fulfilment issue / delivery / COD money workflows.
2. **LD-1** — customers and AI cannot confirm sales; staff confirmation remains future work.
3. **Tasks 37–38** — fuller handover product lock still open (foundation usable).
4. **Delivery fee allocation into order totals** — not invented; knowledge text is informational; line totals remain catalog-priced (LD-11 / unlocked money allocation).

### Deployment-only

- Live `GEMINI_API_KEY`
- Meta app credentials, webhook HTTPS URL, WhatsApp phone eligibility
- Messenger/Instagram: Meta product permissions + Page/IG asset binding (OAuth UI still stubbed; seed/connect credentials operationally)
- Queue workers (`queue:work`) for webhook + outbound jobs
- Manual checklist: `docs/chatbot/CHATBOT_MANUAL_E2E_CHECKLIST_V1.md`

---

## 11. Completeness statement

| Claim | Allowed? |
| --- | --- |
| Customer chat → validated **proposed** order | Yes — verified by automated tests |
| Customer confirmation → **ERP confirmed** order | **No** — Task 32 blocked; LD-1 forbids customer/AI confirm |
| Feature “complete” for sales lifecycle | **No** |

This pass completes the **approved** AI → proposed-order journey with channel adapters and regression evidence, without bypassing Task 32 or altering `SELLORA_BUSINESS_RULES_V1` v1.1.

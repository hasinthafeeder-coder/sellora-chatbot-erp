# Sellora Tenant FAQ Learning System — Completion Report V1

**Date:** 2026-11-28  
**Authority:** `SELLORA_BUSINESS_RULES_V1` (unchanged)  
**Task 32:** Remains **BLOCKED**  
**Live Meta / Gemini verification:** NOT RUN  
**Production readiness:** NOT CLAIMED for live providers

---

## 1. Architecture findings

- Existing chatbot pipeline (`WhatsAppInboundProcessor` → `ConversationManager` → `SalesAssistantService` / `SalesContextService`) reused; no second chatbot engine.
- Prior FAQ support was only static JSON on `business_knowledge.faqs` (knowledge form). Inadequate for pending review, approval lifecycle, dedupe, and usage — **extended** with dedicated tables rather than overloading JSON.
- No embedding infrastructure; matching is normalized exact + token Jaccard.
- Billing remains `outcome=success` only; FAQ-direct replies use `outcome=approved_faq` and are not AI-billable.

## 2. Files created / modified

### Created

- `database/migrations/2026_11_28_000011_create_business_faq_learning_tables.php`
- `app/Domain/Chatbot/Enums/BusinessFaqStatus.php`
- `app/Domain/Chatbot/Enums/PendingFaqQuestionStatus.php`
- `app/Domain/Chatbot/Models/BusinessFaq.php`
- `app/Domain/Chatbot/Models/BusinessFaqPendingQuestion.php`
- `app/Domain/Chatbot/Data/FaqMatchResult.php`
- `app/Domain/Chatbot/Services/FaqQuestionNormalizer.php`
- `app/Domain/Chatbot/Services/FaqMatchingService.php`
- `app/Domain/Chatbot/Services/FaqLearningService.php`
- `app/Policies/BusinessFaqPolicy.php`
- `app/Http/Controllers/Workspace/BusinessFaqController.php`
- `app/Http/Requests/Chatbot/StoreBusinessFaqRequest.php`
- `app/Http/Requests/Chatbot/UpdateBusinessFaqRequest.php`
- `app/Http/Requests/Chatbot/AnswerPendingFaqRequest.php`
- `resources/views/chatbot/faqs.blade.php`
- `tests/Feature/Chatbot/FaqLearningSystemTest.php`
- `docs/chatbot/SELLORA_TENANT_FAQ_LEARNING_SYSTEM_V1.md`
- `docs/chatbot/SELLORA_TENANT_FAQ_LEARNING_COMPLETION_REPORT_V1.md`

### Modified

- `app/Domain/Conversations/Services/ConversationManager.php` — FAQ match path, knowledge-gap capture, assistant reuse for `approved_faq`
- `app/Domain/Chatbot/Services/SalesAssistantService.php` — marker parse
- `app/Domain/Chatbot/Services/SalesContextService.php` — approved FAQs in prompt
- `app/Domain/Chatbot/Integrations/WhatsApp/WhatsAppInboundProcessor.php` — treat `approved_faq` as completed reply
- `app/Domain/Chatbot/Integrations/Meta/PageMessaging/MetaPageMessagingInboundProcessor.php` — same
- `resources/ai/prompts/sales/sales_agent_tenant_v1.md` — knowledge-gap marker instruction
- `routes/web.php` — FAQ routes
- `app/Providers/AppServiceProvider.php` — policy registration
- `config/sellora.php` — nav item
- `resources/views/chatbot/index.blade.php` — Control Center link

**Not changed:** `docs/SELLORA_BUSINESS_RULES_V1.md`; Task 32 workflows.

## 3. Migrations / schema

See `SELLORA_TENANT_FAQ_LEARNING_SYSTEM_V1.md` §2. Tables: `business_faqs`, `business_faq_pending_questions`.

## 4. Tenant UI workflow

Chatbot → FAQ learning: tabs **Questions to review**, **Saved FAQs**, **Dismissed**. Explicit Approve and activate / Save as draft. Conversation link when `conversation_id` present.

## 5. Capture and dedupe

Structured `[[SELLORA_KNOWLEDGE_GAP:yes|no]]` marker (stripped). Pending unique on `(business_id, pending_dedupe_key)`. Occurrence increment on repeats. Small talk excluded.

## 6. Matching / confidence

Exact normalized + Jaccard ≥ 0.72; ambiguity margin 0.08; only `active` FAQs; max 200 scanned.

## 7. Security

BusinessContext + `BusinessFaqPolicy`; cross-tenant 403; validation max lengths; no secrets in metadata.

## 8. Billing / analytics

FAQ-direct: not billable; `usage_count` incremented. AI success path unchanged.

## 9–12. Commands and results (executed)

| Suite | Command | Result |
| --- | --- | --- |
| Focused FAQ | `phpunit --filter FaqLearningSystemTest` | OK (12 tests, 66 assertions) |
| Regression | filter chatbot/inbox/billing/FAQ | OK (131 tests, 702 assertions) |
| Full SQLite | `phpunit` | OK (490 tests, 2610 assertions, 8 skipped) |
| PostgreSQL | `RUN_POSTGRES_TESTS=1 phpunit --group postgres` | OK (8 tests, 81 assertions) |
| Frontend build | — | NOT RUN (no Vite changes) |
| Live Meta/Gemini | — | NOT RUN |

## 13. Known limitations / unimplemented

- No semantic embeddings / paid retrieval provider.
- Marker-dependent gap detection (model must comply).
- Static knowledge-form FAQs still separate.
- Messenger/Instagram messaging still disabled.
- Task 32 blocked.
- Not live-provider verified.

## 14. Manual verification (owner + customer)

**Owner:** Review pending → approve answer → confirm Saved FAQs shows Active → deactivate and confirm chatbot stops using it.  
**Customer:** Ask approved question → receive approved text; ask unknown business question → fallback + pending appears once for owner.

### Status distinctions

| Signal | Meaning |
| --- | --- |
| Implemented | Code + migrations + UI + pipeline integration |
| Automated-tested | Suites above (executed) |
| Manually-tested | Not run in this pass |
| Live-provider-verified | Not claimed |

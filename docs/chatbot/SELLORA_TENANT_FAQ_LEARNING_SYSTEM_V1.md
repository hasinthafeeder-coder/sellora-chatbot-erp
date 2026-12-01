# Sellora Tenant FAQ Learning System V1

**Authority:** `SELLORA_BUSINESS_RULES_V1` (unchanged)  
**Task 32:** Remains **BLOCKED** — this feature does not implement confirmation, fulfilment, delivery, COD collection, or stock deduction.  
**Complements:** static `business_knowledge.faqs` JSON (knowledge form) — does not replace it.

---

## 1. Architecture and service integration

| Layer | Component | Role |
| --- | --- | --- |
| Capture / answer | `ConversationManager` | Before AI: high-confidence active FAQ match → direct reply. After AI success: knowledge-gap capture. |
| AI | `SalesAssistantService` | Strips `[[SELLORA_KNOWLEDGE_GAP:yes\|no]]` marker; sets `knowledge_gap` attribution. |
| Context | `SalesContextService` | Includes static knowledge FAQs + active approved FAQs in the prompt. |
| Learning | `FaqLearningService` | Pending capture, FAQ CRUD, approve/activate/archive, usage counters. |
| Match | `FaqMatchingService` + `FaqQuestionNormalizer` | Exact normalized + conservative token Jaccard. No embedding provider. |
| UI | `BusinessFaqController` + `chatbot/faqs` | Review / Saved / Dismissed tabs. |
| Auth | `BusinessFaqPolicy` + `BusinessContext` | Active membership; tenant ownership on every mutation. |

### Reply precedence (actual)

1. Safety / auth / handover / AI suppression (unchanged).
2. High-confidence **active** owner-approved FAQ match → direct customer-visible reply (`outcome=approved_faq`).
3. AI generation with authoritative catalog + business knowledge + static FAQs + active approved FAQs in prompt.
4. Existing AI failure / handover behaviour.
5. When the model marks a knowledge gap (`[[SELLORA_KNOWLEDGE_GAP:yes]]`) and the message is not small talk → pending review record (customer still receives the stripped AI fallback text; no second outbound message).

FAQ answers never mutate product prices, stock, or orders. Live catalog facts remain authoritative inside the AI prompt path. Owners should not approve FAQ text that contradicts catalog truth.

---

## 2. Database schema

### `business_faqs`

Tenant-owned FAQ answers with lifecycle `draft` | `active` | `archived`.

Key fields: `business_id`, `canonical_question`, `normalized_question_key`, `answer`, `alternative_phrasings` (JSON), `status`, `created_by_user_id`, `approved_by_user_id`, `approved_at`, `usage_count`, `last_used_at`, `revision`.

### `business_faq_pending_questions`

Unanswered customer questions awaiting review.

Key fields: `business_id`, nullable `conversation_id` / `source_message_id`, `original_question`, `normalized_question`, `normalized_question_key`, `pending_dedupe_key` (set only while `pending`), `status` (`pending` | `answered` | `dismissed`), occurrence timestamps/counts, review metadata, `linked_faq_id`, `capture_reason`.

Unique: `(business_id, pending_dedupe_key)` — prevents duplicate pending rows; key cleared on answer/dismiss so the same text can re-enter review later if needed.

Migration: `2026_11_28_000011_create_business_faq_learning_tables.php`  
Rollback: `php artisan migrate:rollback` (drops both tables; does not delete conversations/messages).

---

## 3. Owner workflow

1. Open **Chatbot → FAQ learning** (`/chatbot/faqs`).
2. **Questions to review:** open a pending question, enter the correct answer, **Approve and activate** or **Save as draft**.
3. **Saved FAQs:** search/filter, create manually, edit, activate, deactivate, archive.
4. **Dismissed:** view dismissed items (no FAQ created).

Editing an **active** FAQ demotes it to **draft** until explicitly re-approved — drafts are never sent to customers.

---

## 4. Answerability / capture rules

Capture when:

- AI reply includes `[[SELLORA_KNOWLEDGE_GAP:yes]]` (stripped before customer visibility), and
- Message is not classified as small talk / greeting, and
- Conversation allowed AI (not suppressed/handover).

Do **not** capture for:

- `[[SELLORA_KNOWLEDGE_GAP:no]]` or missing marker
- Greetings / small talk
- Human replies, internal notes, suppressed turns
- Failed AI attempts (no successful assistant persist)
- FAQ-direct replies

---

## 5. Deduplication

- Pending rows keyed by SHA-256 of normalized question within the business.
- Repeat occurrences increment `occurrence_count` and `last_seen_at`.
- Unique constraint + transaction/`lockForUpdate` handle webhook/job races.
- Idempotent inbound assistant reuse (`findAssistantReplyTo`) prevents duplicate AI + duplicate capture for the same customer message.

---

## 6. Matching strategy

| Method | Behaviour |
| --- | --- |
| `exact_normalized` | Case/whitespace/punctuation fold; hash equality on canonical or alternative phrasing. |
| `token_jaccard` | Token Jaccard ≥ **0.72**; near-ties within **0.08** → ambiguous (no match). |
| Bound | Max **200** active FAQs scanned per turn. |

**Limitations:** No semantic embeddings. Sinhala/Singlish paraphrases that share few tokens may not match. Keyword overlap is conservative by design.

---

## 7. Approval / edit / deactivate / archive

| Action | Customer-visible? |
| --- | --- |
| Draft create / save | No |
| Approve and activate | Yes (active only) |
| Edit active content | Demotes to draft → No until re-approve |
| Deactivate | Draft → No |
| Archive | No |

---

## 8. Security and privacy

- All list/read/write scoped by `business_id` from `BusinessContext` (not client business IDs).
- Policy + ownership asserts on every FAQ/pending route.
- Cross-tenant IDOR returns 403.
- No access tokens or provider credentials in FAQ metadata/logs.
- Pending rows store question text + optional conversation/message refs only (not full history).

---

## 9. Analytics and billing

| Event | Billing | FAQ usage |
| --- | --- | --- |
| AI success (`outcome=success`) | Billable `successful_ai_reply` (existing rules) | — |
| Approved FAQ reply (`outcome=approved_faq`) | **Not** billable (no AI processing) | `usage_count` / `last_used_at` |
| Failed / suppressed | Not billable | Not counted |

Idempotency for AI billing unchanged (`ai_reply:{message_id}`). FAQ path does not call `recordSuccessfulAiReply`.

---

## 10. Migration / rollback

```bash
php artisan migrate
# rollback last batch if needed:
php artisan migrate:rollback
```

SQLite and PostgreSQL supported for the project test matrix.

---

## 11. Test commands and results

Focused:

```bash
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit --filter "FaqLearningSystemTest"
```

**Result (executed):** `OK (12 tests, 66 assertions)`

Regression filter (chatbot/inbox/billing/knowledge):

```bash
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit --filter "FaqLearningSystemTest|AiUsageBillingTest|AiUsageBillingReconciliationTest|ChatbotControlCenterTest|MetaPlatformIntegrationTest|ChatbotAnalyticsTest|BusinessKnowledgeTest|WhatsAppMessagingTest|WhatsAppInboundAiRecoveryTest|AiGatewayReliabilityTest|ConversationInboxHandoverTest|SalesContextAndAssistantTest|ConversationManagerTest|WhatsAppManualConnectionTest"
```

**Result (executed):** `OK (131 tests, 702 assertions)`

Full SQLite suite:

```bash
php -d extension=pdo_sqlite -d extension=sqlite3 vendor/bin/phpunit
```

**Result (executed):** `OK, but some tests were skipped! Tests: 490, Assertions: 2610, Skipped: 8`

PostgreSQL (opt-in):

```powershell
$env:RUN_POSTGRES_TESTS='1'; php vendor/bin/phpunit --group postgres
```

**Result (executed):** `OK (8 tests, 81 assertions)`

Frontend build: **NOT RUN** (Blade/PHP only; no Vite asset changes required for this feature).

Live Meta / Gemini E2E: **NOT RUN**.

---

## 12. Manual QA checklist

1. As tenant member: open FAQ learning; confirm empty states.
2. Simulate/knowledge-gap a customer question → pending row appears once; repeat increments count.
3. Approve and activate → future exact question receives approved answer without inventing extras.
4. Draft / archived / deactivated FAQs never answer.
5. Edit active FAQ → becomes draft; chatbot stops using it until re-approve.
6. Tenant B cannot see Tenant A pending/FAQs.
7. Handover conversation: no pending capture; AI remains suppressed.
8. Confirm AI-billed reply still bills; FAQ-direct reply does not create a recorded AI usage unit.

---

## 13. Known limitations

- No embedding / multilingual paraphrase model.
- Knowledge-gap capture depends on the model emitting the marker correctly.
- Static `business_knowledge.faqs` remain separately editable (knowledge form); learning FAQs are the approval workflow path.
- Messenger/Instagram messaging still not enabled.
- Task 32 remains blocked.
- Live production Meta verification not claimed.

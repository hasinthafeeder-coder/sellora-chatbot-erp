# Chatbot architecture

## Goal

Prove that an AI sales chatbot can run useful multilingual sales conversations without inventing catalog facts and without writing unchecked data to the database.

## Status (current foundation)

Implemented:

- Chat REST API + Conversations Blade UI
- `ConversationManager` turn orchestration (AI gateway, billing on successful customer-visible replies)
- Tenant sales context (`SalesContextService` / business knowledge) + grounded catalog facts
- Versioned sales + extraction prompts
- WhatsApp Cloud API text path (OAuth, durable webhooks, outbound statuses)
- Inbox / `HumanHandoverService` foundation
- Task 36: `ChatOrderProposalPipeline` may create **`proposed`** orders only (never confirmed; no stock mutation)
- Automated tests with mocked Gemini / Meta HTTP

Still out of scope or blocked: Task 32 confirmation/fulfilment/delivery/COD; Messenger/Instagram messaging; WhatsApp media transcription.

## High-level components

| Component | Responsibility |
| --- | --- |
| `ConversationManager` | Orchestrates a conversation turn; soft Task 36 proposal attempt after success |
| `SalesAssistantService` / `AiGateway` | Customer-facing reply generation |
| `ChatOrderProposalPipeline` | Extraction → validate → `proposed` order only |
| `SalesContextService` / `ProductKnowledgeService` | Tenant-scoped grounded facts |
| `HumanHandoverService` | AI ↔ human inbox workflow |
| `PromptLoader` | Versioned Markdown prompts |
| `AIProviderInterface` / `GeminiProvider` | Gemini adapter |
| `Conversation` / `Message` | Persist chat history |

Intentionally unused stubs (not shipped features): `IntentDetector`, `ResponseGenerator`.

## Chat request flow

```text
POST /api/chat/conversations/{id}/messages
  → validate { message }
  → ConversationManager
      → persist customer Message
      → SalesAssistantService (gateway + sales prompt + tenant context)
      → persist assistant Message (+ billable usage when successful)
      → ChatOrderProposalPipeline (optional proposed order; soft-fail)
  → return assistant Message JSON
```

Supporting endpoints for the internal test UI:

- `POST /api/chat/conversations` — create a web conversation
- `GET /api/chat/conversations/{id}` — load conversation + messages

## AI authority limitations

Gemini receives only:

1. The sales / extraction prompt
2. Authoritative business/product knowledge from the database
3. Conversation history

The model must not invent products, prices, variants, stock, delivery fees/times, or discounts. It must not claim orders are confirmed, paid, or delivered. Valid structured extractions may become `proposed` orders only after application validation (Task 36).

## Non-goals (still)

- Task 32 confirmation / fulfilment / delivery / COD
- Payment capture
- Messenger / Instagram messaging
- Full external contact-center integrations

# Chatbot architecture

## Goal

Prove that an AI sales chatbot can run useful multilingual sales conversations without inventing catalog facts and without writing unchecked data to the database.

## Status (AI Sales Proof v0.1)

The first working Gemini chatbot is implemented:

- Chat REST API
- `ConversationManager` turn orchestration
- `ProductKnowledgeService` grounded catalog context
- Versioned sales prompt
- Conversations Blade UI (Alpine.js client calling `/api/chat/*`)
- Automated tests with a mocked Gemini provider

Order creation, social integrations, and ERP modules are still out of scope.

## High-level components

| Component | Responsibility |
| --- | --- |
| `ConversationManager` | Orchestrates a conversation turn |
| `ProductKnowledgeService` | Supplies grounded product/variant facts |
| `PromptLoader` | Loads versioned Markdown prompts |
| `AIProviderInterface` / `GeminiProvider` | Isolates Gemini Interactions API (`gemini-3.6-flash`) |
| `Conversation` / `Message` | Persist chat history |
| Chat controllers | Thin HTTP adapters |

Foundation stubs still exist for later phases (`IntentDetector`, `OrderExtractionService`, `HumanHandoverService`, etc.) and are intentionally unused in v0.1.

## Chat request flow

```text
POST /api/chat/conversations/{id}/messages
  → validate { message }
  → ConversationManager
      → persist customer Message
      → load prior Messages
      → ProductKnowledgeService.toPromptContext()
      → PromptLoader(sales/sales_agent_v1)
      → AIProviderInterface.generate(...)
      → persist assistant Message
  → return assistant Message JSON
```

Supporting endpoints for the internal test UI:

- `POST /api/chat/conversations` — create a web conversation
- `GET /api/chat/conversations/{id}` — load conversation + messages

## AI authority limitations

Gemini receives only:

1. The sales prompt
2. Authoritative product knowledge from the database
3. Conversation history

The model must not invent products, prices, variants, stock, delivery fees/times, discounts, or order creation. If facts are missing, it must say so.

## Non-goals for this chatbot phase

- ERP workflows
- Social network webhooks
- Payment capture
- Order creation / extraction
- Full agent console

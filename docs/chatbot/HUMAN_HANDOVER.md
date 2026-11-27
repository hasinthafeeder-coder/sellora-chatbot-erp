# Human handover

## Concept

Some conversations should leave the AI and move to a human agent.

Typical triggers:

- customer asks for a person
- customer is frustrated or angry
- request is outside basic sales support
- required facts cannot be verified from application data
- payment/delivery exceptions need staff judgment
- AI provider failure (deterministic backend flag)

## Implemented foundation

`HumanHandoverService` manages tenant-scoped transitions with `lockForUpdate`:

- Statuses: `ai_handling`, `needs_human`, `assigned`, `resolved`
- Reasons: customer requested, AI uncertain, complaint/sensitive, staff takeover, provider failure
- Assignment to an active business member
- Explicit resume to AI (never automatic on navigation/logout)
- Resolve / reopen
- `conversation_events` audit trail

`ConversationManager` suppresses automatic Gemini replies when status is not `ai_handling`.

Manual human replies are stored with `delivery=not_delivered_external` until a real messaging transport exists. Internal notes use `visibility=internal` and are never customer-visible.

## Inbox

- `/conversations` — filtered tenant inbox
- `/conversations/{id}` — agent workflow
- `/conversations/proof` — internal AI sales proof chat

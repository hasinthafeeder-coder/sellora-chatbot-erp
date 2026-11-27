# Conversation engine

## Implemented turn flow (v0.1)

`App\Domain\Conversations\Services\ConversationManager` coordinates each turn:

1. Persist inbound customer message (`role = customer`)
2. Load earlier conversation messages as Gemini history
3. Load grounded product knowledge via `ProductKnowledgeService`
4. Load `resources/ai/prompts/sales/sales_agent_v1.md` via `PromptLoader`
5. Call `AIProviderInterface::generate()` (bound to `GeminiProvider` / Interactions API)
6. Persist assistant message (`role = assistant`)
7. Return the assistant message to the HTTP layer

History is always loaded from Sellora's `messages` table. Gemini server-side interaction state is not used in this phase.

Controllers stay thin. They validate input, call `ConversationManager`, and map successes/failures to JSON.

## ProductKnowledgeService

`App\Domain\Products\Services\ProductKnowledgeService`:

- Reads active products and variants from PostgreSQL / the app database
- Marks the seeded catalog as **TEST DATA**
- Explicitly lists unavailable business facts (delivery fees/times, discounts, order creation)
- Formats an authoritative prompt context block for Gemini

## Prompt loading

Sales behavior comes from:

```text
resources/ai/prompts/sales/sales_agent_v1.md
```

Loaded through `PromptLoader`. The system prompt sent to Gemini is:

```text
sales_agent_v1.md
+ ProductKnowledgeService.toPromptContext()
```

## Persistence

| Model | Purpose |
| --- | --- |
| `Conversation` | Chat session (`channel=web` for the test UI) |
| `Message` | `customer` / `assistant` turns (+ metadata) |

On Gemini failure:

- The customer message remains stored
- Metadata records `ai_error`
- No assistant message is written
- The API returns HTTP 502

## Language support

The engine supports Sinhala, English, Tamil, and mixed-language conversations through the sales prompt. Language handling is not provider-specific.

## Grounding rule

If product, stock, price, or delivery data is not supplied by the application, the assistant must not invent it.

# AI provider architecture

## Contract

```text
AIProviderInterface
        ↓
 GeminiProvider  (only implementation in this phase)
        ↓
 Gemini Interactions API  (model from config)
```

Conversation services must type-hint `AIProviderInterface`, never `GeminiProvider`, except in the service-provider binding.

Gemini is the initial AI provider for the AI Sales Proof. Replacing the provider later should not require rewriting the chatbot domain/application layer.

## Configuration

All Gemini settings come from environment variables via `config/ai.php` (application code must use `config()`, not `env()`):

- `AI_PROVIDER`
- `GEMINI_API_KEY`
- `GEMINI_MODEL` (current default: `gemini-3.6-flash`)
- `GEMINI_BASE_URL` (Interactions endpoint base; provider calls `{base}/interactions`)
- `GEMINI_TEMPERATURE`
- `GEMINI_MAX_OUTPUT_TOKENS`
- `GEMINI_TIMEOUT`

## Interactions API (inside GeminiProvider only)

`GeminiProvider` calls Google's Gemini **Interactions API**:

- Endpoint: `POST {GEMINI_BASE_URL}/interactions`
- Auth header: `x-goog-api-key`
- System prompt → `system_instruction`
- History + current turn → `input` steps (`user_input` / `model_output`)
- `store: false` so Sellora keeps conversation history application-controlled

Gemini-specific HTTP details stay inside `GeminiProvider`. The rest of Sellora must not depend on Interactions request/response shapes.

## Conversation source of truth

The application database (`conversations` / `messages`) remains the source of truth for chat history. Gemini interaction IDs are not persisted in this phase.

## Security

Never place API credentials in:

- source code
- Frontend / Vite client environment variables
- git commits
- documentation examples with real keys
- the database

## Runtime usage (v0.1)

`ConversationManager` type-hints `AIProviderInterface` and passes:

- system prompt = sales prompt + authoritative product knowledge
- user message = current customer text
- `options.history` = prior turns mapped to Gemini `user` / `model` roles

`GeminiProvider` is the only concrete adapter. Failures surface as exceptions; the chat API maps them to HTTP 502 without inventing an assistant reply.

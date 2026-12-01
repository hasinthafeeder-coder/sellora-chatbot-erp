# AI provider architecture

## Contract

```text
SalesAssistantService
        ↓
 AiGatewayInterface / AiGateway   (timeouts, bounded retries, telemetry)
        ↓
 AIProviderInterface
        ↓
 GeminiProvider  (only implementation in this phase)
        ↓
 Gemini Interactions API  (model from config)
```

Chatbot services should prefer `AiGatewayInterface` for completions. Provider adapters implement `AIProviderInterface` (`complete()` → structured response; `generate()` → text convenience). Never type-hint `GeminiProvider` outside the service-provider binding.

Gemini is the initial AI provider for the AI Sales Proof. Replacing the provider later should not require rewriting the chatbot domain/application layer.

Gateway failures are normalized (`timeout`, `rate_limited`, `provider_error`, `invalid_response`, `authentication`, `configuration`, `connection_error`) and never become empty successful replies. Provider token usage is recorded only when the provider supplies it (`provider_reported`); otherwise `unavailable`. Token usage is operational telemetry — not the tenant `successful_ai_reply` billing unit.

`AiRequestTelemetry` writes structured logs **and** one durable `ai_request_events` row per finalized `AiGateway::generate()` call (best-effort; never breaks the reply path). Analytics aggregate from that table — never by parsing log files on page load.

## Configuration

All Gemini settings come from environment variables via `config/ai.php` (application code must use `config()`, not `env()`):

- `AI_PROVIDER`
- `GEMINI_API_KEY`
- `GEMINI_MODEL` (current default: `gemini-3.6-flash`)
- `GEMINI_BASE_URL` (Interactions endpoint base; provider calls `{base}/interactions`)
- `GEMINI_TEMPERATURE`
- `GEMINI_MAX_OUTPUT_TOKENS`
- `GEMINI_TIMEOUT` (default 24s; kept below typical PHP `max_execution_time` so HTTP timeouts are catchable)
- `GEMINI_CONNECT_TIMEOUT` (default 5s)
- `GEMINI_EXTRACTION_TIMEOUT` (default 8s; post-reply order extraction only)
- `AI_GATEWAY_MAX_RETRIES` (bounded extra attempts; auth/validation never retried; default 1)
- `AI_GATEWAY_RETRY_BACKOFF_MS` / `AI_GATEWAY_MAX_BACKOFF_MS`
- `AI_GATEWAY_MAX_RETRY_AFTER_SECONDS` (default 5; capped sleep for 429 Retry-After)
- `AI_GATEWAY_TOTAL_BUDGET_MS` (wall-clock budget across attempts for one `generate()` call)
- `AI_GATEWAY_SLEEP_ENABLED` (disable in tests)

Provider HTTP timeouts are also capped against remaining PHP execution time. Post-reply order extraction uses a shorter timeout, disables gateway retries, and is skipped when insufficient request time remains so a successful assistant reply is never turned into a PHP FatalError.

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

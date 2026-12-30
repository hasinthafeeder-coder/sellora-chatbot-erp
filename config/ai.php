<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default AI Provider
    |--------------------------------------------------------------------------
    |
    | The conversation layer depends on AIProviderInterface / AiGatewayInterface.
    | Only Gemini is implemented for the AI Sales Proof phase. Do not put API
    | keys in code.
    |
    */

    'default' => env('AI_PROVIDER', 'gemini'),

    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        // Interactions API model id (configured via GEMINI_MODEL; do not hard-code in callers).
        'model' => env('GEMINI_MODEL', 'gemini-3.6-flash'),
        // Base URL for Gemini Interactions API (POST {base_url}/interactions).
        'base_url' => env('GEMINI_BASE_URL', 'https://generativelanguage.googleapis.com/v1beta'),
        'temperature' => (float) env('GEMINI_TEMPERATURE', 0.2),
        'max_output_tokens' => (int) env('GEMINI_MAX_OUTPUT_TOKENS', 2048),
        // Overall HTTP request timeout (seconds). Keep below typical PHP max_execution_time
        // so Guzzle can throw a catchable timeout instead of a FatalError.
        // Local proof chat often sees 15–23s Gemini latency; 24s leaves a buffer under 30s PHP.
        'timeout' => max(1, (int) env('GEMINI_TIMEOUT', 24)),
        // TCP connect timeout (seconds); capped sensibly relative to overall timeout.
        'connect_timeout' => max(1, (int) env('GEMINI_CONNECT_TIMEOUT', 5)),
        // Shorter timeout for post-reply order extraction (best-effort; must not risk the reply).
        'extraction_timeout' => max(1, (int) env('GEMINI_EXTRACTION_TIMEOUT', 8)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Shared AI Gateway reliability
    |--------------------------------------------------------------------------
    |
    | Bounded retries apply only to retryable provider failures (rate limits,
    | transient 5xx, timeouts, connection errors). Auth/config/validation
    | failures are never retried. Sleep can be disabled in tests.
    | total_budget_ms caps wall time across attempts so nested retries cannot
    | consume an entire PHP request.
    |
    */

    'gateway' => [
        // Extra attempts after the first try (0–5). Total attempts = max_retries + 1.
        'max_retries' => max(0, min(5, (int) env('AI_GATEWAY_MAX_RETRIES', 1))),
        'retry_backoff_ms' => max(0, (int) env('AI_GATEWAY_RETRY_BACKOFF_MS', 200)),
        'max_backoff_ms' => max(0, (int) env('AI_GATEWAY_MAX_BACKOFF_MS', 2000)),
        'max_retry_after_seconds' => max(0, (int) env('AI_GATEWAY_MAX_RETRY_AFTER_SECONDS', 5)),
        // Hard wall-clock budget for one gateway.generate() call (all attempts + sleeps).
        'total_budget_ms' => max(1000, (int) env('AI_GATEWAY_TOTAL_BUDGET_MS', 25000)),
        'sleep_enabled' => filter_var(env('AI_GATEWAY_SLEEP_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    |--------------------------------------------------------------------------
    | Chat API rate limit
    |--------------------------------------------------------------------------
    |
    | Authenticated Chat/AI endpoints are limited per user per minute.
    | Conservative default suitable for Gemini-backed message turns.
    |
    */

    'chat_rate_limit_per_minute' => (int) env('AI_CHAT_RATE_LIMIT_PER_MINUTE', 20),

    /*
    |--------------------------------------------------------------------------
    | Vision / transcription
    |--------------------------------------------------------------------------
    |
    | Vision uses the configured AI provider when enabled. Transcription drivers:
    | "unavailable" (default; staff handle voice notes), "gemini", or "mock" (tests).
    |
    */
    'vision_enabled' => filter_var(env('AI_VISION_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    'transcription_driver' => env('AI_TRANSCRIPTION_DRIVER', 'unavailable'),

    /*
    |--------------------------------------------------------------------------
    | Model benchmark (sellora:ai-benchmark)
    |--------------------------------------------------------------------------
    |
    | Models are compared with the live prompts. Prices are in config/ai_pricing.php.
    | Voice notes and photos stay in private storage because they may be personal.
    |
    */
    'benchmark' => [
        'models' => array_values(array_filter(array_map('trim', explode(',', (string) env(
            'AI_BENCHMARK_MODELS',
            'gemini-2.5-flash-lite,gemini-3.1-flash-lite,gemini-3.5-flash-lite',
        ))))),
        'cases_path' => resource_path('ai/benchmark/cases.json'),
        'media_path' => storage_path('app/private/ai-benchmark-media'),
        'output_path' => storage_path('app/private/ai-benchmarks'),
    ],

];

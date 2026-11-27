<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default AI Provider
    |--------------------------------------------------------------------------
    |
    | The conversation layer depends on AIProviderInterface. Only Gemini is
    | implemented for the AI Sales Proof phase. Do not put API keys in code.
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
        'timeout' => (int) env('GEMINI_TIMEOUT', 30),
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

];

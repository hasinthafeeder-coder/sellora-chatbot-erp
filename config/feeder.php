<?php

/**
 * Feeder Integration API client (Sellora → Feeder).
 *
 * Credentials are server-side only. The raw client secret is used for both
 * Authorization: Bearer and HMAC-SHA256 signing (verified Feeder protocol).
 * Never expose or log FEEDER_INTEGRATION_CLIENT_SECRET.
 */

return [

    /*
    | Absolute base URL of the Feeder app that hosts /api/integration/v1
    | (no trailing slash). Example: http://127.0.0.1:8001
    */
    'base_url' => rtrim((string) env('FEEDER_INTEGRATION_BASE_URL', ''), '/'),

    'client_id' => (string) env('FEEDER_INTEGRATION_CLIENT_ID', ''),

    'client_secret' => (string) env('FEEDER_INTEGRATION_CLIENT_SECRET', ''),

    'http_timeout' => max(1, (int) env('FEEDER_INTEGRATION_HTTP_TIMEOUT', 20)),

    /*
    | Optional expected FEEDER_INTEGRATION_ENV namespace. When set, Sellora
    | rejects grants whose environment_namespace does not match.
    */
    'expected_environment' => (string) env('FEEDER_INTEGRATION_EXPECTED_ENV', ''),

    /*
    | Short-lived Feeder catalog page cache (seconds). Keys always include
    | business_id + connection_id. Set 0 to disable caching. Cached pages are
    | flushed on revoke/disconnect and are never treated as fresher than TTL.
    */
    'catalog_cache_ttl_seconds' => max(0, (int) env('FEEDER_CATALOG_CACHE_TTL_SECONDS', 60)),

    /*
    | Inbound delivery-outcome webhook (Feeder → Sellora), contract in
    | docs/SELLORA_STAGE_4_DELIVERY_OUTCOMES_SPEC_V1.md §5.4. Disabled by
    | default. Signed with the same canonical HMAC scheme as outbound calls.
    | Production requires a dedicated FEEDER_WEBHOOK_SECRET (different from the
    | client secret); other environments fall back to the client secret.
    | Contract V1.1: docs/SELLORA_STAGE_4_2_DELIVERY_LIFECYCLE_V1.md.
    */
    'webhook_enabled' => (bool) env('FEEDER_WEBHOOK_ENABLED', false),

    'webhook_secret' => (string) env('FEEDER_WEBHOOK_SECRET', ''),

    'webhook_timestamp_tolerance_seconds' => max(30, (int) env('FEEDER_WEBHOOK_TIMESTAMP_TOLERANCE_SECONDS', 300)),

    'webhook_rate_limit_per_minute' => max(1, (int) env('FEEDER_WEBHOOK_RATE_LIMIT_PER_MINUTE', 120)),

];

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

];

<?php

/**
 * Official Meta / WhatsApp Cloud API configuration.
 *
 * App secrets never leave the server. oauth_ready is derived at runtime when
 * required credentials and redirect URL are present.
 */

return [

    'graph_version' => env('META_GRAPH_VERSION', 'v21.0'),

    'app_id' => env('META_APP_ID'),

    'app_secret' => env('META_APP_SECRET'),

    'webhook_verify_token' => env('META_WEBHOOK_VERIFY_TOKEN'),

    /*
    | Per-client-IP cap on /integrations/meta/webhook. Meta delivers from a shared
    | pool of IPs and retries on 429, so keep this well above peak traffic. Keyed by
    | client IP — behind a proxy/CDN, TrustProxies must be configured.
    */
    'webhook_rate_limit_per_minute' => (int) env('META_WEBHOOK_RATE_LIMIT_PER_MINUTE', 600),

    /*
    | Per-client-IP cap on deauthorize, data-deletion, and public status pages.
    */
    'callback_rate_limit_per_minute' => (int) env('META_CALLBACK_RATE_LIMIT_PER_MINUTE', 60),

    /*
    | Absolute HTTPS callback used for Facebook Login / OAuth code exchange.
    | Must match an allowed redirect URI in the Meta App Dashboard.
    */
    'oauth_redirect_uri' => env('META_OAUTH_REDIRECT_URI'),

    'oauth_state_ttl_seconds' => (int) env('META_OAUTH_STATE_TTL_SECONDS', 600),

    /*
    | Master switch for live Meta OAuth redirects and Graph token exchange.
    | Default false — credentials alone do not enable OAuth in local/dev.
    | Manual WhatsApp connect (tenant-pasted token verification) is separate.
    */
    'oauth_live_enabled' => filter_var(env('META_OAUTH_LIVE_ENABLED', false), FILTER_VALIDATE_BOOL),

    /*
    | Per-platform OAuth enablement (still requires oauth_live_enabled + app credentials).
    */
    'messenger_oauth_enabled' => filter_var(env('META_MESSENGER_OAUTH_ENABLED', false), FILTER_VALIDATE_BOOL),
    'instagram_oauth_enabled' => filter_var(env('META_INSTAGRAM_OAUTH_ENABLED', false), FILTER_VALIDATE_BOOL),

    'http_timeout' => (int) env('META_HTTP_TIMEOUT', 20),

    'allowed_oauth_hosts' => [
        'www.facebook.com',
        'facebook.com',
        'graph.facebook.com',
    ],

    'whatsapp' => [
        /*
        | Least-privilege messaging scopes for Cloud API management + messaging.
        | Do not add marketing or unrelated Page scopes here.
        */
        'scopes' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'META_WHATSAPP_SCOPES',
                'whatsapp_business_management,whatsapp_business_messaging,business_management'
            ))
        ))),

        /*
        | WhatsApp Embedded Signup v4 (Tech Provider). Off until the Meta app
        | has a Facebook Login for Business configuration id. The JS SDK also
        | needs the page domain listed in the Meta app's allowed domains.
        */
        'embedded_signup_enabled' => filter_var(env('META_WHATSAPP_EMBEDDED_SIGNUP_ENABLED', false), FILTER_VALIDATE_BOOL),
        'embedded_signup_config_id' => env('META_WHATSAPP_EMBEDDED_SIGNUP_CONFIG_ID'),

        /*
        | Customer service window for free-form (service) messages.
        | Official default: 24 hours from the customer's last inbound message/call.
        | @see https://developers.facebook.com/docs/whatsapp/cloud-api/guides/send-messages
        */
        'customer_service_window_hours' => (int) env('META_WHATSAPP_SERVICE_WINDOW_HOURS', 24),

        /*
        | Optional pre-approved template used ONLY when the service window is closed.
        | Leave empty to block free-form sends outside the window (action_required).
        | Never invent template names.
        */
        'fallback_template_name' => env('META_WHATSAPP_FALLBACK_TEMPLATE_NAME'),
        'fallback_template_language' => env('META_WHATSAPP_FALLBACK_TEMPLATE_LANGUAGE', 'en'),

        /*
        | Bounded queue retries for ProcessPlatformWebhookEvent when inbound AI
        | fails transiently after the customer message is already persisted.
        | Permanent auth/config failures do not use the full retry budget.
        */
        'inbound_ai_job_max_tries' => max(1, min(10, (int) env('META_WHATSAPP_INBOUND_AI_JOB_MAX_TRIES', 5))),
        'inbound_ai_job_backoff_seconds' => array_values(array_filter(array_map(
            static fn ($v) => max(0, (int) trim((string) $v)),
            explode(',', (string) env('META_WHATSAPP_INBOUND_AI_JOB_BACKOFF', '5,15,30,60'))
        ), static fn (int $v) => $v > 0)),
    ],

    'messenger' => [
        'scopes' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('META_MESSENGER_SCOPES', 'pages_messaging,pages_show_list,pages_manage_metadata'))
        ))),
    ],

    'instagram' => [
        'scopes' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'META_INSTAGRAM_SCOPES',
                'instagram_basic,instagram_manage_messages,pages_show_list,pages_messaging,pages_manage_metadata'
            ))
        ))),
    ],

    /*
    | Instant Form lead ingest. Extra OAuth scopes stay off until the Meta app
    | has App Review for leads_retrieval. Lead webhooks are still stored when
    | Meta delivers them. Retrieval uses the Page token and META_GRAPH_VERSION.
    */
    'lead_ads' => [
        'oauth_scopes_enabled' => filter_var(env('META_LEAD_ADS_OAUTH_SCOPES_ENABLED', false), FILTER_VALIDATE_BOOL),
        'scopes' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'META_LEAD_ADS_SCOPES',
                'leads_retrieval,pages_read_engagement,pages_manage_ads,ads_management'
            ))
        ))),
    ],

    /*
    | Shared Messenger / Instagram Page Messaging Send API window.
    | Free-form RESPONSE sends require an open standard messaging window.
    */
    'page_messaging' => [
        'customer_service_window_hours' => (int) env('META_PAGE_MESSAGING_SERVICE_WINDOW_HOURS', 24),
    ],

    /*
    | Conversions API for Business Messaging (delivered-order Purchase events).
    | `enabled` is the platform kill switch: while false, events are recorded for
    | opted-in businesses but held as `blocked` and nothing is sent to Meta.
    | Meta does not deduplicate business-messaging events, so an ambiguous send
    | (timeout after the request left, crashed worker) is never auto-retried.
    */
    'capi' => [
        'enabled' => filter_var(env('META_CAPI_ENABLED', false), FILTER_VALIDATE_BOOL),
        'max_attempts' => max(1, min(10, (int) env('META_CAPI_MAX_ATTEMPTS', 5))),
        'backoff_seconds' => array_values(array_filter(array_map(
            static fn ($v) => max(0, (int) trim((string) $v)),
            explode(',', (string) env('META_CAPI_BACKOFF', '60,300,900,3600'))
        ), static fn (int $v) => $v > 0)),
        'lease_seconds' => max(30, (int) env('META_CAPI_LEASE_SECONDS', 300)),
        'max_event_age_hours' => max(1, min(168, (int) env('META_CAPI_MAX_EVENT_AGE_HOURS', 168))),
        'http_timeout' => max(1, (int) env('META_CAPI_HTTP_TIMEOUT', 15)),
        'connect_timeout' => max(1, (int) env('META_CAPI_CONNECT_TIMEOUT', 5)),
        'test_event_code' => env('META_CAPI_TEST_EVENT_CODE'),
    ],

];

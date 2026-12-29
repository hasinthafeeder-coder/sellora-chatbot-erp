<?php

/**
 * PayHere Recurring API configuration (Sri Lanka card subscriptions).
 *
 * Contract reference (read before changing): PayHere Recurring API, Checkout API
 * and Subscription Manager API documentation at support.payhere.lk.
 *
 * Safety defaults:
 * - Disabled and sandbox unless explicitly configured otherwise.
 * - Live mode requires PAYHERE_SANDBOX=false spelled out; any unparseable value
 *   stays in sandbox. There is no silent fallback to live.
 * - The merchant secret and app secret are server-side only. They are never
 *   rendered, logged, or sent to frontend JavaScript.
 *
 * "enabled" gates starting NEW recurring authorizations. Verified notifications
 * for existing agreements are still processed while a merchant secret is
 * configured, so renewals and cancellations are not lost when sign-ups pause.
 */
$sandbox = filter_var(env('PAYHERE_SANDBOX', true), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

return [

    'enabled' => filter_var(env('PAYHERE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'sandbox' => $sandbox !== false,

    'merchant_id' => env('PAYHERE_MERCHANT_ID'),

    'merchant_secret' => env('PAYHERE_MERCHANT_SECRET'),

    /*
    | Absolute public HTTPS URL of the notify endpoint. Defaults to the named
    | route on APP_URL when empty. PayHere cannot reach localhost.
    */
    'notify_url' => env('PAYHERE_NOTIFY_URL'),

    'currency' => strtoupper((string) env('PAYHERE_CURRENCY', 'LKR')),

    /*
    | Recurring schedule. Sellora's subscription term is one calendar month.
    | Values must follow PayHere's documented "<number> <Week|Month|Year>" format.
    */
    'recurrence' => '1 Month',

    'duration' => 'Forever',

    'country' => env('PAYHERE_DEFAULT_COUNTRY', 'Sri Lanka'),

    /*
    | Pending authorizations older than this are treated as abandoned so the
    | billing owner can start again. A late verified success is still honoured.
    */
    'pending_authorization_ttl_minutes' => (int) env('PAYHERE_PENDING_TTL_MINUTES', 60),

    /*
    | Subscription Manager API. Requires an API key with the "Automated
    | Charging API" permission. Renewals are applied automatically ONLY when
    | this API confirms the exact payment; without it every renewal is held
    | for admin reconciliation. Also used to cancel and retry subscriptions.
    | Live use requires PayHere to whitelist the server IP.
    */
    'api' => [
        'app_id' => env('PAYHERE_APP_ID'),
        'app_secret' => env('PAYHERE_APP_SECRET'),
        'timeout_seconds' => (int) env('PAYHERE_API_TIMEOUT_SECONDS', 15),
    ],

    /*
    | A renewal that succeeds within this many days after the paid period ended
    | (PayHere retries failed installments daily) continues from the previous
    | period end, keeping periods aligned with PayHere's billing schedule.
    */
    'renewal_anchor_grace_days' => (int) env('PAYHERE_RENEWAL_ANCHOR_GRACE_DAYS', 7),

    /*
    | Per-IP limit on the notify endpoint. Requires correct TrustProxies setup
    | behind a load balancer/CDN, otherwise the proxy IP is rate limited.
    */
    'notify_rate_limit_per_minute' => (int) env('PAYHERE_NOTIFY_RATE_LIMIT_PER_MINUTE', 120),

    'endpoints' => [
        'sandbox' => [
            'checkout' => 'https://sandbox.payhere.lk/pay/checkout',
            'api_base' => 'https://sandbox.payhere.lk/merchant/v1',
        ],
        'live' => [
            'checkout' => 'https://www.payhere.lk/pay/checkout',
            'api_base' => 'https://www.payhere.lk/merchant/v1',
        ],
    ],
];

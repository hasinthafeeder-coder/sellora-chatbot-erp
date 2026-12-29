<?php

/**
 * Stripe Checkout configuration for BizBot SaaS billing.
 *
 * Prices and credit packs are server-authoritative. Never trust client-supplied
 * amounts, Price IDs, or credit quantities. Pack commercial terms must be set
 * explicitly — empty packs means top-up checkout stays disabled.
 *
 * Currency note: commercial baseline amounts are LKR. Stripe settlement currency
 * must match Prices created in the connected Stripe account. Confirm LKR (or
 * your settlement currency) is enabled for the merchant account before going live.
 */

$creditPacks = [];

foreach ([1, 2, 3, 4, 5] as $index) {
    $code = env("STRIPE_CREDIT_PACK_{$index}_CODE");
    $priceId = env("STRIPE_CREDIT_PACK_{$index}_PRICE_ID");
    $creditAmount = env("STRIPE_CREDIT_PACK_{$index}_CREDIT_AMOUNT");
    $displayAmount = env("STRIPE_CREDIT_PACK_{$index}_DISPLAY_AMOUNT");
    $label = env("STRIPE_CREDIT_PACK_{$index}_LABEL");

    if (! is_string($code) || trim($code) === '') {
        continue;
    }

    if (! is_string($priceId) || trim($priceId) === '') {
        continue;
    }

    if (! is_string($creditAmount) || trim($creditAmount) === '') {
        continue;
    }

    $creditPacks[trim($code)] = [
        'code' => trim($code),
        'label' => is_string($label) && trim($label) !== '' ? trim($label) : trim($code),
        'stripe_price_id' => trim($priceId),
        'credit_amount' => trim($creditAmount),
        'display_amount' => is_string($displayAmount) && trim($displayAmount) !== ''
            ? trim($displayAmount)
            : trim($creditAmount),
        'currency' => strtoupper((string) env("STRIPE_CREDIT_PACK_{$index}_CURRENCY", env('STRIPE_CURRENCY', 'LKR'))),
        'enabled' => filter_var(env("STRIPE_CREDIT_PACK_{$index}_ENABLED", true), FILTER_VALIDATE_BOOLEAN),
    ];
}

return [

    'enabled' => (bool) env('STRIPE_ENABLED', false),

    'secret' => env('STRIPE_SECRET'),

    'publishable_key' => env('STRIPE_PUBLISHABLE_KEY'),

    'webhook_secret' => env('STRIPE_WEBHOOK_SECRET'),

    /*
    | A "received" webhook claim older than this is treated as an interrupted
    | attempt and may be reclaimed by a Stripe redelivery.
    */
    'webhook_stale_claim_seconds' => (int) env('STRIPE_WEBHOOK_STALE_CLAIM_SECONDS', 600),

    'api_version' => env('STRIPE_API_VERSION', '2024-11-20.acacia'),

    /*
    | Display / expected commercial currency for BizBot billing UI.
    | Must align with configured Stripe Prices for the merchant account.
    */
    'currency' => strtoupper((string) env('STRIPE_CURRENCY', 'LKR')),

    'subscription' => [
        'enabled' => (bool) env('STRIPE_SUBSCRIPTION_ENABLED', false),
        /*
        | Legacy overrides only. The authoritative amount / plan code are
        | sellora.billing.subscription_price_lkr / subscription_plan_code. When
        | these are set they must match, otherwise subscriptions are refused.
        */
        'plan_code' => env('STRIPE_SUBSCRIPTION_PLAN_CODE'),
        'stripe_price_id' => env('STRIPE_SUBSCRIPTION_PRICE_ID'),
        'display_amount' => env('STRIPE_SUBSCRIPTION_DISPLAY_AMOUNT'),
        'interval_label' => env('STRIPE_SUBSCRIPTION_INTERVAL_LABEL', 'month'),
        'product_name' => env('STRIPE_SUBSCRIPTION_PRODUCT_NAME', 'BizBot Standard'),
        'welcome_credits' => env('SELLORA_WELCOME_CREDIT_AMOUNT', '2000.00'),
    ],

    'credit_packs' => $creditPacks,

    'checkout' => [
        'success_path' => env('STRIPE_CHECKOUT_SUCCESS_PATH', '/billing/checkout/success'),
        'cancel_path' => env('STRIPE_CHECKOUT_CANCEL_PATH', '/billing/checkout/cancel'),
        'subscription_success_path' => env('STRIPE_SUBSCRIPTION_SUCCESS_PATH', '/billing/checkout/success'),
        'subscription_cancel_path' => env('STRIPE_SUBSCRIPTION_CANCEL_PATH', '/billing/checkout/cancel'),
    ],

    /*
    | Refund / dispute handling for prepaid credits (proposed policy until legal
    | approval). Disputed or refunded purchases are marked; credits are restricted
    | rather than silently deleted from history.
    */
    'refunds' => [
        'restrict_credits_on_dispute' => (bool) env('STRIPE_RESTRICT_CREDITS_ON_DISPUTE', true),
        'restrict_credits_on_refund' => (bool) env('STRIPE_RESTRICT_CREDITS_ON_REFUND', true),
    ],
];

<?php

/**
 * Sellora workspace presentation configuration.
 *
 * Navigation structure follows SELLORA_UI_UX_ARCHITECTURE_V1.
 * Items are hidden by module and by role (App\Support\Workspace\Navigation) — backend remains authoritative.
 */

return [

    'navigation' => [
        [
            'id' => 'overview',
            'label' => 'Overview',
            'items' => [
                [
                    'id' => 'dashboard',
                    'label' => 'Dashboard',
                    'href' => '/dashboard',
                    'route' => 'dashboard',
                    'icon' => 'layout-dashboard',
                ],
            ],
        ],
        [
            'id' => 'commerce',
            'label' => 'Commerce',
            'items' => [
                [
                    'id' => 'sales',
                    'label' => 'Sales',
                    'href' => '/sales',
                    'route' => 'sales',
                    'icon' => 'shopping-bag',
                ],
                [
                    'id' => 'orders',
                    'label' => 'Orders',
                    'href' => '/orders',
                    'route' => 'orders.index',
                    'icon' => 'clipboard-list',
                ],
                [
                    'id' => 'customers',
                    'label' => 'Customers',
                    'href' => '/customers',
                    'route' => 'customers.index',
                    'icon' => 'users',
                ],
            ],
        ],
        [
            'id' => 'catalog',
            'label' => 'Catalog',
            'items' => [
                [
                    'id' => 'products',
                    'label' => 'Products',
                    'href' => '/products',
                    'route' => 'products.index',
                    'icon' => 'package',
                ],
                [
                    'id' => 'categories',
                    'label' => 'Categories',
                    'href' => '/categories',
                    'route' => 'categories.index',
                    'icon' => 'folder-tree',
                ],
            ],
        ],
        [
            'id' => 'operations',
            'label' => 'Operations',
            'items' => [
                [
                    'id' => 'inventory',
                    'label' => 'Inventory',
                    'href' => '/inventory',
                    'route' => 'inventory.index',
                    'icon' => 'boxes',
                ],
                [
                    'id' => 'purchases',
                    'label' => 'Purchases',
                    'href' => '/purchases',
                    'route' => 'purchases.index',
                    'icon' => 'shopping-cart',
                ],
                [
                    'id' => 'suppliers',
                    'label' => 'Suppliers',
                    'href' => '/suppliers',
                    'route' => 'suppliers.index',
                    'icon' => 'truck',
                ],
            ],
        ],
        [
            'id' => 'finance',
            'label' => 'Finance',
            'items' => [
                [
                    'id' => 'expenses',
                    'label' => 'Expenses',
                    'href' => '/expenses',
                    'route' => 'expenses.index',
                    'icon' => 'wallet',
                ],
                [
                    'id' => 'reports',
                    'label' => 'Reports',
                    'href' => '/reports',
                    'route' => 'reports',
                    'icon' => 'bar-chart-3',
                ],
            ],
        ],
        [
            'id' => 'communication',
            'label' => 'Communication',
            'items' => [
                [
                    'id' => 'chatbot',
                    'label' => 'Chatbot',
                    'href' => '/chatbot',
                    'route' => 'chatbot.index',
                    'icon' => 'sparkles',
                ],
                [
                    'id' => 'chatbot-faqs',
                    'label' => 'FAQ learning',
                    'href' => '/chatbot/faqs',
                    'route' => 'chatbot.faqs.index',
                    'icon' => 'message-square',
                ],
                [
                    'id' => 'chatbot-analytics',
                    'label' => 'Chatbot analytics',
                    'href' => '/chatbot/analytics',
                    'route' => 'chatbot.analytics',
                    'icon' => 'bar-chart-3',
                ],
                [
                    'id' => 'follow-ups',
                    'label' => 'Follow-ups',
                    'href' => '/chatbot/follow-ups',
                    'route' => 'follow-ups.settings',
                    'icon' => 'message-square',
                ],
                [
                    'id' => 'conversations',
                    'label' => 'Conversations',
                    'href' => '/conversations',
                    'route' => 'conversations',
                    'icon' => 'message-square',
                ],
            ],
        ],
        [
            'id' => 'administration',
            'label' => 'Administration',
            'items' => [
                [
                    'id' => 'settings',
                    'label' => 'Settings',
                    'href' => '/settings',
                    'route' => 'settings',
                    'icon' => 'settings',
                ],
                [
                    'id' => 'team',
                    'label' => 'Team',
                    'href' => '/team',
                    'route' => 'team.index',
                    'icon' => 'users',
                ],
                [
                    'id' => 'delivery-fees',
                    'label' => 'Delivery fees',
                    'href' => '/delivery-fees',
                    'route' => 'delivery-fees.index',
                    'icon' => 'truck',
                ],
                [
                    'id' => 'feeder-integration',
                    'label' => 'Feeder connection',
                    'href' => '/integrations/feeder',
                    'route' => 'integrations.feeder.show',
                    'icon' => 'link',
                ],
                [
                    'id' => 'commerce-sync',
                    'label' => 'Commerce sync',
                    'href' => '/integrations/commerce',
                    'route' => 'integrations.commerce.index',
                    'icon' => 'link',
                ],
                [
                    'id' => 'meta-ads',
                    'label' => 'Meta Ads',
                    'href' => '/integrations/meta-ads',
                    'route' => 'integrations.meta-ads.show',
                    'icon' => 'bar-chart-3',
                ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | System Admin navigation
    |--------------------------------------------------------------------------
    |
    | Separate from tenant workspace navigation. Routes remain under /admin
    | and require platform.admin. Visual shell reuses tenant design tokens.
    |
    */
    'admin_navigation' => [
        [
            'id' => 'overview',
            'label' => 'Overview',
            'items' => [
                [
                    'id' => 'landing',
                    'label' => 'Dashboard',
                    'href' => '/admin',
                    'route' => 'admin.landing',
                    'icon' => 'layout-dashboard',
                ],
                [
                    'id' => 'analytics',
                    'label' => 'Analytics',
                    'href' => '/admin/analytics',
                    'route' => 'admin.analytics.index',
                    'icon' => 'bar-chart-3',
                ],
                [
                    'id' => 'businesses',
                    'label' => 'Businesses',
                    'href' => '/admin/businesses',
                    'route' => 'admin.businesses.index',
                    'icon' => 'users',
                ],
            ],
        ],
        [
            'id' => 'billing',
            'label' => 'Billing',
            'items' => [
                [
                    'id' => 'enquiries',
                    'label' => 'Sales enquiries',
                    'href' => '/admin/billing/enquiries',
                    'route' => 'admin.billing.enquiries.index',
                    'icon' => 'inbox',
                ],
                [
                    'id' => 'subscriptions',
                    'label' => 'Subscriptions & renewals',
                    'href' => '/admin/billing/subscriptions',
                    'route' => 'admin.billing.subscriptions.index',
                    'icon' => 'bell',
                ],
                [
                    'id' => 'plans',
                    'label' => 'Plans',
                    'href' => '/admin/billing/plans',
                    'route' => 'admin.billing.plans.index',
                    'icon' => 'clipboard-list',
                ],
                [
                    'id' => 'assignments',
                    'label' => 'Assign plan',
                    'href' => '/admin/billing/assignments/create',
                    'route' => 'admin.billing.assignments.create',
                    'icon' => 'plus',
                ],
                [
                    'id' => 'usage',
                    'label' => 'Usage & ledger',
                    'href' => '/admin/billing/usage',
                    'route' => 'admin.billing.usage.index',
                    'icon' => 'wallet',
                ],
                [
                    'id' => 'profitability',
                    'label' => 'Credits & profitability',
                    'href' => '/admin/billing/profitability',
                    'route' => 'admin.billing.profitability.index',
                    'icon' => 'bar-chart-3',
                ],
                [
                    'id' => 'stripe-health',
                    'label' => 'Stripe health',
                    'href' => '/admin/billing/stripe',
                    'route' => 'admin.billing.stripe.health',
                    'icon' => 'link',
                ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Notifications (Task 32 Decision 12 / Phase F)
    |--------------------------------------------------------------------------
    |
    | Outbound customer/staff notifications for order lifecycle events are
    | DISABLED by default. Lifecycle events and staff inbox items are always
    | persisted; this flag only governs whether a future outbound dispatcher may
    | be used. No WhatsApp/email dispatcher is shipped in this release, so the
    | flag must stay false until an outbound design is separately approved.
    |
    */
    'notifications' => [
        'order_lifecycle_outbound_enabled' => (bool) env('SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED', false),

        /*
        | Billing/subscription emails (enquiries, payment status, renewals). Every
        | notification is recorded in billing_notifications; when this is false
        | rows stay "not sent" and are listed for manual follow-up in the admin
        | billing console. "sent" means accepted by the configured mail transport,
        | not confirmed delivery.
        */
        'billing_email_enabled' => (bool) env('SELLORA_BILLING_EMAIL_ENABLED', false),

        /*
        | Comma-separated admin recipients for billing alerts. When empty, all
        | platform administrator accounts receive them.
        */
        'billing_admin_emails' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('SELLORA_BILLING_ADMIN_EMAILS', ''))
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Hybrid AI usage eligibility (production SaaS foundation)
    |--------------------------------------------------------------------------
    |
    | When true, ConversationManager skips Gemini when the tenant has no active
    | plan or a hard-capped plan (included allowance exhausted and extra rate is
    | 0.00). Keep false in local/testing until plans are assigned. Enable for
    | production so FeederDigital does not pay for unassigned tenants.
    | Does not implement payment-provider checkout or prepaid credit packs.
    |
    */
    'billing' => [
        'ai_eligibility_enforcement' => (bool) env('SELLORA_AI_ELIGIBILITY_ENFORCEMENT', false),

        /*
        | V1.1 credit metering (provider-cost × multiplier). Independent of hybrid
        | successful_ai_reply unit billing. On by default: without a paid period and
        | enough credits there is no AI. AI also stays paused until prices are loaded
        | with `php artisan sellora:sync-ai-prices`.
        */
        'credit_metering_enabled' => (bool) env('SELLORA_CREDIT_METERING_ENABLED', true),
        'credit_metering_enforcement' => (bool) env('SELLORA_CREDIT_METERING_ENFORCEMENT', true),
        'credit_conversion_multiplier' => env('SELLORA_CREDIT_CONVERSION_MULTIPLIER', '2.2'),
        'credit_conversion_version' => env('SELLORA_CREDIT_CONVERSION_VERSION', 'credit_conversion_v1'),
        'welcome_credit_amount' => env('SELLORA_WELCOME_CREDIT_AMOUNT', '2000.00'),
        'welcome_credit_expiry_months' => (int) env('SELLORA_WELCOME_CREDIT_EXPIRY_MONTHS', 3),
        'purchased_credit_expiry_months' => (int) env('SELLORA_PURCHASED_CREDIT_EXPIRY_MONTHS', 3),
        // Granted once per verified paid renewal (never for the first period). 0 disables.
        'renewal_credit_amount' => env('SELLORA_RENEWAL_CREDIT_AMOUNT', '1500.00'),
        'renewal_credit_expiry_months' => (int) env('SELLORA_RENEWAL_CREDIT_EXPIRY_MONTHS', 3),
        'low_credit_threshold_percent' => (float) env('SELLORA_LOW_CREDIT_THRESHOLD_PERCENT', 90),
        /*
        | Authoritative subscription plan amount, currency and plan code. The
        | pricing page, enquiry quotes, PayHere charges and activations all read
        | these values via SubscriptionPricing. Legacy STRIPE_SUBSCRIPTION_* overrides
        | must match or subscriptions are refused (never charged differently).
        */
        'subscription_price_lkr' => env('SELLORA_SUBSCRIPTION_PRICE_LKR', '2990.00'),
        'subscription_currency' => strtoupper((string) env('SELLORA_SUBSCRIPTION_CURRENCY', 'LKR')),
        'subscription_plan_code' => env('SELLORA_SUBSCRIPTION_PLAN_CODE', 'sellora_standard'),

        /*
        | Platform bank account shown to tenants who pay by bank transfer. Tenants
        | cannot create a payment request until name, account name and number are set.
        */
        'bank_transfer' => [
            'bank_name' => env('SELLORA_BANK_NAME', ''),
            'branch' => env('SELLORA_BANK_BRANCH', ''),
            'account_name' => env('SELLORA_BANK_ACCOUNT_NAME', ''),
            'account_number' => env('SELLORA_BANK_ACCOUNT_NUMBER', ''),
        ],

        /*
        | Days before the paid-through date when the first renewal / expiry reminder
        | is recorded (and emailed when billing email is enabled). Manual renewals
        | also get one the day before and one after the period ends.
        */
        'renewal_reminder_days' => max(1, (int) env('SELLORA_RENEWAL_REMINDER_DAYS', 7)),
        'payment_topup_enabled' => (bool) env('SELLORA_PAYMENT_TOPUP_ENABLED', false),

        /*
        | Reservations live 30 minutes; cleanup only releases those past
        | expires_at + this grace so in-flight AI calls are never released.
        */
        'reservation_expiry_grace_minutes' => max(0, (int) env('SELLORA_RESERVATION_EXPIRY_GRACE_MINUTES', 30)),

        /*
        | How new subscriptions are acquired from the pricing page and workspace.
        | "enquiry": customers submit a sales enquiry; staff verify payment
        | (e.g. bank transfer) offline and a platform admin activates the period.
        | "payhere_recurring": PayHere recurring card subscriptions (requires PayHere
        | config); the bank-transfer enquiry path stays available alongside it.
        | "stripe_checkout": legacy self-serve Stripe Checkout (requires Stripe config).
        | Unknown values fall back to "enquiry".
        */
        'subscription_acquisition_mode' => env('SELLORA_SUBSCRIPTION_ACQUISITION_MODE', 'enquiry'),

        'rounding' => 'half_up_2dp',
        'expiry_tie_break' => 'allocation_id_asc',
    ],

    /*
    |--------------------------------------------------------------------------
    | Media (inbound chat + product catalog images)
    |--------------------------------------------------------------------------
    |
    | Inbound media is downloaded only through authenticated provider adapters.
    | Product images stay on a private disk and are streamed through authorised
    | controllers. Outbound product images still require a connected platform
    | with outbound enabled — they do not bypass SELLORA_ORDER_LIFECYCLE_OUTBOUND.
    |
    */
    'media' => [
        'inbound_retention_hours' => max(1, (int) env('SELLORA_INBOUND_MEDIA_RETENTION_HOURS', 72)),
        'inbound_image_max_bytes' => max(1024, (int) env('SELLORA_INBOUND_IMAGE_MAX_BYTES', 5242880)),
        'inbound_audio_max_bytes' => max(1024, (int) env('SELLORA_INBOUND_AUDIO_MAX_BYTES', 16777216)),
        'inbound_audio_max_duration_seconds' => max(1, (int) env('SELLORA_INBOUND_AUDIO_MAX_DURATION', 120)),
        'product_image_max_bytes' => max(1024, (int) env('SELLORA_PRODUCT_IMAGE_MAX_BYTES', 5242880)),
        'inbound_image_mimes' => [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif',
        ],
        'inbound_audio_mimes' => [
            'audio/ogg',
            'audio/mpeg',
            'audio/mp4',
            'audio/aac',
            'audio/amr',
            'audio/wav',
            'audio/x-wav',
        ],
        'product_image_mimes' => [
            'image/jpeg',
            'image/png',
            'image/webp',
        ],
    ],
];

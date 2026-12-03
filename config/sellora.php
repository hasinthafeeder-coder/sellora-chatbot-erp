<?php

/**
 * Sellora workspace presentation configuration.
 *
 * Navigation structure follows SELLORA_UI_UX_ARCHITECTURE_V1.
 * Authorization to show/hide items is a future concern — backend remains authoritative.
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
                    'id' => 'feeder-integration',
                    'label' => 'Feeder connection',
                    'href' => '/integrations/feeder',
                    'route' => 'integrations.feeder.show',
                    'icon' => 'link',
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

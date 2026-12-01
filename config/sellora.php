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

];

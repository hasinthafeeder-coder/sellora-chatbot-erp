<?php

/**
 * Customer-facing product brand configuration.
 *
 * Internal identifiers (config keys, env prefixes, DB tables, route names,
 * CSS custom properties, Alpine storage keys) may retain historical Sellora
 * names for compatibility. Do not use this file as authorization.
 */

return [

    'product_name' => env('BRAND_PRODUCT_NAME', 'BizBot'),

    'attribution' => env('BRAND_ATTRIBUTION', 'BizBot by FeederGlobal'),

    'operator_name' => env('BRAND_OPERATOR_NAME', 'FeederGlobal'),

    'mark_letter' => env('BRAND_MARK_LETTER', 'B'),

    'tagline' => env(
        'BRAND_TAGLINE',
        'Turn every conversation into a sales opportunity.'
    ),

    'description' => env(
        'BRAND_DESCRIPTION',
        'BizBot helps businesses automate customer conversations, manage products and orders, and organize sales operations from one platform.'
    ),

    'announcement' => env(
        'BRAND_ANNOUNCEMENT',
        'Self-serve signup is open — connect WhatsApp and run AI-assisted sales from one workspace.'
    ),

    'logo_path' => env('BRAND_LOGO_PATH'),

    'favicon_path' => env('BRAND_FAVICON_PATH'),

    'og_image_path' => env('BRAND_OG_IMAGE_PATH'),

    'contact_email' => env('BRAND_CONTACT_EMAIL'),

    /*
    | Privacy request contact published in the Privacy Policy. Falls back to
    | BRAND_CONTACT_EMAIL; when neither is set the policy states that no
    | dedicated contact has been published (no address is invented).
    */
    'privacy_contact_email' => env('BRAND_PRIVACY_CONTACT_EMAIL'),

    'support_url' => env('BRAND_SUPPORT_URL'),
];

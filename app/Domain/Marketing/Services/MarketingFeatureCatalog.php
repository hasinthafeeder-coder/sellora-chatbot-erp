<?php

namespace App\Domain\Marketing\Services;

use App\Domain\Billing\Services\StripeCatalogService;
use App\Domain\Billing\Services\SubscriptionPlanCatalog;

/**
 * Verified customer-facing capability inventory for the public marketing site.
 *
 * Status values: available | beta | configurable | framework | planned
 *
 * Payment copy follows the configured acquisition mode: Stripe is only
 * mentioned when Stripe checkout is actually offered, PayHere only when
 * PayHere recurring billing is fully configured and selected.
 */
class MarketingFeatureCatalog
{
    public function __construct(
        private readonly StripeCatalogService $stripeCatalog,
        private readonly SubscriptionPlanCatalog $plans,
    ) {}

    /**
     * @return 'stripe'|'payhere'|'bank_transfer'
     */
    public function paymentMode(): string
    {
        if ($this->plans->gatewayCheckoutAvailable()) {
            return 'stripe';
        }

        return $this->plans->payHereRecurringAvailable() ? 'payhere' : 'bank_transfer';
    }

    /**
     * @return list<array{id: string, title: string, summary: string, status: string, status_label: string}>
     */
    public function features(): array
    {
        return [
            [
                'id' => 'ai-conversations',
                'title' => 'AI-powered customer conversations',
                'summary' => 'Automated sales replies across connected messaging channels with human takeover when needed.',
                'status' => 'available',
                'status_label' => 'Available',
            ],
            [
                'id' => 'languages',
                'title' => 'Sinhala, Singlish, and English',
                'summary' => 'Conversation handling supports Sri Lankan customer language mixes used in day-to-day chat.',
                'status' => 'available',
                'status_label' => 'Available',
            ],
            [
                'id' => 'catalog',
                'title' => 'Product discovery and catalog replies',
                'summary' => 'Customers can browse products, variants, and prices from the business catalog during chat.',
                'status' => 'available',
                'status_label' => 'Available',
            ],
            [
                'id' => 'media',
                'title' => 'Image and voice message handling',
                'summary' => 'Inbound images and audio are accepted through authenticated channel adapters and processed when vision/transcription are configured.',
                'status' => 'configurable',
                'status_label' => 'Configurable',
            ],
            [
                'id' => 'orders',
                'title' => 'Order proposals and lifecycle',
                'summary' => 'AI proposes orders; authorized business members confirm. Stock moves through the inventory domain at fulfilment.',
                'status' => 'available',
                'status_label' => 'Available',
            ],
            [
                'id' => 'inventory',
                'title' => 'Inventory and variant availability',
                'summary' => 'Auditable stock movements keep catalog availability separate from purchase cost and selling price.',
                'status' => 'available',
                'status_label' => 'Available',
            ],
            [
                'id' => 'crm',
                'title' => 'Customer CRM and purchase history',
                'summary' => 'Customer records and order history stay scoped to the active business membership.',
                'status' => 'available',
                'status_label' => 'Available',
            ],
            [
                'id' => 'delivery-fees',
                'title' => 'Delivery fee rules',
                'summary' => 'Configurable delivery fee rules resolve fees for eligible orders without inventing tax policy.',
                'status' => 'available',
                'status_label' => 'Available',
            ],
            [
                'id' => 'follow-ups',
                'title' => 'Abandoned-conversation follow-ups',
                'summary' => 'Schedule follow-ups for quiet conversations. External delivery requires outbound messaging to be enabled and channel-ready.',
                'status' => 'configurable',
                'status_label' => 'Configurable',
            ],
            [
                'id' => 'reports',
                'title' => 'Business reports and CSV export',
                'summary' => 'Workspace reports and CSV downloads for sales activity belonging to the active business.',
                'status' => 'available',
                'status_label' => 'Available',
            ],
            [
                'id' => 'attribution',
                'title' => 'WhatsApp referral and Meta Ads reporting',
                'summary' => 'Conversation attribution and Meta Ads spend sync are available when a Meta marketing connection is configured.',
                'status' => 'configurable',
                'status_label' => 'Configurable',
            ],
            [
                'id' => 'commerce',
                'title' => 'Shopify and WooCommerce catalog sync',
                'summary' => 'Commerce connections can sync catalog price/availability. Inventory ownership stays in BizBot’s inventory domain.',
                'status' => 'available',
                'status_label' => 'Available',
            ],
            [
                'id' => 'couriers',
                'title' => 'Courier booking framework',
                'summary' => 'Provider interface and booking records exist; live courier providers require separate connection and enablement.',
                'status' => 'framework',
                'status_label' => 'Framework',
            ],
            [
                'id' => 'credits',
                'title' => 'AI credit metering and billing',
                'summary' => match ($this->paymentMode()) {
                    'stripe' => 'Usage metering, credit ledger, and subscription eligibility are implemented, with self-serve Stripe checkout.',
                    'payhere' => 'Usage metering, credit ledger, and subscription eligibility are implemented. Subscriptions renew monthly by card through PayHere, or by manually verified bank transfer.',
                    default => 'Usage metering, credit ledger, and subscription eligibility are implemented. Subscriptions are activated after manually verified bank transfer.',
                },
                'status' => 'available',
                'status_label' => 'Available',
            ],
        ];
    }

    /**
     * @return list<array{name: string, status: string, status_label: string, note: string}>
     */
    public function integrations(): array
    {
        return [
            [
                'name' => 'WhatsApp Business Platform',
                'status' => 'available',
                'status_label' => 'Implemented',
                'note' => 'Official Cloud API webhooks and manual connection flows.',
            ],
            [
                'name' => 'Instagram messaging',
                'status' => 'configurable',
                'status_label' => 'Configurable',
                'note' => 'Supported when Meta Instagram OAuth / messaging is enabled for the deployment.',
            ],
            [
                'name' => 'Meta Ads insights',
                'status' => 'configurable',
                'status_label' => 'Configurable',
                'note' => 'Spend sync and ROAS reporting after a Meta marketing connection is set up.',
            ],
            [
                'name' => 'Shopify',
                'status' => 'available',
                'status_label' => 'Implemented',
                'note' => 'Catalog sync via secure connection and verified webhooks.',
            ],
            [
                'name' => 'WooCommerce',
                'status' => 'available',
                'status_label' => 'Implemented',
                'note' => 'Catalog sync via secure connection and verified webhooks.',
            ],
            ...$this->paymentIntegrations(),
            [
                'name' => 'Courier providers',
                'status' => 'framework',
                'status_label' => 'Framework',
                'note' => 'Booking framework present; specific courier adapters are not generally available yet.',
            ],
        ];
    }

    /**
     * @return list<array{name: string, status: string, status_label: string, note: string}>
     */
    private function paymentIntegrations(): array
    {
        return match ($this->paymentMode()) {
            'stripe' => [[
                'name' => 'Stripe Checkout',
                'status' => 'available',
                'status_label' => 'Configured',
                'note' => 'Subscription checkout and AI credit top-ups through Stripe-hosted pages.',
            ]],
            'payhere' => [[
                'name' => 'PayHere recurring payments',
                'status' => 'available',
                'status_label' => 'Available',
                'note' => 'Monthly card subscriptions through PayHere-hosted checkout. Bank transfer remains available.',
            ]],
            default => [[
                'name' => 'Bank transfer subscriptions',
                'status' => 'available',
                'status_label' => 'Available',
                'note' => 'Request a subscription; our team verifies the bank transfer manually before activation.',
            ]],
        };
    }

    /**
     * @return list<array{question: string, answer: string}>
     */
    public function faqs(): array
    {
        $plan = $this->stripeCatalog->subscriptionPlan();
        $topUp = $this->stripeCatalog->creditTopUpAvailable();
        $mode = $this->paymentMode();
        $price = $plan['display_amount'] !== ''
            ? $plan['display_amount'].' '.$plan['currency'].' per '.$plan['interval_label']
            : 'the price shown on the pricing page';

        return [
            [
                'question' => 'How do I create a BizBot account?',
                'answer' => 'Use Get Started to register with your name, email, and password. After signup, create your business workspace. BizBot never invents a tenant for you.',
            ],
            [
                'question' => 'Which messaging channels are supported?',
                'answer' => 'WhatsApp Business Platform is implemented. Instagram messaging is available when Meta Instagram messaging is enabled for your deployment. Channel connection remains under your business workspace.',
            ],
            [
                'question' => 'How do AI credits work?',
                'answer' => 'AI processing is usage-metered against your business credit ledger. Welcome promotional credits may be allocated once after a verified paid subscription activation. Purchased prepaid credits expire after three months from allocation.',
            ],
            [
                'question' => 'What does the standard plan include?',
                'answer' => 'The launch baseline is one standard subscription at '.$price
                    .'. Platform feature access does not imply unlimited AI usage without sufficient credits.',
            ],
            [
                'question' => 'How do I pay for my subscription?',
                'answer' => match ($mode) {
                    'stripe' => 'Subscribe from your workspace through Stripe-hosted Checkout.',
                    'payhere' => 'Choose a monthly card subscription through PayHere, which renews automatically each month until you cancel, or request a bank-transfer subscription. Bank-transfer subscriptions are activated after our team manually verifies the transfer and do not renew automatically.',
                    default => 'Submit a subscription enquiry. Our team sends bank transfer details and activates your subscription after manually verifying that the payment was received. Bank-transfer subscriptions do not renew automatically.',
                },
            ],
            [
                'question' => 'Can I buy extra AI credits?',
                'answer' => $topUp
                    ? 'Yes. Authenticated business members can purchase configured prepaid credit packs through Stripe Checkout. Credits are granted only after a verified Stripe payment webhook — never from a browser redirect alone.'
                    : 'Self-serve credit top-ups are not available on this deployment yet. Verified prepaid credits can be allocated by FeederGlobal operators.',
            ],
            [
                'question' => 'Are payments secure?',
                'answer' => match ($mode) {
                    'stripe' => 'Card details are collected by Stripe-hosted Checkout. BizBot does not store card numbers. Paid entitlements activate only after signature-verified Stripe webhooks confirm payment.',
                    'payhere' => 'Card details are entered on PayHere\'s hosted checkout page and never reach BizBot. Subscriptions activate and renew only after signature-verified payment notifications from PayHere — never from a browser redirect alone. Bank transfers are verified manually against the bank account.',
                    default => 'BizBot does not take card payments on this deployment. Bank transfers are verified manually against the bank account before any subscription is activated.',
                },
            ],
            [
                'question' => 'How is my business data isolated?',
                'answer' => 'Multi-business isolation is enforced server-side through authenticated membership and BusinessContext. Browser-supplied business IDs are never authorization.',
            ],
            [
                'question' => 'What about cancellation and refunds?',
                'answer' => ($mode === 'payhere'
                    ? 'You can cancel automatic PayHere renewal from your billing page at any time. '
                    : '')
                    .'Cancellation preserves subscription access through the already-paid period. Detailed refund and chargeback commercial terms follow the agreement FeederGlobal provides for your account; disputed or refunded prepaid packs can restrict related credits without deleting ledger history.',
            ],
        ];
    }
}

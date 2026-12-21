<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Billing\Enums\BillingPaymentStatus;
use App\Domain\Billing\Models\BillingPaymentPurchase;
use App\Domain\Billing\Models\BillingStripeWebhookEvent;
use App\Domain\Billing\Services\StripeCatalogService;
use App\Http\Controllers\Controller;
use Illuminate\View\View;

/**
 * Platform-admin Stripe configuration health (no secrets exposed).
 */
class StripeBillingHealthController extends Controller
{
    public function __construct(
        private readonly StripeCatalogService $catalog,
    ) {}

    public function __invoke(): View
    {
        $secret = trim((string) config('stripe.secret', ''));
        $webhook = trim((string) config('stripe.webhook_secret', ''));
        $publishable = trim((string) config('stripe.publishable_key', ''));

        $plan = $this->catalog->subscriptionPlan();
        $packs = $this->catalog->enabledCreditPacks();

        return view('admin.billing.stripe-health', [
            'health' => [
                'stripe_enabled' => (bool) config('stripe.enabled', false),
                'secret_configured' => $secret !== '',
                'webhook_secret_configured' => $webhook !== '',
                'publishable_key_configured' => $publishable !== '',
                'secret_fingerprint' => $secret !== '' ? substr($secret, 0, 7).'…' : null,
                'publishable_fingerprint' => $publishable !== '' ? substr($publishable, 0, 8).'…' : null,
                'currency' => (string) config('stripe.currency', 'LKR'),
                'subscription' => [
                    'checkout_available' => $this->catalog->subscriptionCheckoutAvailable(),
                    'price_configured' => $plan['stripe_price_configured'],
                    'plan_code' => $plan['plan_code'],
                    'display_amount' => $plan['display_amount'],
                ],
                'credit_packs_count' => count($packs),
                'credit_pack_codes' => array_map(static fn (array $p): string => $p['code'], $packs),
                'topup_flag' => (bool) config('sellora.billing.payment_topup_enabled', false),
            ],
            'recentPurchases' => BillingPaymentPurchase::query()
                ->orderByDesc('id')
                ->limit(25)
                ->get(),
            'recentWebhooks' => BillingStripeWebhookEvent::query()
                ->orderByDesc('id')
                ->limit(25)
                ->get(),
            'pendingFulfillment' => BillingPaymentPurchase::query()
                ->whereIn('status', [
                    BillingPaymentStatus::Paid->value,
                    BillingPaymentStatus::CheckoutCreated->value,
                ])
                ->whereNull('fulfilled_at')
                ->orderByDesc('id')
                ->limit(25)
                ->get(),
        ]);
    }
}

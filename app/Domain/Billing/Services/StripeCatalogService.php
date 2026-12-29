<?php

namespace App\Domain\Billing\Services;

use App\Domain\Orders\Support\Money;
use InvalidArgumentException;

/**
 * Server-authoritative Stripe plan / credit-pack catalog.
 *
 * Never accepts client-supplied prices or credit quantities as truth.
 */
class StripeCatalogService
{
    public function __construct(
        private readonly SubscriptionPricing $pricing,
    ) {}

    public function stripeConfigured(): bool
    {
        if (! (bool) config('stripe.enabled', false)) {
            return false;
        }

        $secret = trim((string) config('stripe.secret', ''));

        return $secret !== '';
    }

    public function subscriptionCheckoutAvailable(): bool
    {
        if (! $this->stripeConfigured()) {
            return false;
        }

        if (! (bool) config('stripe.subscription.enabled', false)) {
            return false;
        }

        $priceId = trim((string) config('stripe.subscription.stripe_price_id', ''));

        return $priceId !== '' && $this->pricing->isConsistent();
    }

    /**
     * Plan presentation. Amount, currency and plan code come from the single
     * authoritative SubscriptionPricing source (never Stripe-only settings).
     *
     * @return array{
     *     available: bool,
     *     pricing_available: bool,
     *     plan_code: string,
     *     product_name: string,
     *     display_amount: string,
     *     currency: string,
     *     interval_label: string,
     *     welcome_credits: string,
     *     stripe_price_configured: bool
     * }
     */
    public function subscriptionPlan(): array
    {
        $priceId = trim((string) config('stripe.subscription.stripe_price_id', ''));
        $amount = $this->pricing->displayAmount();

        return [
            'available' => $this->subscriptionCheckoutAvailable(),
            'pricing_available' => $amount !== null,
            'plan_code' => $this->pricing->planCode(),
            'product_name' => (string) config('stripe.subscription.product_name', 'BizBot Standard'),
            'display_amount' => $amount ?? '',
            'currency' => $this->pricing->currency(),
            'interval_label' => (string) config('stripe.subscription.interval_label', 'month'),
            'welcome_credits' => Money::of(
                (string) config('stripe.subscription.welcome_credits', config('sellora.billing.welcome_credit_amount', '2000.00')),
                'Welcome credits'
            ),
            'stripe_price_configured' => $priceId !== '',
            'stripe_price_id' => $priceId,
        ];
    }

    /**
     * @return list<array{
     *     code: string,
     *     label: string,
     *     stripe_price_id: string,
     *     credit_amount: string,
     *     display_amount: string,
     *     currency: string,
     *     enabled: bool
     * }>
     */
    public function enabledCreditPacks(): array
    {
        if (! $this->stripeConfigured()) {
            return [];
        }

        if (! (bool) config('sellora.billing.payment_topup_enabled', false)
            && ! (bool) config('stripe.enabled', false)) {
            return [];
        }

        $packs = config('stripe.credit_packs', []);
        if (! is_array($packs)) {
            return [];
        }

        $enabled = [];
        foreach ($packs as $pack) {
            if (! is_array($pack)) {
                continue;
            }
            if (! ($pack['enabled'] ?? false)) {
                continue;
            }
            $code = trim((string) ($pack['code'] ?? ''));
            $priceId = trim((string) ($pack['stripe_price_id'] ?? ''));
            $creditAmount = trim((string) ($pack['credit_amount'] ?? ''));
            if ($code === '' || $priceId === '' || $creditAmount === '') {
                continue;
            }

            $enabled[] = [
                'code' => $code,
                'label' => (string) ($pack['label'] ?? $code),
                'stripe_price_id' => $priceId,
                'credit_amount' => Money::of($creditAmount, 'Credit pack amount'),
                'display_amount' => Money::of(
                    (string) ($pack['display_amount'] ?? $creditAmount),
                    'Credit pack display amount'
                ),
                'currency' => strtoupper((string) ($pack['currency'] ?? config('stripe.currency', 'LKR'))),
                'enabled' => true,
            ];
        }

        return $enabled;
    }

    public function creditTopUpAvailable(): bool
    {
        return $this->enabledCreditPacks() !== [];
    }

    /**
     * @return array{
     *     code: string,
     *     label: string,
     *     stripe_price_id: string,
     *     credit_amount: string,
     *     display_amount: string,
     *     currency: string,
     *     enabled: bool
     * }
     */
    public function resolveCreditPack(string $code): array
    {
        $code = trim($code);
        foreach ($this->enabledCreditPacks() as $pack) {
            if ($pack['code'] === $code) {
                return $pack;
            }
        }

        throw new InvalidArgumentException('Credit pack is not available.');
    }
}

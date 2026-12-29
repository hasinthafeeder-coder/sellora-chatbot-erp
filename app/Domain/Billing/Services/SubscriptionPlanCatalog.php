<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\PayHere\PayHereConfig;

/**
 * Publicly offered subscription plans and the payment methods actually available.
 *
 * Launch baseline is one standard plan (SELLORA_BILLING_ARCHITECTURE_V1_1 §3.1).
 * Amount, currency and plan code come from SubscriptionPricing (single source).
 * Marketing and billing screens must only advertise methods reported here.
 */
class SubscriptionPlanCatalog
{
    public const MODE_ENQUIRY = 'enquiry';

    public const MODE_PAYHERE_RECURRING = 'payhere_recurring';

    public const MODE_STRIPE_CHECKOUT = 'stripe_checkout';

    public function __construct(
        private readonly StripeCatalogService $configuredPlans,
        private readonly SubscriptionPricing $pricing,
        private readonly PayHereConfig $payHere,
    ) {}

    /**
     * @return list<array{
     *     plan_code: string,
     *     product_name: string,
     *     display_amount: string,
     *     currency: string,
     *     interval_label: string,
     *     welcome_credits: string
     * }>
     */
    public function offeredPlans(): array
    {
        if (! $this->pricing->isConsistent()) {
            return [];
        }

        $plan = $this->configuredPlans->subscriptionPlan();

        return [[
            'plan_code' => $plan['plan_code'],
            'product_name' => $plan['product_name'],
            'display_amount' => $plan['display_amount'],
            'currency' => $plan['currency'],
            'interval_label' => $plan['interval_label'],
            'welcome_credits' => $plan['welcome_credits'],
        ]];
    }

    /**
     * @return array{plan_code: string, product_name: string, display_amount: string, currency: string, interval_label: string, welcome_credits: string}|null
     */
    public function find(string $planCode): ?array
    {
        $planCode = trim($planCode);
        foreach ($this->offeredPlans() as $plan) {
            if ($plan['plan_code'] === $planCode) {
                return $plan;
            }
        }

        return null;
    }

    /**
     * Plan code recorded by SubscriptionBillingService activations.
     */
    public function activatablePlanCode(): string
    {
        return $this->pricing->planCode();
    }

    public function acquisitionMode(): string
    {
        $mode = (string) config('sellora.billing.subscription_acquisition_mode', self::MODE_ENQUIRY);

        return in_array($mode, [self::MODE_STRIPE_CHECKOUT, self::MODE_PAYHERE_RECURRING], true)
            ? $mode
            : self::MODE_ENQUIRY;
    }

    /**
     * Manual bank-transfer enquiries stay available unless legacy Stripe mode is selected.
     */
    public function enquiryModeEnabled(): bool
    {
        return $this->acquisitionMode() !== self::MODE_STRIPE_CHECKOUT;
    }

    /**
     * Legacy self-serve Stripe checkout is offered only when explicitly selected and configured.
     */
    public function gatewayCheckoutAvailable(): bool
    {
        return $this->acquisitionMode() === self::MODE_STRIPE_CHECKOUT
            && $this->configuredPlans->subscriptionCheckoutAvailable();
    }

    /**
     * PayHere recurring card billing is advertised only when selected AND fully configured.
     */
    public function payHereRecurringAvailable(): bool
    {
        return $this->acquisitionMode() === self::MODE_PAYHERE_RECURRING
            && $this->payHere->canInitiate()
            && $this->pricing->isConsistent()
            && $this->pricing->currency() === $this->payHere->currency();
    }

    /**
     * @return array{payhere_recurring: bool, bank_transfer: bool, stripe_checkout: bool}
     */
    public function availablePaymentMethods(): array
    {
        return [
            'payhere_recurring' => $this->payHereRecurringAvailable(),
            'bank_transfer' => $this->enquiryModeEnabled(),
            'stripe_checkout' => $this->gatewayCheckoutAvailable(),
        ];
    }
}

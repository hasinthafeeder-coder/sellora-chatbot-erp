<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Orders\Support\Money;
use InvalidArgumentException;

/**
 * Single authoritative subscription plan amount, currency and plan code.
 *
 * Displayed prices, enquiry quotes, PayHere charge amounts, bank-transfer
 * verification and activated subscription records all derive from here.
 * Legacy Stripe overrides (STRIPE_SUBSCRIPTION_DISPLAY_AMOUNT / _PLAN_CODE)
 * are accepted only when they match; a mismatch is a configuration error that
 * blocks quoting and activation instead of charging a different amount.
 */
class SubscriptionPricing
{
    public function configurationError(): ?string
    {
        try {
            $amount = $this->rawAmount();
        } catch (InvalidArgumentException) {
            return 'SELLORA_SUBSCRIPTION_PRICE_LKR is not a valid amount.';
        }

        if (Money::compare($amount, Money::zero()) <= 0) {
            return 'SELLORA_SUBSCRIPTION_PRICE_LKR must be greater than zero.';
        }

        if (preg_match('/^[A-Z]{3}$/', $this->currency()) !== 1) {
            return 'SELLORA_SUBSCRIPTION_CURRENCY must be a 3-letter currency code.';
        }

        if ($this->planCode() === '') {
            return 'SELLORA_SUBSCRIPTION_PLAN_CODE must not be empty.';
        }

        $legacyAmount = trim((string) config('stripe.subscription.display_amount', ''));
        if ($legacyAmount !== '') {
            try {
                $legacy = Money::of($legacyAmount, 'Legacy subscription display amount');
            } catch (InvalidArgumentException) {
                return 'STRIPE_SUBSCRIPTION_DISPLAY_AMOUNT is not a valid amount.';
            }

            if (Money::compare($legacy, $amount) !== 0) {
                return 'STRIPE_SUBSCRIPTION_DISPLAY_AMOUNT does not match SELLORA_SUBSCRIPTION_PRICE_LKR. Remove the legacy override or make them equal.';
            }
        }

        $legacyPlan = trim((string) config('stripe.subscription.plan_code', ''));
        if ($legacyPlan !== '' && $legacyPlan !== $this->planCode()) {
            return 'STRIPE_SUBSCRIPTION_PLAN_CODE does not match SELLORA_SUBSCRIPTION_PLAN_CODE. Remove the legacy override or make them equal.';
        }

        return null;
    }

    public function isConsistent(): bool
    {
        return $this->configurationError() === null;
    }

    public function assertConsistent(): void
    {
        $error = $this->configurationError();
        if ($error !== null) {
            throw new BillingException('Subscription pricing is misconfigured: '.$error);
        }
    }

    /**
     * Authoritative amount. Throws when configuration is inconsistent.
     */
    public function amount(): string
    {
        $this->assertConsistent();

        return $this->rawAmount();
    }

    /**
     * Amount for display only; null when pricing cannot be trusted.
     */
    public function displayAmount(): ?string
    {
        return $this->isConsistent() ? $this->rawAmount() : null;
    }

    public function currency(): string
    {
        return strtoupper(trim((string) config('sellora.billing.subscription_currency', 'LKR')));
    }

    public function planCode(): string
    {
        return trim((string) config('sellora.billing.subscription_plan_code', 'sellora_standard'));
    }

    private function rawAmount(): string
    {
        return Money::of((string) config('sellora.billing.subscription_price_lkr', '2990.00'), 'Subscription price');
    }
}

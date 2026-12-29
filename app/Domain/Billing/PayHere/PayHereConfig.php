<?php

namespace App\Domain\Billing\PayHere;

use App\Domain\Billing\Exceptions\BillingException;

/**
 * Typed, validated access to config/payhere.php.
 *
 * Never returns the merchant/app secret to callers outside the PayHere
 * namespace and never includes secrets in exception messages.
 */
class PayHereConfig
{
    public const ENV_SANDBOX = 'sandbox';

    public const ENV_LIVE = 'live';

    public function enabled(): bool
    {
        return (bool) config('payhere.enabled', false);
    }

    public function sandbox(): bool
    {
        return config('payhere.sandbox', true) !== false;
    }

    public function environment(): string
    {
        return $this->sandbox() ? self::ENV_SANDBOX : self::ENV_LIVE;
    }

    public function merchantId(): string
    {
        return trim((string) config('payhere.merchant_id', ''));
    }

    public function hasMerchantCredentials(): bool
    {
        return $this->merchantId() !== '' && $this->merchantSecret() !== '';
    }

    /**
     * New recurring authorizations may be started.
     */
    public function canInitiate(): bool
    {
        return $this->enabled()
            && $this->hasMerchantCredentials()
            && $this->currency() === 'LKR'
            && preg_match('/^[0-9A-Za-z]+$/', $this->merchantId()) === 1;
    }

    /**
     * Reason initiation is unavailable, safe to show to staff (no secrets).
     */
    public function initiationBlocker(): ?string
    {
        if (! $this->enabled()) {
            return 'PayHere recurring billing is disabled (PAYHERE_ENABLED=false).';
        }

        if ($this->merchantId() === '' || $this->merchantSecret() === '') {
            return 'PayHere merchant credentials are not configured (PAYHERE_MERCHANT_ID / PAYHERE_MERCHANT_SECRET).';
        }

        if ($this->currency() !== 'LKR') {
            return 'Only LKR is supported for Sellora subscriptions (PAYHERE_CURRENCY).';
        }

        if (preg_match('/^[0-9A-Za-z]+$/', $this->merchantId()) !== 1) {
            return 'PAYHERE_MERCHANT_ID has an unexpected format.';
        }

        return null;
    }

    public function assertCanInitiate(): void
    {
        $blocker = $this->initiationBlocker();
        if ($blocker !== null) {
            throw new BillingException($blocker);
        }
    }

    /**
     * Verified notifications can be processed (needs the secret even when
     * new sign-ups are disabled).
     */
    public function canVerifyNotifications(): bool
    {
        return $this->hasMerchantCredentials();
    }

    public function currency(): string
    {
        return strtoupper(trim((string) config('payhere.currency', 'LKR')));
    }

    public function recurrence(): string
    {
        return (string) config('payhere.recurrence', '1 Month');
    }

    public function duration(): string
    {
        return (string) config('payhere.duration', 'Forever');
    }

    public function country(): string
    {
        return (string) config('payhere.country', 'Sri Lanka');
    }

    public function checkoutUrl(): string
    {
        return (string) config('payhere.endpoints.'.$this->environment().'.checkout');
    }

    public function apiBaseUrl(): string
    {
        return rtrim((string) config('payhere.endpoints.'.$this->environment().'.api_base'), '/');
    }

    public function notifyUrl(): string
    {
        $configured = trim((string) config('payhere.notify_url', ''));

        return $configured !== '' ? $configured : route('integrations.payhere.notify');
    }

    public function pendingTtlMinutes(): int
    {
        return max(5, (int) config('payhere.pending_authorization_ttl_minutes', 60));
    }

    public function apiConfigured(): bool
    {
        return trim((string) config('payhere.api.app_id', '')) !== ''
            && trim((string) config('payhere.api.app_secret', '')) !== '';
    }

    public function apiTimeoutSeconds(): int
    {
        return max(3, (int) config('payhere.api.timeout_seconds', 15));
    }

    public function renewalAnchorGraceDays(): int
    {
        return max(0, (int) config('payhere.renewal_anchor_grace_days', 7));
    }

    /**
     * @internal Only for PayHere signing / API authentication.
     */
    public function merchantSecret(): string
    {
        return trim((string) config('payhere.merchant_secret', ''));
    }

    /**
     * @internal Only for Subscription Manager API authentication.
     */
    public function apiBasicCredentials(): string
    {
        return base64_encode(trim((string) config('payhere.api.app_id', '')).':'.trim((string) config('payhere.api.app_secret', '')));
    }
}

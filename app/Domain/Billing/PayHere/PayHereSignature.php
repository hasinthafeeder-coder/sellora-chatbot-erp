<?php

namespace App\Domain\Billing\PayHere;

use App\Domain\Orders\Support\Money;

/**
 * PayHere request hash and notification md5sig, exactly as documented:
 *
 *   hash   = UPPER(md5(merchant_id + order_id + amount(2dp) + currency + UPPER(md5(merchant_secret))))
 *   md5sig = UPPER(md5(merchant_id + order_id + payhere_amount + payhere_currency + status_code + UPPER(md5(merchant_secret))))
 *
 * Notification fields are used verbatim as received (no reformatting).
 */
class PayHereSignature
{
    public function __construct(
        private readonly PayHereConfig $config,
    ) {}

    public function requestHash(string $merchantId, string $orderId, string $amount, string $currency): string
    {
        $formatted = Money::of($amount, 'PayHere amount');

        return strtoupper(md5(
            $merchantId.$orderId.$formatted.$currency.$this->hashedSecret()
        ));
    }

    public function expectedNotificationSignature(
        string $merchantId,
        string $orderId,
        string $payhereAmount,
        string $payhereCurrency,
        string $statusCode,
    ): string {
        return strtoupper(md5(
            $merchantId.$orderId.$payhereAmount.$payhereCurrency.$statusCode.$this->hashedSecret()
        ));
    }

    public function verifyNotification(
        string $merchantId,
        string $orderId,
        string $payhereAmount,
        string $payhereCurrency,
        string $statusCode,
        string $md5sig,
    ): bool {
        if ($this->config->merchantSecret() === '') {
            return false;
        }

        return hash_equals(
            $this->expectedNotificationSignature($merchantId, $orderId, $payhereAmount, $payhereCurrency, $statusCode),
            strtoupper($md5sig),
        );
    }

    private function hashedSecret(): string
    {
        return strtoupper(md5($this->config->merchantSecret()));
    }
}

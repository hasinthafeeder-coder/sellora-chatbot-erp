<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Exceptions\BillingException;
use Stripe\StripeClient;

class StripeClientFactory
{
    private ?object $client = null;

    public function make(): object
    {
        if ($this->client !== null) {
            return $this->client;
        }

        $secret = trim((string) config('stripe.secret', ''));
        if ($secret === '') {
            throw new BillingException('Stripe secret key is not configured.');
        }

        $this->client = new StripeClient([
            'api_key' => $secret,
            'stripe_version' => (string) config('stripe.api_version', '2024-11-20.acacia'),
        ]);

        return $this->client;
    }

    /**
     * Test helper — inject a fake/mock client.
     */
    public function setClient(?object $client): void
    {
        $this->client = $client;
    }
}

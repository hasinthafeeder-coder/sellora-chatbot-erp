<?php

namespace App\Domain\Billing\Services;

use Illuminate\Http\Request;

/**
 * Preserves a safe, server-validated commercial intent across signup.
 *
 * Never trusts client-supplied prices or entitlements — only intent codes.
 */
class BillingIntentService
{
    public const SESSION_KEY = 'bizbot.billing_intent';

    public const INTENT_SUBSCRIBE = 'subscribe';

    public const INTENT_TOP_UP = 'top_up';

    /**
     * @return list<string>
     */
    public function allowedIntents(): array
    {
        return [
            self::INTENT_SUBSCRIBE,
            self::INTENT_TOP_UP,
        ];
    }

    public function captureFromRequest(Request $request): void
    {
        $intent = trim((string) $request->query('intent', $request->input('intent', '')));
        if ($intent === '' || ! in_array($intent, $this->allowedIntents(), true)) {
            return;
        }

        $request->session()->put(self::SESSION_KEY, $intent);
    }

    public function current(Request $request): ?string
    {
        $intent = $request->session()->get(self::SESSION_KEY);
        if (! is_string($intent) || ! in_array($intent, $this->allowedIntents(), true)) {
            return null;
        }

        return $intent;
    }

    public function clear(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
    }

    /**
     * After business creation, route the user to the matching billing surface.
     */
    public function redirectRouteAfterBusinessCreated(Request $request): string
    {
        $intent = $this->current($request);
        $this->clear($request);

        return match ($intent) {
            self::INTENT_SUBSCRIBE => 'billing.usage',
            self::INTENT_TOP_UP => 'billing.top-up',
            default => 'dashboard',
        };
    }
}

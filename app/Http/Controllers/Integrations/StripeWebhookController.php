<?php

namespace App\Http\Controllers\Integrations;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Services\StripeWebhookProcessor;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Stripe webhook ingest. CSRF-exempt; signature verification is mandatory.
 */
class StripeWebhookController extends Controller
{
    public function __construct(
        private readonly StripeWebhookProcessor $processor,
    ) {}

    public function __invoke(Request $request): Response
    {
        $payload = $request->getContent();
        $signature = (string) $request->header('Stripe-Signature', '');

        try {
            $event = $this->processor->constructEvent($payload, $signature);
            $result = $this->processor->process($event);
        } catch (BillingException $e) {
            Log::notice('stripe.webhook.rejected', [
                'error' => $e->getMessage(),
            ]);

            return response($e->getMessage(), 400);
        }

        if ($result['status'] === 'in_progress') {
            // Non-2xx so Stripe redelivers if the in-flight attempt does not complete.
            return response('in progress', 409)->header('Content-Type', 'text/plain');
        }

        return response('ok', 200)->header('Content-Type', 'text/plain');
    }
}

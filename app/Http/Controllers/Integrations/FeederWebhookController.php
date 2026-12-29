<?php

namespace App\Http\Controllers\Integrations;

use App\Domain\Integrations\Feeder\Services\FeederWebhookReceiver;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Feeder delivery-outcome webhook (server-to-server, HMAC-signed). CSRF-exempt
 * for this exact path only. Unexpected errors return 500 so Feeder retries.
 */
class FeederWebhookController extends Controller
{
    private const HEADERS = [
        'x-feeder-client-id',
        'x-feeder-timestamp',
        'x-feeder-nonce',
        'x-feeder-signature',
        'x-feeder-grant',
    ];

    public function __construct(
        private readonly FeederWebhookReceiver $receiver,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $headers = [];
        foreach (self::HEADERS as $name) {
            $headers[$name] = $request->headers->get($name);
        }

        try {
            $result = $this->receiver->receive(
                $request->getMethod(),
                $request->getRequestUri(),
                $request->getContent(),
                $headers,
            );
        } catch (Throwable $e) {
            Log::error('feeder.webhook.error', ['exception' => $e::class]);

            return response()->json(['error' => 'server_error'], 500);
        }

        return response()->json($result['body'], $result['status']);
    }
}

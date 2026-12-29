<?php

namespace App\Http\Controllers\Integrations;

use App\Domain\Billing\PayHere\PayHereNotificationProcessor;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * PayHere notify_url ingest (server-to-server, form-encoded). CSRF-exempt for
 * this exact path only; md5sig verification is mandatory. Unexpected errors
 * return 500 so the transaction is rolled back and nothing is half-applied.
 */
class PayHereNotifyController extends Controller
{
    public function __construct(
        private readonly PayHereNotificationProcessor $processor,
    ) {}

    public function __invoke(Request $request): Response
    {
        try {
            $result = $this->processor->handle($request->request->all());
        } catch (Throwable $e) {
            Log::error('billing.payhere.notify.error', [
                'exception' => $e::class,
                'message' => mb_substr($e->getMessage(), 0, 300),
            ]);

            return response('error', 500)->header('Content-Type', 'text/plain');
        }

        return response($result['http'] === 200 ? 'ok' : $result['outcome'], $result['http'])
            ->header('Content-Type', 'text/plain');
    }
}

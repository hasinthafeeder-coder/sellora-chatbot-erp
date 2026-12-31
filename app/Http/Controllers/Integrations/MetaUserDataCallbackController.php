<?php

namespace App\Http\Controllers\Integrations;

use App\Domain\Chatbot\Integrations\Meta\MetaSignedRequestVerifier;
use App\Domain\Chatbot\Services\MetaUserDataService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * Meta Facebook Login deauthorize and data-deletion callbacks.
 *
 * CSRF-exempt server-to-server POSTs. Signature is the Meta signed_request
 * HMAC, verified with META_APP_SECRET. Never logs the signed request or tokens.
 */
class MetaUserDataCallbackController extends Controller
{
    public function __construct(
        private readonly MetaSignedRequestVerifier $verifier,
        private readonly MetaUserDataService $userData,
    ) {}

    public function deauthorize(Request $request): Response
    {
        $parsed = $this->verifier->parse($request->input('signed_request'));

        if (! $parsed['ok'] || ! is_string($parsed['user_id'])) {
            Log::warning('meta_deauthorize_rejected', [
                'reason' => $parsed['reason'],
            ]);

            return response('Invalid signed request', 403);
        }

        $this->userData->deauthorize($parsed['user_id']);

        return response('OK', 200);
    }

    public function delete(Request $request): JsonResponse
    {
        $parsed = $this->verifier->parse($request->input('signed_request'));

        if (! $parsed['ok'] || ! is_string($parsed['user_id'])) {
            Log::warning('meta_data_deletion_rejected', [
                'reason' => $parsed['reason'],
            ]);

            return response()->json(['error' => 'Invalid signed request'], 403);
        }

        $deletion = $this->userData->requestDeletion($parsed['user_id']);

        return response()->json([
            'url' => route('integrations.meta.data-deletion.status', $deletion->confirmation_code),
            'confirmation_code' => $deletion->confirmation_code,
        ]);
    }

    public function status(string $confirmationCode): View
    {
        $deletion = $this->userData->findByConfirmationCode($confirmationCode);
        abort_unless($deletion !== null, 404);

        return view('pages.meta-data-deletion-status', [
            'deletion' => $deletion,
        ]);
    }
}

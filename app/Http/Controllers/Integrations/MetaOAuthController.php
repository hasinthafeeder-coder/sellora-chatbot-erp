<?php

namespace App\Http\Controllers\Integrations;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Services\PlatformOAuthService;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Tenant-authenticated Meta OAuth start + callback.
 *
 * Business ownership comes from BusinessContext + OAuth state — never from query params.
 */
class MetaOAuthController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly PlatformOAuthService $oauth,
    ) {}

    public function start(Request $request, string $platform): RedirectResponse
    {
        $this->authorize('connect', PlatformConnection::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $identifier = PlatformIdentifier::tryFrom($platform);
        abort_unless($identifier !== null, 404);

        $user = $request->user();
        abort_unless($user !== null, 403);

        try {
            $started = $this->oauth->begin($business, $user, $identifier);
        } catch (RuntimeException|InvalidArgumentException $e) {
            return redirect()
                ->route('chatbot.platforms.setup', $identifier->value)
                ->withErrors(['oauth' => $e->getMessage()]);
        }

        return redirect()->away($started['authorization_url']);
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->authorize('connect', PlatformConnection::class);

        $fallbackPlatform = PlatformIdentifier::WhatsappBusiness->value;

        try {
            $connection = $this->oauth->completeFromCallback($request->query());
        } catch (InvalidArgumentException|RuntimeException $e) {
            return redirect()
                ->route('chatbot.platforms.setup', $fallbackPlatform)
                ->withErrors(['oauth' => $e->getMessage()]);
        } catch (Throwable $e) {
            report($e);

            return redirect()
                ->route('chatbot.platforms.setup', $fallbackPlatform)
                ->withErrors(['oauth' => 'Meta authorization could not be completed. Try again.']);
        }

        return redirect()
            ->route('chatbot.platforms.setup', $connection->platform->value)
            ->with('success', $connection->platform->label().' connection saved for this business.');
    }
}

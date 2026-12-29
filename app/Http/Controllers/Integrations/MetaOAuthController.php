<?php

namespace App\Http\Controllers\Integrations;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\Providers\InstagramAccountSelectionRequiredException;
use App\Domain\Chatbot\Integrations\Meta\Providers\InstagramMessagingProvider;
use App\Domain\Chatbot\Integrations\Meta\Providers\MessengerPageSelectionRequiredException;
use App\Domain\Chatbot\Integrations\Meta\Providers\MessengerProvider;
use App\Domain\Chatbot\Integrations\Meta\Providers\WhatsAppCloudProvider;
use App\Domain\Chatbot\Integrations\Meta\Providers\WhatsAppPhoneSelectionRequiredException;
use App\Domain\Chatbot\Integrations\Services\OAuthStateService;
use App\Domain\Chatbot\Integrations\Services\PlatformOAuthPendingSelectionService;
use App\Domain\Chatbot\Integrations\Services\PlatformOAuthService;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformOAuthPendingSelection;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Tenant-authenticated Meta OAuth start + callback + Page/IG asset selection.
 *
 * Business ownership comes from BusinessContext + OAuth state — never from query params.
 * Never logs authorization codes, tokens, or app secrets.
 */
class MetaOAuthController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly PlatformOAuthService $oauth,
        private readonly OAuthStateService $oauthStates,
        private readonly PlatformOAuthPendingSelectionService $pendingSelections,
        private readonly MessengerProvider $messenger,
        private readonly InstagramMessagingProvider $instagram,
        private readonly WhatsAppCloudProvider $whatsApp,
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

        return redirect()
            ->away($started['authorization_url'])
            ->with('oauth_connecting_platform', $identifier->value);
    }

    public function callback(Request $request): RedirectResponse
    {
        $this->authorize('connect', PlatformConnection::class);

        $fallbackPlatform = $this->resolveCallbackFallbackPlatform($request);

        $user = $request->user();
        $business = $this->businessContext->business();
        abort_unless($user !== null && $business !== null, 403);

        try {
            $connection = $this->oauth->completeFromCallback(
                $request->query(),
                expectedUser: $user,
                expectedBusiness: $business,
            );
        } catch (MessengerPageSelectionRequiredException $e) {
            return redirect()
                ->route('integrations.meta.oauth.select', [
                    'platform' => PlatformIdentifier::FacebookMessenger->value,
                    'selection' => $e->pending->selection_token,
                ]);
        } catch (InstagramAccountSelectionRequiredException $e) {
            return redirect()
                ->route('integrations.meta.oauth.select', [
                    'platform' => PlatformIdentifier::Instagram->value,
                    'selection' => $e->pending->selection_token,
                ]);
        } catch (WhatsAppPhoneSelectionRequiredException $e) {
            return redirect()
                ->route('integrations.meta.oauth.select', [
                    'platform' => PlatformIdentifier::WhatsappBusiness->value,
                    'selection' => $e->pending->selection_token,
                ]);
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
            ->with('success', $connection->platform->label().' connection saved for this business. Webhook subscription may still be required.');
    }

    private function resolveCallbackFallbackPlatform(Request $request): string
    {
        $state = $request->query('state');
        if (! is_string($state) || $state === '') {
            return PlatformIdentifier::WhatsappBusiness->value;
        }

        try {
            return $this->oauthStates->platformFor($state)->value;
        } catch (Throwable) {
            return PlatformIdentifier::WhatsappBusiness->value;
        }
    }

    public function selectForm(Request $request, string $platform, string $selection): View|RedirectResponse
    {
        $this->authorize('connect', PlatformConnection::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $identifier = PlatformIdentifier::tryFrom($platform);
        abort_unless(in_array($identifier, [
            PlatformIdentifier::FacebookMessenger,
            PlatformIdentifier::Instagram,
            PlatformIdentifier::WhatsappBusiness,
        ], true), 404);

        $user = $request->user();
        abort_unless($user !== null, 403);

        $pending = PlatformOAuthPendingSelection::query()
            ->where('selection_token', $selection)
            ->first();

        if (
            $pending === null
            || ! $pending->isUsable()
            || (int) $pending->business_id !== (int) $business->id
            || (int) $pending->user_id !== (int) $user->id
            || $pending->platform !== $identifier
        ) {
            return redirect()
                ->route('chatbot.platforms.setup', $identifier->value)
                ->withErrors(['oauth' => 'Asset selection session is invalid or expired. Restart authorization.']);
        }

        $options = $identifier === PlatformIdentifier::WhatsappBusiness
            ? $this->pendingSelections->publicPhones($pending)
            : $this->pendingSelections->publicPages($pending);

        return view('chatbot.oauth-select', [
            'business' => $business,
            'platform' => $identifier,
            'selection_token' => $pending->selection_token,
            'pages' => $options,
            'selection_mode' => $identifier === PlatformIdentifier::WhatsappBusiness ? 'phone' : 'page',
        ]);
    }

    public function selectSubmit(Request $request, string $platform): RedirectResponse
    {
        $this->authorize('connect', PlatformConnection::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $identifier = PlatformIdentifier::tryFrom($platform);
        abort_unless(in_array($identifier, [
            PlatformIdentifier::FacebookMessenger,
            PlatformIdentifier::Instagram,
            PlatformIdentifier::WhatsappBusiness,
        ], true), 404);

        $user = $request->user();
        abort_unless($user !== null, 403);

        $assetField = $identifier === PlatformIdentifier::WhatsappBusiness ? 'phone_number_id' : 'page_id';
        $validated = $request->validate([
            'selection_token' => ['required', 'uuid'],
            $assetField => ['required', 'string', 'max:64'],
        ]);

        try {
            $connection = match ($identifier) {
                PlatformIdentifier::FacebookMessenger => $this->messenger->completePageSelection(
                    $business,
                    $user,
                    $validated['selection_token'],
                    $validated['page_id'],
                ),
                PlatformIdentifier::Instagram => $this->instagram->completeAccountSelection(
                    $business,
                    $user,
                    $validated['selection_token'],
                    $validated['page_id'],
                ),
                PlatformIdentifier::WhatsappBusiness => $this->whatsApp->completePhoneSelection(
                    $business,
                    $user,
                    $validated['selection_token'],
                    $validated['phone_number_id'],
                ),
                default => throw new InvalidArgumentException('Unsupported platform.'),
            };
        } catch (InvalidArgumentException|RuntimeException $e) {
            return redirect()
                ->route('chatbot.platforms.setup', $identifier->value)
                ->withErrors(['oauth' => $e->getMessage()]);
        }

        return redirect()
            ->route('chatbot.platforms.setup', $connection->platform->value)
            ->with('success', $connection->platform->label().' account linked. Configure Meta webhooks separately before claiming live messaging.');
    }
}

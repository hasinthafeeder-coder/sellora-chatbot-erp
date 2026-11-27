<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Integrations\Support\MessagingProviderRegistry;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Services\ChatbotControlCenterService;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Chatbot\Support\IntegrationRegistry;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Tenant Chatbot Control Center (foundation).
 *
 * Reads real tenant-scoped data. Shared AI provider keys are never exposed.
 * Meta OAuth start lives on MetaOAuthController; this surfaces prerequisites and status.
 */
class ChatbotControlCenterController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly ChatbotControlCenterService $controlCenter,
        private readonly PlatformConnectionService $connections,
        private readonly MessagingProviderRegistry $providers,
    ) {}

    public function index(): View
    {
        $this->authorize('viewAny', ChatbotSetting::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $overview = $this->controlCenter->overviewForBusiness($business);

        return view('chatbot.index', [
            'business' => $business,
            'overview' => $overview,
        ]);
    }

    public function activate(): RedirectResponse
    {
        $this->authorize('manage', ChatbotSetting::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $this->controlCenter->activate($business);

        return redirect()
            ->route('chatbot.index')
            ->with('success', 'Chatbot activated for this business.');
    }

    public function pause(): RedirectResponse
    {
        $this->authorize('manage', ChatbotSetting::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        try {
            $this->controlCenter->pause($business);
        } catch (InvalidArgumentException $exception) {
            return redirect()
                ->route('chatbot.index')
                ->withErrors(['chatbot' => $exception->getMessage()]);
        }

        return redirect()
            ->route('chatbot.index')
            ->with('success', 'Chatbot paused for this business.');
    }

    public function setup(string $platform): View
    {
        $this->authorize('viewAny', PlatformConnection::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $entry = IntegrationRegistry::find($platform);
        abort_unless($entry !== null, 404);

        $provider = $this->providers->get($entry['id']);
        $connections = $this->connections->listForBusiness($business)
            ->filter(fn (PlatformConnection $c) => $c->platform === $entry['id'])
            ->values();

        return view('chatbot.setup', [
            'business' => $business,
            'platform' => $entry,
            'prerequisites' => $provider->prerequisites(),
            'provider_configured' => $provider->isConfigured(),
            'scopes' => $provider->scopes(),
            'connections' => $connections->map(fn (PlatformConnection $c) => [
                'id' => $c->id,
                'display_name' => $c->display_name,
                'external_account_id' => $c->external_account_id,
                'status' => $c->status->value,
                'status_label' => $c->status->label(),
                'is_successfully_connected' => $c->isSuccessfullyConnected(),
                'webhook_subscribed' => $c->webhook_subscribed,
                'outbound_enabled' => (bool) $c->outbound_enabled,
                'last_checked_at' => $c->last_checked_at?->toIso8601String(),
            ])->all(),
        ]);
    }

    public function disconnect(PlatformConnection $connection): RedirectResponse
    {
        $this->authorize('disconnect', $connection);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        try {
            $this->connections->disconnect($connection, $business);
        } catch (InvalidArgumentException $exception) {
            return redirect()
                ->route('chatbot.index')
                ->withErrors(['connection' => $exception->getMessage()]);
        }

        return redirect()
            ->route('chatbot.index')
            ->with('success', 'Platform connection disconnected. Outbound dispatch for this account is stopped.');
    }
}

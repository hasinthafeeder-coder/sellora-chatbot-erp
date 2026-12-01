<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Support\MessagingProviderRegistry;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Services\ChatbotControlCenterService;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Chatbot\Services\WhatsAppManualConnectionService;
use App\Domain\Chatbot\Support\IntegrationRegistry;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chatbot\ConnectWhatsAppManualRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Tenant Chatbot Control Center (foundation).
 *
 * Reads real tenant-scoped data. Shared AI provider keys are never exposed.
 * Meta OAuth start lives on MetaOAuthController; WhatsApp also supports manual token connect.
 */
class ChatbotControlCenterController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly ChatbotControlCenterService $controlCenter,
        private readonly PlatformConnectionService $connections,
        private readonly MessagingProviderRegistry $providers,
        private readonly WhatsAppManualConnectionService $whatsAppManual,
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

        $safeConnections = $connections->map(fn (PlatformConnection $c) => [
            'id' => $c->id,
            'display_name' => $c->display_name,
            'external_account_id' => $c->external_account_id,
            'status' => $c->status->value,
            'status_label' => $c->status->label(),
            'is_successfully_connected' => $c->isSuccessfullyConnected(),
            'webhook_subscribed' => $c->webhook_subscribed,
            'outbound_enabled' => (bool) $c->outbound_enabled,
            'last_checked_at' => $c->last_checked_at?->toIso8601String(),
            'waba_id' => data_get($c->provider_metadata, 'waba_id'),
            'phone_number' => data_get($c->provider_metadata, 'phone_number'),
            'connection_method' => data_get($c->provider_metadata, 'connection_method'),
            'webhook_subscription_note' => data_get($c->provider_metadata, 'webhook_subscription_note'),
        ])->all();

        return view('chatbot.setup', [
            'business' => $business,
            'platform' => $entry,
            'prerequisites' => $provider->prerequisites(),
            'provider_configured' => $provider->isConfigured(),
            'scopes' => $provider->scopes(),
            'manual_whatsapp_supported' => $entry['id'] === PlatformIdentifier::WhatsappBusiness,
            'webhook_inbound' => IntegrationRegistry::webhookInboundConfigured(),
            'connections' => $safeConnections,
        ]);
    }

    public function connectWhatsAppManual(ConnectWhatsAppManualRequest $request): RedirectResponse
    {
        $this->authorize('connect', PlatformConnection::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $setupRoute = route('chatbot.platforms.setup', PlatformIdentifier::WhatsappBusiness->value);

        try {
            $connection = $this->whatsAppManual->connect($business, $request->connectionAttributes());
        } catch (InvalidArgumentException $exception) {
            return redirect()
                ->to($setupRoute)
                ->withInput($request->safe()->except(['access_token']))
                ->withErrors(['manual_connect' => $exception->getMessage()]);
        }

        $message = 'WhatsApp connection verified and saved. Outbound messaging is enabled for this phone number.';
        if (! $connection->webhook_subscribed) {
            $message .= ' Webhook app subscription did not complete — inbound delivery may need a manual Meta webhook/app subscription step.';
        }

        return redirect()
            ->to($setupRoute)
            ->with('success', $message);
    }

    public function disconnect(PlatformConnection $connection): RedirectResponse
    {
        $this->authorize('disconnect', $connection);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $platform = $connection->platform instanceof PlatformIdentifier
            ? $connection->platform->value
            : (string) $connection->platform;

        try {
            $this->connections->disconnect($connection, $business);
        } catch (InvalidArgumentException $exception) {
            return redirect()
                ->route('chatbot.index')
                ->withErrors(['connection' => $exception->getMessage()]);
        }

        $redirect = IntegrationRegistry::find($platform) !== null
            ? redirect()->route('chatbot.platforms.setup', $platform)
            : redirect()->route('chatbot.index');

        return $redirect->with(
            'success',
            'Platform connection disconnected. Outbound dispatch for this account is stopped. Conversation history and billing records are preserved.'
        );
    }
}

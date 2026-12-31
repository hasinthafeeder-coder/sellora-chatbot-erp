<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Support\MessagingProviderRegistry;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Services\ChatbotControlCenterService;
use App\Domain\Chatbot\Services\PageWebhookSubscriptionService;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Chatbot\Services\PlatformConnectionVerificationService;
use App\Domain\Chatbot\Services\WhatsAppEmbeddedSignupService;
use App\Domain\Chatbot\Services\WhatsAppManualConnectionService;
use App\Domain\Chatbot\Support\IntegrationRegistry;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chatbot\CompleteWhatsAppEmbeddedSignupRequest;
use App\Http\Requests\Chatbot\ConnectWhatsAppManualRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;
use RuntimeException;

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
        private readonly WhatsAppEmbeddedSignupService $whatsAppEmbeddedSignup,
        private readonly PageWebhookSubscriptionService $pageSubscriptions,
        private readonly PlatformConnectionVerificationService $verification,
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

        try {
            $this->controlCenter->activate($business);
        } catch (InvalidArgumentException $exception) {
            return redirect()
                ->route('chatbot.index')
                ->withErrors(['chatbot' => $exception->getMessage()]);
        }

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
            'verification_status' => $c->verification_status,
            'last_checked_at' => $c->last_checked_at?->toIso8601String(),
            'last_verified_at' => $c->last_verified_at?->toIso8601String(),
            'last_error_category' => $c->last_error_category,
            'token_expires_at' => $c->token_expires_at?->toIso8601String(),
            'waba_id' => data_get($c->provider_metadata, 'waba_id'),
            'phone_number' => data_get($c->provider_metadata, 'phone_number'),
            'page_id' => data_get($c->provider_metadata, 'page_id'),
            'instagram_username' => data_get($c->provider_metadata, 'instagram_username'),
            'connection_method' => data_get($c->provider_metadata, 'connection_method'),
            'webhook_subscription_note' => data_get($c->provider_metadata, 'webhook_subscription_note')
                ?? data_get($c->provider_metadata, 'webhook_note'),
            'messaging_ready' => (bool) data_get($c->provider_metadata, 'messaging_ready', false),
        ])->all();

        $connecting = session('oauth_connecting_platform') === $entry['id']->value;

        return view('chatbot.setup', [
            'business' => $business,
            'platform' => $entry,
            'prerequisites' => $provider->prerequisites(),
            'provider_configured' => $provider->isConfigured(),
            'scopes' => $provider->scopes(),
            'manual_whatsapp_supported' => $entry['id'] === PlatformIdentifier::WhatsappBusiness,
            'webhook_inbound' => IntegrationRegistry::webhookInboundConfigured(),
            'meta_app_configured' => IntegrationRegistry::metaAppConfigured(),
            'oauth_live_enabled' => (bool) config('meta.oauth_live_enabled', false),
            'embedded_signup_ready' => $entry['id'] === PlatformIdentifier::WhatsappBusiness
                && $this->whatsAppEmbeddedSignup->isReady(),
            'embedded_signup' => $entry['id'] === PlatformIdentifier::WhatsappBusiness
                ? [
                    'app_id' => (string) config('meta.app_id'),
                    'config_id' => (string) config('meta.whatsapp.embedded_signup_config_id'),
                    'graph_version' => (string) config('meta.graph_version', 'v21.0'),
                    'complete_url' => route('chatbot.platforms.whatsapp.embedded-signup'),
                ]
                : null,
            'integration' => $this->controlCenter->platformSetupSummary($business, $entry['id'], $connecting)['integration'],
            'connections' => $safeConnections,
            'connecting' => $connecting,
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

    public function completeWhatsAppEmbeddedSignup(CompleteWhatsAppEmbeddedSignupRequest $request): RedirectResponse
    {
        $this->authorize('connect', PlatformConnection::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $setupRoute = route('chatbot.platforms.setup', PlatformIdentifier::WhatsappBusiness->value);

        try {
            $connection = $this->whatsAppEmbeddedSignup->complete($business, $request->signupAttributes());
        } catch (InvalidArgumentException|RuntimeException $exception) {
            return redirect()
                ->to($setupRoute)
                ->withErrors(['embedded_signup' => $exception->getMessage()]);
        }

        $message = 'WhatsApp Embedded Signup completed. The business token is stored encrypted for this business.';
        if (! $connection->webhook_subscribed) {
            $message .= ' Webhook app subscription did not complete — inbound delivery may need a manual Meta webhook/app subscription step.';
        }
        if (! (bool) data_get($connection->provider_metadata, 'phone_registered', false)
            && ! (bool) data_get($connection->provider_metadata, 'coexistence', false)) {
            $message .= ' Cloud API phone registration did not complete — messaging may stay blocked until the number is registered.';
        }
        $message .= ' As a Tech Provider, the customer must add a payment method in WhatsApp Manager before messaging can start.';

        return redirect()
            ->to($setupRoute)
            ->with('success', $message);
    }

    public function disconnect(Request $request, PlatformConnection $connection): RedirectResponse
    {
        $this->authorize('disconnect', $connection);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $platform = $connection->platform instanceof PlatformIdentifier
            ? $connection->platform->value
            : (string) $connection->platform;

        $confirmed = $request->boolean('confirm_disconnect');

        $unsubscribe = ['attempted' => false, 'unsubscribed' => false, 'note' => null];
        if ($confirmed && $connection->platform === PlatformIdentifier::WhatsappBusiness) {
            try {
                $unsubscribe = $this->whatsAppEmbeddedSignup->unsubscribeWebhooks($connection, $business);
            } catch (InvalidArgumentException $exception) {
                $redirect = IntegrationRegistry::find($platform) !== null
                    ? redirect()->route('chatbot.platforms.setup', $platform)
                    : redirect()->route('chatbot.index');

                return $redirect->withErrors(['connection' => $exception->getMessage()]);
            }
        } elseif ($confirmed && in_array($connection->platform, [
            PlatformIdentifier::FacebookMessenger,
            PlatformIdentifier::Instagram,
        ], true)) {
            try {
                $unsubscribe = $this->pageSubscriptions->unsubscribeIfUnused($connection, $business);
            } catch (InvalidArgumentException $exception) {
                $redirect = IntegrationRegistry::find($platform) !== null
                    ? redirect()->route('chatbot.platforms.setup', $platform)
                    : redirect()->route('chatbot.index');

                return $redirect->withErrors(['connection' => $exception->getMessage()]);
            }
        }

        try {
            $this->connections->disconnect($connection, $business, $confirmed);
        } catch (InvalidArgumentException $exception) {
            $redirect = IntegrationRegistry::find($platform) !== null
                ? redirect()->route('chatbot.platforms.setup', $platform)
                : redirect()->route('chatbot.index');

            return $redirect->withErrors(['connection' => $exception->getMessage()]);
        }

        $redirect = IntegrationRegistry::find($platform) !== null
            ? redirect()->route('chatbot.platforms.setup', $platform)
            : redirect()->route('chatbot.index');

        $success = 'Local credentials removed for this channel. Outbound dispatch is stopped. Conversation history is preserved.';
        if ($unsubscribe['unsubscribed'] && $connection->platform === PlatformIdentifier::WhatsappBusiness) {
            $success = 'WhatsApp webhook subscription removed and local credentials cleared. Outbound dispatch is stopped. Conversation history is preserved.';
        } elseif ($unsubscribe['unsubscribed']) {
            $success = 'Page webhook subscription removed and local credentials cleared. Outbound dispatch is stopped. Conversation history is preserved.';
        } elseif (($unsubscribe['attempted'] || filled($unsubscribe['note'])) && is_string($unsubscribe['note'])) {
            $success .= ' '.$unsubscribe['note'];
        } else {
            $success .= ' Remote Meta assets were not revoked.';
        }

        return $redirect->with('success', $success);
    }

    public function verify(PlatformConnection $connection): RedirectResponse
    {
        $this->authorize('manage', $connection);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $platform = $connection->platform instanceof PlatformIdentifier
            ? $connection->platform->value
            : (string) $connection->platform;

        try {
            $result = $this->verification->verify($connection, $business);
        } catch (InvalidArgumentException $exception) {
            return redirect()
                ->route('chatbot.platforms.setup', $platform)
                ->withErrors(['connection' => $exception->getMessage()]);
        }

        $redirect = redirect()->route('chatbot.platforms.setup', $platform);

        if ($result['ok']) {
            return $redirect->with('success', $result['message']);
        }

        return $redirect->withErrors(['connection' => $result['message']]);
    }
}

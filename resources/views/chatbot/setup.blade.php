@php
    use App\Domain\Chatbot\Enums\PlatformIdentifier;

    $isWhatsapp = $platform['id'] === PlatformIdentifier::WhatsappBusiness;
    $webhookInbound = $webhook_inbound ?? ['ready' => false, 'app_secret_configured' => false, 'verify_token_configured' => false, 'callback_path' => '/integrations/meta/webhook'];
    $callbackPath = $webhookInbound['callback_path'] ?? '/integrations/meta/webhook';
    $webhookReady = (bool) ($webhookInbound['ready'] ?? false);
    $metaAppConfigured = (bool) ($meta_app_configured ?? false);
    $oauthLiveEnabled = (bool) ($oauth_live_enabled ?? false);
    $oauthAvailable = (bool) ($platform['oauth_ready'] && $provider_configured);
    $embeddedSignupReady = (bool) ($embedded_signup_ready ?? false);
    $embeddedSignup = is_array($embedded_signup ?? null) ? $embedded_signup : null;
    $connecting = (bool) ($connecting ?? false);
    $canManage = auth()->user()->can('integrations.manage');

    $liveConnections = collect($connections)->filter(fn ($c) => $c['status'] !== 'disconnected');
    $hasConnectedAccount = collect($connections)->contains(fn ($c) => $c['is_successfully_connected']);
    $hasFormErrors = $errors->has('waba_id') || $errors->has('phone_number_id') || $errors->has('access_token') || $errors->has('manual_connect');
    $hasEmbeddedSignupErrors = $errors->has('embedded_signup') || $errors->has('code') || $errors->has('event');

    $setupStatus = match (true) {
        $connecting => ['Connecting…', 'info'],
        $hasConnectedAccount => ['Account connected', 'success'],
        $oauthAvailable => ['Ready to authorize', 'warning'],
        $isWhatsapp => ['Action needed', 'warning'],
        default => ['Setup required', 'info'],
    };

    $whatsappPlatform = \App\Domain\Chatbot\Support\IntegrationRegistry::find(PlatformIdentifier::WhatsappBusiness);
@endphp

<x-layout.app title="Chatbot setup">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="{{ $platform['label'] }} setup"
            description="Follow the steps below for {{ $business->name }}. Each status reflects saved state, not assumptions."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Chatbot', 'href' => route('chatbot.index')],
                ['label' => 'Setup'],
            ]"
        />

        <div
            class="space-y-6"
            x-data="{
                replaceToken() {
                    const panel = $refs.manual;
                    if (! panel) { return; }
                    panel.open = true;
                    panel.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    this.$nextTick(() => document.getElementById('access_token')?.focus());
                },
            }"
        >
            @if ($errors->has('oauth') || $errors->has('manual_connect') || $errors->has('embedded_signup') || $errors->has('connection'))
                <x-feedback.alert tone="danger" class="mb-2">
                    {{ $errors->first('oauth') ?: ($errors->first('embedded_signup') ?: ($errors->first('manual_connect') ?: $errors->first('connection'))) }}
                    Access tokens are never shown here after save.
                </x-feedback.alert>
            @endif

            @if ($errors->any() && ! $errors->has('oauth') && ! $errors->has('manual_connect') && ! $errors->has('embedded_signup') && ! $errors->has('connection'))
                <x-feedback.alert tone="danger" class="mb-2">
                    {{ $errors->first() }}
                </x-feedback.alert>
            @endif

            @if (session('success'))
                <x-feedback.alert tone="success" class="mb-2">{{ session('success') }}</x-feedback.alert>
            @endif

            {{-- Overview --}}
            <x-ui.card>
                <div class="flex items-start gap-3">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                        <x-ui.icon :name="$integration['icon']" class="h-5 w-5" />
                    </span>
                    <div class="min-w-0 flex-1 space-y-1">
                        <div class="flex flex-wrap items-center gap-2">
                            <h2 class="text-base font-semibold text-foreground">{{ $platform['label'] }}</h2>
                            <x-ui.badge :tone="$integration['tone']">{{ $integration['state_label'] }}</x-ui.badge>
                        </div>
                        <p class="text-helper">{{ $integration['enables'] }}</p>
                        <p class="text-sm text-foreground">{{ $integration['summary'] }}</p>
                    </div>
                </div>
                <x-chatbot.progress-bar
                    class="mt-4"
                    :percent="$integration['progress']['percent']"
                    :done="$integration['progress']['done']"
                    :total="$integration['progress']['total']"
                    :label="$platform['label'].' setup progress'"
                />
                <nav aria-label="Setup steps" class="mt-4">
                    <ol class="text-helper flex flex-wrap gap-x-4 gap-y-1">
                        <li><a class="text-primary-700 hover:underline" href="#prerequisites">1 Prerequisites</a></li>
                        <li><a class="text-primary-700 hover:underline" href="#meta-app">2 Meta app settings</a></li>
                        <li><a class="text-primary-700 hover:underline" href="#authorize">3 Account and assets</a></li>
                        <li><a class="text-primary-700 hover:underline" href="#webhook">4 Webhook</a></li>
                        <li><a class="text-primary-700 hover:underline" href="#verify">5 Readiness</a></li>
                    </ol>
                </nav>
            </x-ui.card>

            {{-- 1. Prerequisites --}}
            <x-chatbot.setup-step
                :number="1"
                title="Prerequisites"
                description="What must exist on the Meta side before a live connection can succeed."
                step-id="prerequisites"
            >
                <details class="group" @if (! $hasConnectedAccount) open @endif>
                    <summary class="text-label flex cursor-pointer list-none items-center gap-1 rounded-md py-1 text-primary-700 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 [&::-webkit-details-marker]:hidden">
                        <x-ui.icon name="chevron-right" class="h-4 w-4 transition-transform group-open:rotate-90" />
                        Official Meta configuration checklist
                    </summary>
                    <ul class="mt-3 list-disc space-y-2 pl-5 text-sm text-foreground">
                        @foreach ($prerequisites as $item)
                            <li>{{ $item }}</li>
                        @endforeach
                    </ul>
                </details>
            </x-chatbot.setup-step>

            {{-- 2. Meta app settings --}}
            <x-chatbot.setup-step
                :number="2"
                title="Meta app settings"
                description="Where Sellora and Meta must agree. Platform secrets stay on the server."
                step-id="meta-app"
                :badge="$isWhatsapp ? ($metaAppConfigured ? 'OAuth app configured' : 'OAuth app not configured') : 'Not managed here yet'"
                :tone="$isWhatsapp ? ($metaAppConfigured ? 'success' : 'neutral') : 'info'"
            >
                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="text-helper">Webhook callback path</dt>
                        <dd class="font-medium text-foreground"><code class="text-xs">{{ $callbackPath }}</code></dd>
                        <dd class="text-helper">Must be a public HTTPS URL in the Meta App Dashboard.</dd>
                    </div>
                    <div>
                        <dt class="text-helper">Sellora server Meta app (OAuth)</dt>
                        <dd class="font-medium text-foreground">{{ $metaAppConfigured ? 'Configured' : 'Not configured' }}</dd>
                        <dd class="text-helper">
                            @if ($isWhatsapp)
                                Manual connection does not need OAuth. Embedded Signup uses the Meta app ID and Login for Business configuration on this server.
                            @else
                                Does not enable {{ $platform['label'] }} by itself.
                            @endif
                        </dd>
                    </div>
                </dl>

                @if ($isWhatsapp)
                    <details class="group rounded-lg border border-border bg-secondary-50/60 p-3">
                        <summary class="text-label flex cursor-pointer list-none items-center gap-1 text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 [&::-webkit-details-marker]:hidden">
                            <x-ui.icon name="chevron-right" class="h-4 w-4 transition-transform group-open:rotate-90" />
                            Where to find your WhatsApp values
                        </summary>
                        <ul class="text-helper mt-2 list-disc space-y-1.5 pl-5">
                            <li>
                                <span class="text-foreground">WhatsApp Business Account ID (WABA ID)</span>
                                — Meta Business Suite → WhatsApp Accounts, or WhatsApp Manager / Developer App → WhatsApp → API Setup.
                            </li>
                            <li>
                                <span class="text-foreground">Phone Number ID</span>
                                — Meta Developer App → WhatsApp → API Setup (not the customer-facing phone number).
                            </li>
                            <li>
                                <span class="text-foreground">Access Token</span>
                                — Temporary token on API Setup for testing, or a System User permanent token with WhatsApp permissions for production.
                            </li>
                        </ul>
                        <p class="text-helper mt-2">
                            Do not enter Meta App Secret. That stays on the Sellora server for webhook signatures and is never shown to tenants.
                            Meta Business ID is not required for this form.
                        </p>
                    </details>
                @else
                    <p class="text-sm text-foreground">
                        {{ $platform['label'] }} uses its own Meta permissions (separate from WhatsApp).
                        @if (! $oauthAvailable)
                            Live authorization is not enabled on this server yet
                            (@if (! $metaAppConfigured) Meta app credentials missing @elseif (! $oauthLiveEnabled) META_OAUTH_LIVE_ENABLED is off @else platform OAuth flag is off @endif).
                        @else
                            When you authorize, Sellora requests only the scopes listed below and stores Page tokens encrypted for this business.
                        @endif
                    </p>
                @endif

                @if (count($scopes) > 0)
                    <p class="text-helper">
                        @if ($oauthAvailable)
                            Permissions requested during authorization:
                        @else
                            Permissions configured in Sellora for {{ $platform['label'] }} (not requested until authorization is enabled):
                        @endif
                        <span class="text-foreground">{{ implode(', ', $scopes) }}</span>
                    </p>
                @endif
            </x-chatbot.setup-step>

            {{-- 3. Authorize / select assets --}}
            <x-chatbot.setup-step
                :number="3"
                title="Connect account and select assets"
                description="Link the {{ $platform['label'] }} account Sellora should use for this business."
                step-id="authorize"
                :badge="$setupStatus[0]"
                :tone="$setupStatus[1]"
            >
                @if (! $canManage)
                    <p class="text-sm text-foreground">Only the business owner can connect or change this account.</p>
                @elseif ($isWhatsapp)
                    @if ($embeddedSignupReady && $embeddedSignup)
                        <div
                            id="embedded-signup"
                            class="space-y-3 rounded-lg border border-border p-4"
                            data-embedded-signup
                            data-app-id="{{ $embeddedSignup['app_id'] }}"
                            data-config-id="{{ $embeddedSignup['config_id'] }}"
                            data-graph-version="{{ $embeddedSignup['graph_version'] }}"
                            data-complete-url="{{ $embeddedSignup['complete_url'] }}"
                        >
                            <p class="text-sm font-semibold text-foreground">Connect with WhatsApp Embedded Signup</p>
                            <p class="text-helper">
                                Opens Meta’s official Embedded Signup v4 flow. Sellora exchanges the returned code on the server,
                                stores the business token encrypted, subscribes this app to the WhatsApp account webhooks, and
                                registers the phone number for Cloud API. Tokens are never shown after save.
                            </p>
                            <p class="text-helper" data-embedded-signup-status @if (! $hasEmbeddedSignupErrors) hidden @endif>
                                @if ($hasEmbeddedSignupErrors)
                                    {{ $errors->first('embedded_signup') ?: $errors->first() }}
                                @endif
                            </p>
                            <x-ui.button type="button" data-embedded-signup-launch>
                                {{ $hasConnectedAccount ? 'Reconnect with Embedded Signup' : 'Connect with Embedded Signup' }}
                            </x-ui.button>
                        </div>
                    @else
                        <p class="text-helper">
                            Embedded Signup is not enabled on this server. Use the manual connection below, or ask a platform operator to configure the Meta Embedded Signup settings.
                        </p>
                    @endif

                    <details x-ref="manual" id="manual-connect" class="group rounded-lg border border-border" @if (! $hasConnectedAccount || $hasFormErrors) open @endif>
                        <summary class="flex cursor-pointer list-none items-center justify-between gap-2 px-4 py-3 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 [&::-webkit-details-marker]:hidden">
                            <span>
                                <span class="block text-sm font-semibold text-foreground">Manual WhatsApp Cloud API connection</span>
                                <span class="text-helper block">
                                    Sellora verifies the values with the Graph API before saving. Connected is separate from webhook readiness and messaging health.
                                </span>
                            </span>
                            <x-ui.icon name="chevron-right" class="h-4 w-4 shrink-0 transition-transform group-open:rotate-90" />
                        </summary>

                        <form
                            method="post"
                            action="{{ route('chatbot.platforms.whatsapp.manual-connect') }}"
                            class="space-y-4 border-t border-border px-4 py-4"
                            autocomplete="off"
                        >
                            @csrf

                            <x-forms.form-field
                                label="WhatsApp Business Account ID (WABA ID)"
                                htmlFor="waba_id"
                                :required="true"
                                :error="$errors->first('waba_id')"
                                helperText="Numeric ID of the WABA that owns the phone number."
                            >
                                <x-forms.input
                                    name="waba_id"
                                    id="waba_id"
                                    type="text"
                                    inputmode="numeric"
                                    autocomplete="off"
                                    :value="old('waba_id')"
                                    :invalid="$errors->has('waba_id')"
                                    required
                                />
                            </x-forms.form-field>

                            <x-forms.form-field
                                label="Phone Number ID"
                                htmlFor="phone_number_id"
                                :required="true"
                                :error="$errors->first('phone_number_id')"
                                helperText="Cloud API Phone Number ID from Meta API Setup."
                            >
                                <x-forms.input
                                    name="phone_number_id"
                                    id="phone_number_id"
                                    type="text"
                                    inputmode="numeric"
                                    autocomplete="off"
                                    :value="old('phone_number_id')"
                                    :invalid="$errors->has('phone_number_id')"
                                    required
                                />
                            </x-forms.form-field>

                            <x-forms.form-field
                                label="Access Token"
                                htmlFor="access_token"
                                :required="true"
                                :error="$errors->first('access_token')"
                                helperText="Never displayed after save. Paste a new token to replace the stored one."
                            >
                                <x-forms.input
                                    name="access_token"
                                    id="access_token"
                                    type="password"
                                    autocomplete="new-password"
                                    value=""
                                    :invalid="$errors->has('access_token')"
                                    required
                                />
                            </x-forms.form-field>

                            <div class="flex flex-wrap gap-2 pt-1">
                                <x-ui.button type="submit">
                                    Verify and connect
                                </x-ui.button>
                                <x-ui.button href="{{ route('chatbot.index') }}" variant="secondary">
                                    Back to Chatbot Control Center
                                </x-ui.button>
                            </div>
                        </form>
                    </details>

                    @if ($oauthAvailable)
                        <div class="space-y-3 rounded-lg border border-border p-4">
                            <p class="text-sm font-semibold text-foreground">Or authorize with Meta (optional)</p>
                            <p class="text-helper">
                                Starts the official OAuth flow for {{ $platform['label'] }}. Tokens stay server-side and encrypted.
                                After Meta redirects back, Sellora validates a single-use OAuth state bound to this business, then stores only verified assets.
                            </p>
                            <form method="post" action="{{ route('integrations.meta.oauth.start', $platform['id']->value) }}">
                                @csrf
                                <x-ui.button type="submit" variant="secondary">
                                    Authorize with Meta
                                </x-ui.button>
                            </form>
                        </div>
                    @else
                        <p class="text-helper">
                            OAuth authorization is not live on this server. The manual connection above does not need it.
                        </p>
                    @endif
                @elseif ($oauthAvailable)
                    @if ($connecting)
                        <x-feedback.alert tone="info" class="mb-0">
                            Connecting — finish the Meta authorization dialog in the other window, or cancel and retry here.
                        </x-feedback.alert>
                    @endif

                    <div class="space-y-3 rounded-lg border border-border p-4">
                        <p class="text-sm font-semibold text-foreground">Authorize with Meta</p>
                        <p class="text-helper">
                            Starts the official Facebook Login flow for {{ $platform['label'] }}.
                            You will select an eligible {{ $platform['id'] === PlatformIdentifier::Instagram ? 'Instagram-linked Page' : 'Facebook Page' }}.
                            Tokens stay server-side and encrypted. Webhook registration is a separate step afterward.
                        </p>
                        <form method="post" action="{{ route('integrations.meta.oauth.start', $platform['id']->value) }}">
                            @csrf
                            <x-ui.button type="submit">
                                {{ $hasConnectedAccount ? 'Reauthorize with Meta' : 'Connect with Meta' }}
                            </x-ui.button>
                        </form>
                    </div>
                @else
                    {{-- Messenger / Instagram: OAuth not live. Never fake a connection. --}}
                    <div class="rounded-lg border border-info-border bg-info-bg p-4 text-info">
                        <div class="flex items-start gap-3">
                            <x-ui.icon name="info" class="mt-0.5 h-5 w-5 shrink-0" />
                            <div class="space-y-1">
                                <h3 class="text-sm font-semibold">Setup required</h3>
                                <p class="text-sm">
                                    {{ $platform['label'] }} authorization is not enabled on this server.
                                    No connection is created and nothing is shown as Connected until OAuth is enabled and completed.
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="space-y-2">
                        <p class="text-label">What you can do now</p>
                        <ul class="list-disc space-y-1.5 pl-5 text-sm text-foreground">
                            <li>Review the prerequisites in step 1 and keep {{ $platform['label'] }} permissions separate from WhatsApp.</li>
                            <li>Ask a platform operator to configure Meta app credentials and enable the OAuth feature flags when ready.</li>
                            @if ($whatsappPlatform !== null)
                                <li>Connect WhatsApp if needed — it validates shared Meta webhook plumbing.</li>
                            @endif
                        </ul>
                    </div>

                    <div class="flex flex-wrap gap-2">
                        @if ($whatsappPlatform !== null)
                            <x-ui.button href="{{ route('chatbot.platforms.setup', PlatformIdentifier::WhatsappBusiness->value) }}">
                                Set up WhatsApp
                            </x-ui.button>
                        @endif
                        <x-ui.button href="{{ route('chatbot.index') }}" variant="secondary">
                            Back to Chatbot Control Center
                        </x-ui.button>
                    </div>

                    <details class="group">
                        <summary class="text-label flex cursor-pointer list-none items-center gap-1 rounded-md py-1 text-primary-700 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 [&::-webkit-details-marker]:hidden">
                            <x-ui.icon name="chevron-right" class="h-4 w-4 transition-transform group-open:rotate-90" />
                            Technical note
                        </summary>
                        <p class="text-helper mt-2">{{ $platform['setup_note'] }}</p>
                    </details>
                @endif
            </x-chatbot.setup-step>

            {{-- 4. Webhook verification --}}
            <x-chatbot.setup-step
                :number="4"
                title="Webhook verification"
                description="Meta can only deliver customer messages if the server can verify them."
                step-id="webhook"
                :badge="$webhookReady ? 'Server ready' : 'Server not ready'"
                :tone="$webhookReady ? 'success' : 'danger'"
            >
                <h3 class="text-label">Inbound webhook readiness (platform)</h3>
                <p class="text-helper -mt-2">
                    Server-side Meta App Secret and verify token are required before Meta can deliver customer messages to Sellora. These are not tenant form fields.
                </p>

                @if ($webhookReady)
                    <x-feedback.alert tone="success" class="mb-0">
                        Webhook signature verification and GET challenge token are configured on this server.
                        Callback path: {{ $callbackPath }}.
                        The callback URL must still be a public HTTPS URL in the Meta App Dashboard, and a queue worker must process inbound jobs.
                    </x-feedback.alert>
                @else
                    <x-feedback.alert tone="danger" class="mb-0">
                        Inbound {{ $isWhatsapp ? 'WhatsApp' : 'Meta' }} webhooks will be rejected until platform operators set
                        @if (! ($webhookInbound['app_secret_configured'] ?? false))
                            <span class="font-medium">META_APP_SECRET</span>
                        @endif
                        @if (! ($webhookInbound['app_secret_configured'] ?? false) && ! ($webhookInbound['verify_token_configured'] ?? false))
                            and
                        @endif
                        @if (! ($webhookInbound['verify_token_configured'] ?? false))
                            <span class="font-medium">META_WEBHOOK_VERIFY_TOKEN</span>
                        @endif
                        on the Sellora server, then configure
                        <code class="text-xs">{{ $callbackPath }}</code>
                        as a public HTTPS callback in Meta Developers{{ $isWhatsapp ? ' → WhatsApp → Configuration' : '' }}.
                        @if ($isWhatsapp)
                            A connected Phone Number ID alone cannot receive chatbot replies without this.
                        @endif
                    </x-feedback.alert>
                @endif

                @if (! $isWhatsapp)
                    <p class="text-helper">
                        This only reports server-side signature and verify-token configuration. A {{ $platform['label'] }} webhook subscription is not confirmed by it.
                    </p>
                @endif

                @if ($isWhatsapp && $liveConnections->isNotEmpty())
                    <ul class="space-y-1.5 text-sm">
                        @foreach ($liveConnections as $connection)
                            <li class="flex flex-wrap items-center gap-2">
                                <x-ui.icon :name="$connection['webhook_subscribed'] ? 'check-circle' : 'alert-circle'" class="h-4 w-4 {{ $connection['webhook_subscribed'] ? 'text-success' : 'text-warning' }}" />
                                <span class="text-foreground">{{ $connection['display_name'] ?: 'Unnamed account' }}:</span>
                                <span class="text-muted">
                                    {{ $connection['webhook_subscribed'] ? 'webhook subscription confirmed' : 'webhook subscription not confirmed' }}
                                </span>
                            </li>
                            @if (! empty($connection['webhook_subscription_note']) && ! $connection['webhook_subscribed'])
                                <li class="text-helper pl-6">{{ $connection['webhook_subscription_note'] }}</li>
                            @endif
                        @endforeach
                    </ul>
                @endif
            </x-chatbot.setup-step>

            {{-- 5. Readiness summary --}}
            <x-chatbot.setup-step
                :number="5"
                title="Readiness summary"
                description="Based on saved connections and recorded message evidence only."
                step-id="verify"
                :badge="$integration['state_label']"
                :tone="$integration['tone']"
            >
                <x-chatbot.step-list :steps="$integration['steps']" />

                @if (count($integration['missing']) > 0)
                    <div class="rounded-lg border border-border bg-secondary-50/60 p-3">
                        <p class="text-label">Still missing</p>
                        <ul class="text-helper mt-1 list-disc space-y-0.5 pl-4">
                            @foreach ($integration['missing'] as $item)
                                <li>{{ $item }}</li>
                            @endforeach
                        </ul>
                    </div>
                @else
                    <p class="text-sm text-foreground">Every check has supporting evidence. Provider accepted still does not mean delivered.</p>
                @endif

                <div id="connection" class="scroll-mt-24 border-t border-border pt-4">
                    <h3 class="text-label">Connection status</h3>
                    <p class="text-helper mt-0.5">
                        Verified connections for this business only. Credentials are never displayed. Connected ≠ webhook ready ≠ operational messaging health.
                    </p>

                    @if (count($connections) === 0)
                        <div class="mt-3">
                            <x-feedback.empty-state
                                title="No accounts connected"
                                description="No persisted platform connection exists for this provider on this business."
                            />
                        </div>
                    @else
                        <div class="mt-2 space-y-3">
                            @foreach ($connections as $connection)
                                <div class="flex flex-col gap-3 border-b border-border py-3 last:border-0 sm:flex-row sm:items-center sm:justify-between">
                                    <div class="space-y-1">
                                        <p class="font-medium text-foreground">
                                            {{ $connection['display_name'] ?: 'Unnamed account' }}
                                        </p>
                                        <p class="text-helper">
                                            {{ $isWhatsapp ? 'Phone Number ID' : ($platform['id'] === PlatformIdentifier::Instagram ? 'Instagram account ID' : 'Page ID') }}:
                                            {{ $connection['external_account_id'] ?: '—' }}
                                            @if (! empty($connection['waba_id']))
                                                · WABA: {{ $connection['waba_id'] }}
                                            @endif
                                            @if (! empty($connection['phone_number']))
                                                · {{ $connection['phone_number'] }}
                                            @endif
                                            @if (! empty($connection['page_id']) && ! $isWhatsapp)
                                                · Page: {{ $connection['page_id'] }}
                                            @endif
                                            @if (! empty($connection['instagram_username']))
                                                · @{{ $connection['instagram_username'] }}
                                            @endif
                                        </p>
                                        <p class="text-helper">
                                            {{ $connection['status_label'] }}
                                            · outbound {{ $connection['outbound_enabled'] ? 'enabled' : 'stopped' }}
                                            · webhook {{ $connection['webhook_subscribed'] ? 'subscribed' : 'not confirmed' }}
                                            @if (! empty($connection['verification_status']))
                                                · verification {{ str_replace('_', ' ', $connection['verification_status']) }}
                                            @endif
                                            @if (! empty($connection['last_verified_at']))
                                                · last verified {{ \Illuminate\Support\Carbon::parse($connection['last_verified_at'])->timezone('Asia/Colombo')->format('Y-m-d H:i T') }}
                                            @endif
                                            @if (! empty($connection['connection_method']))
                                                · {{ $connection['connection_method'] }}
                                            @endif
                                        </p>
                                        @if (! empty($connection['last_error_category']))
                                            <p class="text-sm text-danger">Last error category: {{ $connection['last_error_category'] }}</p>
                                        @endif
                                    </div>
                                    <div class="flex flex-wrap gap-2">
                                        @if ($canManage && $connection['status'] !== 'disconnected')
                                            <form method="post" action="{{ route('chatbot.connections.verify', $connection['id']) }}">
                                                @csrf
                                                <x-ui.button type="submit" variant="secondary" size="sm">
                                                    Verify connection
                                                </x-ui.button>
                                            </form>
                                            <form
                                                method="post"
                                                action="{{ route('chatbot.connections.disconnect', $connection['id']) }}"
                                                onsubmit="return confirm('{{ $isWhatsapp ? 'Disconnect removes local credentials, stops outbound sending, and unsubscribes this app from the WhatsApp account webhooks. Conversation history is kept. Continue?' : 'Disconnect removes local credentials for this channel only. Remote Meta assets are not deleted. Conversation history is kept. Continue?' }}')"
                                            >
                                                @csrf
                                                <input type="hidden" name="confirm_disconnect" value="1">
                                                <x-ui.button type="submit" variant="secondary" size="sm">
                                                    Disconnect
                                                </x-ui.button>
                                            </form>
                                        @endif
                                        @if ($canManage && $isWhatsapp)
                                            <x-ui.button href="#manual-connect" variant="ghost" size="sm" x-on:click.prevent="replaceToken()">
                                                Replace token
                                            </x-ui.button>
                                        @elseif ($canManage && $oauthAvailable)
                                            <form method="post" action="{{ route('integrations.meta.oauth.start', $platform['id']->value) }}">
                                                @csrf
                                                <x-ui.button type="submit" variant="ghost" size="sm">
                                                    Reconnect
                                                </x-ui.button>
                                            </form>
                                        @endif
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                </div>

                <div class="flex flex-wrap gap-2">
                    <x-ui.button href="{{ route('chatbot.index') }}" variant="secondary">
                        Back to Chatbot Control Center
                    </x-ui.button>
                </div>
            </x-chatbot.setup-step>
        </div>
    </x-layout.content-container>
    @if ($isWhatsapp && $canManage && $embeddedSignupReady && $embeddedSignup)
        @push('scripts')
            <script>
                (function () {
                    const root = document.querySelector('[data-embedded-signup]');
                    const launch = document.querySelector('[data-embedded-signup-launch]');
                    const statusEl = document.querySelector('[data-embedded-signup-status]');
                    if (! root || ! launch) {
                        return;
                    }

                    const completeUrl = root.getAttribute('data-complete-url');
                    const appId = root.getAttribute('data-app-id');
                    const configId = root.getAttribute('data-config-id');
                    const graphVersion = root.getAttribute('data-graph-version');
                    let sessionInfo = null;
                    let authCode = null;
                    let submitting = false;

                    function csrfToken() {
                        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
                    }

                    function setStatus(message) {
                        if (! statusEl) {
                            return;
                        }
                        statusEl.hidden = ! message;
                        statusEl.textContent = message || '';
                    }

                    function maybeComplete() {
                        if (submitting || ! authCode || ! sessionInfo) {
                            return;
                        }
                        if (! sessionInfo.waba_id || ! sessionInfo.phone_number_id || ! sessionInfo.event) {
                            setStatus('Embedded Signup finished without a WABA ID or Phone Number ID. Try again.');
                            return;
                        }

                        submitting = true;
                        setStatus('Saving the WhatsApp connection…');

                        const form = document.createElement('form');
                        form.method = 'POST';
                        form.action = completeUrl;
                        form.style.display = 'none';

                        const fields = {
                            _token: csrfToken(),
                            code: authCode,
                            waba_id: sessionInfo.waba_id,
                            phone_number_id: sessionInfo.phone_number_id,
                            event: sessionInfo.event,
                        };

                        Object.entries(fields).forEach(([name, value]) => {
                            const input = document.createElement('input');
                            input.type = 'hidden';
                            input.name = name;
                            input.value = value;
                            form.appendChild(input);
                        });

                        document.body.appendChild(form);
                        form.submit();
                    }

                    window.addEventListener('message', (event) => {
                        if (typeof event.origin !== 'string' || ! event.origin.endsWith('facebook.com')) {
                            return;
                        }
                        try {
                            const data = typeof event.data === 'string' ? JSON.parse(event.data) : event.data;
                            if (! data || data.type !== 'WA_EMBEDDED_SIGNUP') {
                                return;
                            }
                            if (data.event === 'CANCEL') {
                                setStatus('Embedded Signup was cancelled before it finished.');
                                return;
                            }
                            if (data.event === 'ERROR') {
                                setStatus(data.data?.error_message || 'Embedded Signup reported an error. Try again.');
                                return;
                            }
                            if (data.event === 'FINISH' || data.event === 'FINISH_WHATSAPP_BUSINESS_APP_ONBOARDING') {
                                sessionInfo = {
                                    waba_id: data.data?.waba_id,
                                    phone_number_id: data.data?.phone_number_id,
                                    event: data.event,
                                };
                                maybeComplete();
                            }
                        } catch (error) {
                            // Ignore non-JSON messages from the Meta window.
                        }
                    });

                    function launchSignup() {
                        if (! window.FB) {
                            setStatus('The Meta SDK is still loading. Try again in a moment.');
                            return;
                        }
                        sessionInfo = null;
                        authCode = null;
                        submitting = false;
                        setStatus('Complete the Meta window to connect WhatsApp.');
                        window.FB.login(function (response) {
                            if (response?.authResponse?.code) {
                                authCode = response.authResponse.code;
                                maybeComplete();
                                return;
                            }
                            setStatus('Meta did not return an authorization code. Finish the flow and try again.');
                        }, {
                            config_id: configId,
                            response_type: 'code',
                            override_default_response_type: true,
                            extras: { setup: {} },
                        });
                    }

                    window.fbAsyncInit = function () {
                        window.FB.init({
                            appId: appId,
                            autoLogAppEvents: true,
                            xfbml: true,
                            version: graphVersion,
                        });
                    };

                    launch.addEventListener('click', launchSignup);

                    if (! document.getElementById('facebook-jssdk')) {
                        const script = document.createElement('script');
                        script.id = 'facebook-jssdk';
                        script.async = true;
                        script.defer = true;
                        script.crossOrigin = 'anonymous';
                        script.src = 'https://connect.facebook.net/en_US/sdk.js';
                        document.body.appendChild(script);
                    }
                })();
            </script>
        @endpush
    @endif
</x-layout.app>

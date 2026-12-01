<x-layout.app title="Chatbot setup">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="{{ $platform['label'] }} setup"
            description="Connect this messaging platform for {{ $business->name }}."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Chatbot', 'href' => route('chatbot.index')],
                ['label' => 'Setup'],
            ]"
        />

        <div class="space-y-6">
            @if ($errors->has('oauth') || $errors->has('manual_connect') || $errors->has('connection'))
                <x-feedback.alert tone="danger" class="mb-2">
                    {{ $errors->first('oauth') ?: ($errors->first('manual_connect') ?: $errors->first('connection')) }}
                    Access tokens are never shown here after save.
                </x-feedback.alert>
            @endif

            @if ($errors->any() && ! $errors->has('oauth') && ! $errors->has('manual_connect') && ! $errors->has('connection'))
                <x-feedback.alert tone="danger" class="mb-2">
                    {{ $errors->first() }}
                </x-feedback.alert>
            @endif

            @if (session('success'))
                <x-feedback.alert tone="success" class="mb-2">{{ session('success') }}</x-feedback.alert>
            @endif

            <x-ui.card>
                <x-forms.form-section
                    title="Prerequisites"
                    description="Official Meta configuration required before a live connection can succeed."
                >
                    <ul class="list-disc space-y-2 pl-5 text-sm text-foreground">
                        @foreach ($prerequisites as $item)
                            <li>{{ $item }}</li>
                        @endforeach
                    </ul>
                </x-forms.form-section>
            </x-ui.card>

            @if ($manual_whatsapp_supported ?? false)
                @php($webhookInbound = $webhook_inbound ?? ['ready' => false, 'app_secret_configured' => false, 'verify_token_configured' => false, 'callback_path' => '/integrations/meta/webhook'])
                <x-ui.card>
                    <x-forms.form-section
                        title="Inbound webhook readiness (platform)"
                        description="Server-side Meta App Secret and verify token are required before Meta can deliver customer messages to Sellora. These are not tenant form fields."
                    >
                        @if ($webhookInbound['ready'] ?? false)
                            <x-feedback.alert tone="success" class="mb-0">
                                Webhook signature verification and GET challenge token are configured on this server.
                                Callback path: {{ $webhookInbound['callback_path'] ?? '/integrations/meta/webhook' }}.
                                The callback URL must still be a public HTTPS URL in the Meta App Dashboard, and a queue worker must process inbound jobs.
                            </x-feedback.alert>
                        @else
                            <x-feedback.alert tone="danger" class="mb-0">
                                Inbound WhatsApp webhooks will be rejected until platform operators set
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
                                <code class="text-xs">{{ $webhookInbound['callback_path'] ?? '/integrations/meta/webhook' }}</code>
                                as a public HTTPS callback in Meta Developers → WhatsApp → Configuration.
                                A connected Phone Number ID alone cannot receive chatbot replies without this.
                            </x-feedback.alert>
                        @endif
                    </x-forms.form-section>
                </x-ui.card>

                <x-ui.card>
                    <x-forms.form-section
                        title="Manual WhatsApp Cloud API connection"
                        description="Paste identifiers from Meta. Sellora verifies them with the Graph API before saving. Connected status is separate from webhook readiness and end-to-end messaging health."
                    >
                        <div class="mb-5 space-y-2 rounded-lg border border-border bg-secondary-50/60 p-4 text-sm text-foreground">
                            <p class="font-medium">Where to find these values</p>
                            <ul class="list-disc space-y-1.5 pl-5 text-helper">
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
                            <p class="text-helper">
                                Do not enter Meta App Secret. That stays on the Sellora server for webhook signatures and is never shown to tenants.
                                Meta Business ID is not required for this form.
                            </p>
                        </div>

                        <form
                            method="post"
                            action="{{ route('chatbot.platforms.whatsapp.manual-connect') }}"
                            class="space-y-4"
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
                    </x-forms.form-section>
                </x-ui.card>
            @endif

            <x-ui.card>
                @if ($platform['oauth_ready'] && $provider_configured)
                    <x-forms.form-section
                        title="Authorize with Meta (optional)"
                        description="Starts the official OAuth flow for {{ $platform['label'] }}. Tokens stay server-side and encrypted. Manual connection above does not require this."
                    >
                        <div class="space-y-4">
                            @if (count($scopes) > 0)
                                <p class="text-helper">
                                    Requested permissions:
                                    <span class="text-foreground">{{ implode(', ', $scopes) }}</span>
                                </p>
                            @endif

                            <form method="post" action="{{ route('integrations.meta.oauth.start', $platform['id']->value) }}">
                                @csrf
                                <x-ui.button type="submit">
                                    Authorize with Meta
                                </x-ui.button>
                            </form>

                            <p class="text-helper">
                                After Meta redirects back, Sellora validates a single-use OAuth state bound to this business, then stores only verified assets.
                            </p>
                        </div>
                    </x-forms.form-section>
                @elseif (! ($manual_whatsapp_supported ?? false))
                    <x-feedback.empty-state
                        title="Setup not configured"
                        description="{{ $platform['setup_note'] }} No OAuth flow, webhook subscription, or provider tokens are created from this screen until server credentials are present."
                    >
                        <x-slot:action>
                            <x-ui.button href="{{ route('chatbot.index') }}" variant="secondary">
                                Back to Chatbot Control Center
                            </x-ui.button>
                        </x-slot:action>
                    </x-feedback.empty-state>
                @else
                    <x-forms.form-section
                        title="OAuth authorization"
                        description="{{ $platform['setup_note'] }}"
                    >
                        <p class="text-helper">
                            Manual Cloud API connection is available above. OAuth Embedded Signup is not required for this path.
                        </p>
                    </x-forms.form-section>
                @endif
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section
                    title="Connection status"
                    description="Verified connections for this business only. Credentials are never displayed. Connected ≠ webhook ready ≠ operational messaging health."
                >
                    @if (count($connections) === 0)
                        <x-feedback.empty-state
                            title="No accounts connected"
                            description="No persisted platform connection exists for this provider on this business."
                        />
                    @else
                        <div class="space-y-3">
                            @foreach ($connections as $connection)
                                <div class="flex flex-col gap-3 border-b border-border py-3 last:border-0 sm:flex-row sm:items-center sm:justify-between">
                                    <div class="space-y-1">
                                        <p class="font-medium text-foreground">
                                            {{ $connection['display_name'] ?: 'Unnamed account' }}
                                        </p>
                                        <p class="text-helper">
                                            Phone Number ID: {{ $connection['external_account_id'] ?: '—' }}
                                            @if (! empty($connection['waba_id']))
                                                · WABA: {{ $connection['waba_id'] }}
                                            @endif
                                            @if (! empty($connection['phone_number']))
                                                · {{ $connection['phone_number'] }}
                                            @endif
                                        </p>
                                        <p class="text-helper">
                                            {{ $connection['status_label'] }}
                                            · outbound {{ $connection['outbound_enabled'] ? 'enabled' : 'stopped' }}
                                            · webhook {{ $connection['webhook_subscribed'] ? 'subscribed' : 'not confirmed' }}
                                            @if (! empty($connection['connection_method']))
                                                · {{ $connection['connection_method'] }}
                                            @endif
                                        </p>
                                        @if (! empty($connection['webhook_subscription_note']) && ! $connection['webhook_subscribed'])
                                            <p class="text-helper">{{ $connection['webhook_subscription_note'] }}</p>
                                        @endif
                                    </div>
                                    <div class="flex flex-wrap gap-2">
                                        @if ($connection['status'] !== 'disconnected')
                                            <form method="post" action="{{ route('chatbot.connections.disconnect', $connection['id']) }}">
                                                @csrf
                                                <x-ui.button type="submit" variant="secondary" size="sm">
                                                    Disconnect
                                                </x-ui.button>
                                            </form>
                                        @endif
                                        @if ($manual_whatsapp_supported ?? false)
                                            <x-ui.button href="#access_token" variant="ghost" size="sm">
                                                Replace token
                                            </x-ui.button>
                                        @elseif ($platform['oauth_ready'] && $provider_configured)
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
                </x-forms.form-section>
            </x-ui.card>
        </div>
    </x-layout.content-container>
</x-layout.app>

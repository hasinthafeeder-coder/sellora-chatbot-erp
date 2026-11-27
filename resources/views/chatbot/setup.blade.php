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
            @if ($errors->has('oauth'))
                <x-feedback.alert tone="danger" class="mb-2">
                    {{ $errors->first('oauth') }}
                    You can retry authorization after fixing the issue. No access tokens are shown here.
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

            <x-ui.card>
                @if ($platform['oauth_ready'] && $provider_configured)
                    <x-forms.form-section
                        title="Authorize with Meta"
                        description="Starts the official OAuth flow for {{ $platform['label'] }}. Tokens stay server-side and encrypted."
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
                @else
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
                @endif
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section
                    title="Connection status"
                    description="Verified connections for this business only. Credentials are never displayed."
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
                                            {{ $connection['external_account_id'] ?: 'No external account id' }}
                                            · {{ $connection['status_label'] }}
                                            · outbound {{ $connection['outbound_enabled'] ? 'enabled' : 'stopped' }}
                                        </p>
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
                                        @if ($platform['oauth_ready'] && $provider_configured)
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

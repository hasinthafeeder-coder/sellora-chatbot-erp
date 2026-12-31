<x-layout.app title="Commerce sync">
    <x-layout.content-container>
        <x-layout.page-header
            title="Shopify & WooCommerce"
            description="Connect stores securely. Catalog price/availability can sync into BizBot; inventory remains owned by the inventory domain."
            :breadcrumbs="[
                ['label' => 'Integrations', 'href' => \App\Support\Workspace\Navigation::routeAvailable('integrations.feeder.show') ? route('integrations.feeder.show') : null],
                ['label' => 'Commerce sync'],
            ]"
        />

        <x-feedback.alert tone="info" class="mb-6" title="Credentials required">
            Live pulls call the remote Admin/REST APIs. Without valid tokens, connection can still be saved but import will report the provider error honestly.
        </x-feedback.alert>

        <div class="grid gap-8 lg:grid-cols-2">
            @foreach ([
                ['key' => 'shopify', 'label' => 'Shopify', 'connection' => $shopify, 'token' => true],
                ['key' => 'woocommerce', 'label' => 'WooCommerce', 'connection' => $woocommerce, 'token' => false],
            ] as $provider)
                <x-ui.card>
                    <div class="space-y-4 p-4">
                        <div>
                            <h2 class="text-lg font-semibold">{{ $provider['label'] }}</h2>
                            <p class="text-sm text-muted-foreground">
                                Status:
                                {{ $provider['connection']?->status ?? 'disconnected' }}
                                @if ($provider['connection']?->last_sync_at)
                                    · Last sync {{ $provider['connection']->last_sync_at }}
                                @endif
                            </p>
                            @if ($provider['connection']?->last_error)
                                <p class="mt-2 text-sm text-danger" role="alert">{{ $provider['connection']->last_error }}</p>
                            @endif
                        </div>

                        @can('integrations.manage')
                        <form method="post" action="{{ route('integrations.commerce.connect') }}" class="space-y-3">
                            @csrf
                            <input type="hidden" name="provider" value="{{ $provider['key'] }}" />
                            <div>
                                <label class="text-label" for="shop_domain_{{ $provider['key'] }}">Shop domain</label>
                                <x-forms.input
                                    id="shop_domain_{{ $provider['key'] }}"
                                    name="shop_domain"
                                    :value="old('shop_domain', $provider['connection']?->shop_domain)"
                                    placeholder="example.myshopify.com"
                                />
                            </div>
                            @if ($provider['token'])
                                <div>
                                    <label class="text-label" for="access_token_{{ $provider['key'] }}">Admin API access token</label>
                                    <x-forms.input id="access_token_{{ $provider['key'] }}" name="access_token" type="password" autocomplete="off" />
                                </div>
                            @else
                                <div>
                                    <label class="text-label" for="consumer_key_{{ $provider['key'] }}">Consumer key</label>
                                    <x-forms.input id="consumer_key_{{ $provider['key'] }}" name="consumer_key" type="password" autocomplete="off" />
                                </div>
                                <div>
                                    <label class="text-label" for="consumer_secret_{{ $provider['key'] }}">Consumer secret</label>
                                    <x-forms.input id="consumer_secret_{{ $provider['key'] }}" name="consumer_secret" type="password" autocomplete="off" />
                                </div>
                            @endif
                            <x-ui.button type="submit">Connect {{ $provider['label'] }}</x-ui.button>
                        </form>

                        @if ($provider['connection'] && $provider['connection']->status === 'connected')
                            <div class="flex flex-wrap gap-2">
                                <form method="post" action="{{ route('integrations.commerce.pull') }}">
                                    @csrf
                                    <input type="hidden" name="provider" value="{{ $provider['key'] }}" />
                                    <x-ui.button type="submit" variant="secondary">Pull products</x-ui.button>
                                </form>
                                <form method="post" action="{{ route('integrations.commerce.disconnect') }}">
                                    @csrf
                                    <input type="hidden" name="provider" value="{{ $provider['key'] }}" />
                                    <x-ui.button type="submit" variant="danger">Disconnect</x-ui.button>
                                </form>
                            </div>
                        @endif
                        @else
                            <p class="text-sm text-muted-foreground">Only the business owner can connect or change this store.</p>
                        @endcan
                    </div>
                </x-ui.card>
            @endforeach
        </div>
    </x-layout.content-container>
</x-layout.app>

<x-layout.app title="Meta Ads">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Meta Ads attribution & spend"
            description="Observed WhatsApp referral attribution plus synchronized Marketing API spend. ROAS is calculated only when both sides exist."
            :breadcrumbs="[
                ['label' => 'Reports', 'href' => route('reports')],
                ['label' => 'Meta Ads'],
            ]"
        />

        @php
            $spend = $roasReport['spend'] ?? [];
            $roas = $roasReport['roas'] ?? [];
            $canManage = auth()->user()->can('integrations.manage');
        @endphp

        <x-feedback.alert tone="info" class="mb-6" title="Honesty rules">
            Missing spend never becomes zero. Inferred attribution is excluded from ROAS. Refunds/cancellations are not modelled yet.
        </x-feedback.alert>

        <div class="mb-8 grid gap-4 sm:grid-cols-3">
            <x-ui.card class="p-4">
                <p class="text-label">Observed attributed revenue</p>
                <p class="mt-2 text-xl font-semibold">{{ $currency }} {{ $roasReport['attribution']['observed_revenue_total'] ?? '0.00' }}</p>
            </x-ui.card>
            <x-ui.card class="p-4">
                <p class="text-label">Synchronized spend</p>
                @if (!empty($spend['available']))
                    <p class="mt-2 text-xl font-semibold">{{ $currency }} {{ $spend['spend_total'] }}</p>
                @else
                    <p class="mt-2 text-sm text-muted-foreground">{{ $spend['reason'] ?? 'Unavailable' }}</p>
                @endif
            </x-ui.card>
            <x-ui.card class="p-4">
                <p class="text-label">ROAS</p>
                @if (!empty($roas['available']))
                    <p class="mt-2 text-xl font-semibold">{{ $roas['value'] }}</p>
                @else
                    <p class="mt-2 text-sm text-muted-foreground">{{ $roas['reason'] ?? 'Unavailable' }}</p>
                @endif
            </x-ui.card>
        </div>

        <x-ui.card class="mb-8">
            <div class="space-y-4 p-4">
                <h2 class="text-lg font-semibold">Marketing API connection</h2>
                <p class="text-sm text-muted-foreground">
                    Status: {{ $connection?->status ?? 'disconnected' }}
                    @if ($connection?->ad_account_id)
                        · {{ $connection->ad_account_id }}
                    @endif
                    @if ($connection?->last_sync_at)
                        · Last sync {{ $connection->last_sync_at }}
                    @endif
                </p>
                @if ($connection?->last_error)
                    <p class="text-sm text-danger" role="alert">{{ $connection->last_error }}</p>
                @endif

                @if ($canManage)
                <form method="post" action="{{ route('integrations.meta-ads.connect') }}" class="space-y-3">
                    @csrf
                    <div>
                        <label class="text-label" for="ad_account_id">Ad account id</label>
                        <x-forms.input id="ad_account_id" name="ad_account_id" :value="old('ad_account_id', $connection?->ad_account_id)" placeholder="act_123456789" />
                        @error('ad_account_id')
                            <p class="mt-1 text-sm text-danger">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label class="text-label" for="ad_account_name">Ad account name (optional)</label>
                        <x-forms.input id="ad_account_name" name="ad_account_name" :value="old('ad_account_name', $connection?->ad_account_name)" />
                    </div>
                    <div>
                        <label class="text-label" for="access_token">Marketing API access token</label>
                        <x-forms.input id="access_token" name="access_token" type="password" autocomplete="off" />
                    </div>
                    <x-ui.button type="submit">Connect</x-ui.button>
                </form>
                @else
                    <p class="text-sm text-muted-foreground">Only the business owner can connect or change this account.</p>
                @endif

                @if ($canManage && $connection && $connection->status === 'connected')
                    <div class="flex flex-wrap gap-2">
                        <form method="post" action="{{ route('integrations.meta-ads.sync') }}">
                            @csrf
                            <x-ui.button type="submit" variant="secondary">Sync spend now</x-ui.button>
                        </form>
                        <form method="post" action="{{ route('integrations.meta-ads.disconnect') }}">
                            @csrf
                            <x-ui.button type="submit" variant="danger">Disconnect</x-ui.button>
                        </form>
                    </div>
                @endif
            </div>
        </x-ui.card>

        @php
            $capiCounts = $conversions['counts'] ?? [];
        @endphp
        <x-ui.card class="mb-8">
            <div class="space-y-4 p-4">
                <h2 class="text-lg font-semibold">Delivered-order conversions (Conversions API)</h2>
                <p class="text-sm text-muted-foreground">
                    Sends a Purchase event to your own Meta dataset when an order from a click-to-WhatsApp ad is delivered.
                    Only the order value, currency, internal order number and Meta's ad click id are shared — no names, phone numbers or addresses.
                    A sent event means Meta accepted it; it does not guarantee attribution or campaign optimisation.
                </p>

                @unless ($conversions['platform_enabled'] ?? false)
                    <x-feedback.alert tone="info" title="Not active on this platform yet">
                        Sellora has not switched on Conversions API sending. Events for opted-in businesses are kept and held until it is.
                    </x-feedback.alert>
                @endunless

                @error('capi')
                    <p class="text-sm text-danger" role="alert">{{ $message }}</p>
                @enderror
                @if ($connection?->capi_last_error)
                    <p class="text-sm text-danger" role="alert">{{ $connection->capi_last_error }}</p>
                @endif

                <p class="text-sm text-muted-foreground">
                    Status: {{ $connection?->capi_enabled ? 'on' : 'off' }}
                    · Dataset: {{ $connection?->capi_dataset_id ?: 'not set' }}
                    · {{ $connection?->capi_dataset_verified_at ? 'verified '.$connection->capi_dataset_verified_at : 'not verified' }}
                </p>

                @if ($connection && $canManage)
                    <form method="post" action="{{ route('integrations.meta-ads.conversions.dataset') }}" class="space-y-3">
                        @csrf
                        <div>
                            <label class="text-label" for="capi_dataset_id">Dataset ID</label>
                            <x-forms.input id="capi_dataset_id" name="capi_dataset_id" :value="old('capi_dataset_id', $connection->capi_dataset_id)" placeholder="Dataset linked to your WhatsApp Business Account" />
                            @error('capi_dataset_id')
                                <p class="mt-1 text-sm text-danger">{{ $message }}</p>
                            @enderror
                        </div>
                        <x-ui.button type="submit" variant="secondary">Save dataset</x-ui.button>
                    </form>

                    <div class="flex flex-wrap gap-2">
                        <form method="post" action="{{ route('integrations.meta-ads.conversions.verify') }}">
                            @csrf
                            <x-ui.button type="submit" variant="secondary">Verify dataset</x-ui.button>
                        </form>
                        @if ($connection->capi_enabled)
                            <form method="post" action="{{ route('integrations.meta-ads.conversions.disable') }}">
                                @csrf
                                <x-ui.button type="submit" variant="danger">Turn off conversion events</x-ui.button>
                            </form>
                        @endif
                    </div>

                    @if (! $connection->capi_enabled && $connection->capi_dataset_verified_at)
                        <form method="post" action="{{ route('integrations.meta-ads.conversions.enable') }}" class="space-y-3">
                            @csrf
                            <x-forms.checkbox
                                id="capi_attestation"
                                name="capi_attestation"
                                value="1"
                                label="Our privacy notice tells customers that delivered-order conversions are shared with Meta for ad measurement."
                            />
                            @error('capi_attestation')
                                <p class="text-sm text-danger">{{ $message }}</p>
                            @enderror
                            <x-ui.button type="submit">Turn on conversion events</x-ui.button>
                        </form>
                    @endif
                @elseif ($canManage)
                    <p class="text-sm text-muted-foreground">Connect Meta Marketing above first.</p>
                @endif

                @if ($capiCounts !== [])
                    <div class="text-sm">
                        <p class="text-label">Event status</p>
                        <ul class="mt-1 text-muted-foreground">
                            @foreach ($capiCounts as $status => $count)
                                <li>{{ $status }}: {{ $count }}</li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </x-ui.card>
    </x-layout.content-container>
</x-layout.app>

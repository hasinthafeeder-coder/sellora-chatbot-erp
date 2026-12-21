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

                @if ($connection && $connection->status === 'connected')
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
    </x-layout.content-container>
</x-layout.app>

<x-layout.admin title="Stripe health">
    <x-layout.content-container>
        <x-layout.page-header
            title="Stripe billing health"
            description="Configuration fingerprints and recent webhook/purchase statuses. Secrets are never displayed in full."
        />

        <div class="space-y-6">
            <x-ui.card>
                <x-forms.form-section title="Configuration" description="Environment-driven Stripe readiness.">
                    <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <div>
                            <dt class="text-helper">Stripe enabled</dt>
                            <dd class="font-medium">{{ $health['stripe_enabled'] ? 'yes' : 'no' }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Secret key</dt>
                            <dd class="font-medium">{{ $health['secret_configured'] ? ($health['secret_fingerprint'] ?? 'configured') : 'missing' }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Publishable key</dt>
                            <dd class="font-medium">{{ $health['publishable_key_configured'] ? ($health['publishable_fingerprint'] ?? 'configured') : 'missing' }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Webhook secret</dt>
                            <dd class="font-medium">{{ $health['webhook_secret_configured'] ? 'configured' : 'missing' }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Currency</dt>
                            <dd class="font-medium">{{ $health['currency'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Subscription checkout</dt>
                            <dd class="font-medium">{{ $health['subscription']['checkout_available'] ? 'ready' : 'not ready' }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Plan code</dt>
                            <dd class="font-medium">{{ $health['subscription']['plan_code'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Display amount</dt>
                            <dd class="font-medium">{{ $health['subscription']['display_amount'] }} {{ $health['currency'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Credit packs</dt>
                            <dd class="font-medium">{{ $health['credit_packs_count'] }}</dd>
                        </div>
                    </dl>
                    @if (! empty($health['credit_pack_codes']))
                        <p class="mt-4 text-helper">Pack codes: {{ implode(', ', $health['credit_pack_codes']) }}</p>
                    @endif
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section title="Pending / unpaid fulfillment" description="Paid-but-unfulfilled or checkout-created purchases needing attention.">
                    @if ($pendingFulfillment->isEmpty())
                        <p class="text-helper">None right now.</p>
                    @else
                        <ul class="space-y-2 text-sm">
                            @foreach ($pendingFulfillment as $row)
                                <li>
                                    #{{ $row->id }} · business {{ $row->business_id }} · {{ $row->kind->value }} · {{ $row->status->value }}
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section title="Recent purchases">
                    @forelse ($recentPurchases as $row)
                        <p class="text-sm text-muted-foreground">
                            #{{ $row->id }} · biz {{ $row->business_id }} · {{ $row->kind->value }} · {{ $row->status->value }} · {{ $row->amount }} {{ $row->currency }}
                        </p>
                    @empty
                        <p class="text-helper">No purchases yet.</p>
                    @endforelse
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section title="Recent webhook events">
                    @forelse ($recentWebhooks as $event)
                        <p class="text-sm text-muted-foreground">
                            {{ $event->type }} · {{ $event->processing_status }} · {{ $event->stripe_event_id }}
                        </p>
                    @empty
                        <p class="text-helper">No webhook events recorded.</p>
                    @endforelse
                </x-forms.form-section>
            </x-ui.card>
        </div>
    </x-layout.content-container>
</x-layout.admin>

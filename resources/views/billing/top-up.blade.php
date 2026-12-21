@php
    $balance = $overview['balance'] ?? null;
@endphp

<x-layout.app title="AI credit top-up">
    <x-layout.content-container>
        <x-layout.page-header
            title="Buy AI credits"
            description="Prepaid credit packs are fulfilled only after a verified Stripe webhook. This page never grants credits from a browser redirect."
            :breadcrumbs="[
                ['label' => 'AI usage', 'href' => route('billing.usage')],
                ['label' => 'Top up'],
            ]"
        />

        <div class="space-y-6">
            <x-ui.card>
                <x-forms.form-section title="Current balance" description="Authoritative ledger for {{ $business->name }}.">
                    <dl class="grid gap-4 sm:grid-cols-3">
                        <div>
                            <dt class="text-helper">Spendable</dt>
                            <dd class="font-medium text-foreground">{{ $balance['spendable'] ?? '0.00' }} LKR</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Reserved</dt>
                            <dd class="font-medium text-foreground">{{ $balance['reserved'] ?? '0.00' }} LKR</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Expired unused</dt>
                            <dd class="font-medium text-foreground">{{ $balance['expired'] ?? '0.00' }} LKR</dd>
                        </div>
                    </dl>
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section title="Available packs" description="Server-configured Stripe Price IDs only. Client-supplied amounts are rejected.">
                    @forelse ($packs as $pack)
                        <form method="POST" action="{{ route('billing.checkout.top-up') }}" class="mb-4 flex flex-wrap items-center justify-between gap-4 rounded-lg border border-border p-4">
                            @csrf
                            <input type="hidden" name="package_code" value="{{ $pack['code'] }}">
                            <div>
                                <p class="font-medium text-foreground">{{ $pack['label'] }}</p>
                                <p class="text-helper">
                                    {{ $pack['credit_amount'] }} {{ $pack['currency'] }} credits · {{ $pack['display_amount'] }} {{ $pack['currency'] }}
                                </p>
                            </div>
                            <x-ui.button type="submit" variant="primary">Purchase with Stripe</x-ui.button>
                        </form>
                    @empty
                        <x-feedback.empty-state
                            title="No packs configured"
                            description="Ask FeederGlobal to configure Stripe credit pack Price IDs for this deployment."
                        />
                    @endforelse
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section title="Recent purchases" description="Local purchase records. Fulfillment status is driven by Stripe webhooks.">
                    @if ($purchases->isEmpty())
                        <p class="text-helper">No Stripe purchases yet for this business.</p>
                    @else
                        <div class="overflow-x-auto">
                            <table class="min-w-full text-sm">
                                <thead>
                                    <tr class="border-b border-border text-left text-helper">
                                        <th class="py-2 pr-4">ID</th>
                                        <th class="py-2 pr-4">Kind</th>
                                        <th class="py-2 pr-4">Package</th>
                                        <th class="py-2 pr-4">Amount</th>
                                        <th class="py-2 pr-4">Status</th>
                                        <th class="py-2">Updated</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($purchases as $purchase)
                                        <tr class="border-b border-border/70">
                                            <td class="py-2 pr-4">{{ $purchase->id }}</td>
                                            <td class="py-2 pr-4">{{ $purchase->kind->value }}</td>
                                            <td class="py-2 pr-4">{{ $purchase->package_code }}</td>
                                            <td class="py-2 pr-4">{{ $purchase->amount }} {{ $purchase->currency }}</td>
                                            <td class="py-2 pr-4">{{ $purchase->status->value }}</td>
                                            <td class="py-2">{{ $purchase->updated_at?->timezone('Asia/Colombo') }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </x-forms.form-section>
            </x-ui.card>
        </div>
    </x-layout.content-container>
</x-layout.app>

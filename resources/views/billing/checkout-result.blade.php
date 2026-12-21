<x-layout.app :title="$title">
    <x-layout.content-container>
        <x-layout.page-header
            :title="$title"
            :description="$message"
            :breadcrumbs="[
                ['label' => 'AI usage', 'href' => route('billing.usage')],
                ['label' => $title],
            ]"
        />

        <div class="space-y-6">
            <x-feedback.alert :tone="$outcome === 'cancelled' ? 'warning' : 'info'" :title="$title">
                {{ $message }}
            </x-feedback.alert>

            @if ($purchase)
                <x-ui.card>
                    <x-forms.form-section title="Purchase record" description="Server-side purchase linked to this business.">
                        <dl class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <dt class="text-helper">Purchase ID</dt>
                                <dd class="font-medium">{{ $purchase->id }}</dd>
                            </div>
                            <div>
                                <dt class="text-helper">Status</dt>
                                <dd class="font-medium" data-testid="checkout-purchase-status">{{ $purchase->status->value }}</dd>
                            </div>
                            <div>
                                <dt class="text-helper">Kind</dt>
                                <dd class="font-medium">{{ $purchase->kind->value }}</dd>
                            </div>
                            <div>
                                <dt class="text-helper">Amount</dt>
                                <dd class="font-medium">{{ $purchase->amount }} {{ $purchase->currency }}</dd>
                            </div>
                        </dl>
                    </x-forms.form-section>
                </x-ui.card>
            @endif

            <div class="flex flex-wrap gap-3">
                <x-ui.button :href="route('billing.usage')" variant="primary">Back to AI credits</x-ui.button>
                <x-ui.button :href="route('billing.top-up')" variant="secondary">Top-up page</x-ui.button>
            </div>
        </div>
    </x-layout.content-container>
</x-layout.app>

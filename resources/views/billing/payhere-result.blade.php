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

            <x-ui.card>
                <x-forms.form-section title="Current subscription status" description="Read from Sellora's records. Updates after PayHere confirms the payment.">
                    <dl class="grid gap-4 sm:grid-cols-2">
                        <div>
                            <dt class="text-helper">Status</dt>
                            <dd class="font-medium" data-testid="payhere-result-status">{{ $subscriptionStatus['label'] }}</dd>
                        </div>
                        @if ($agreement)
                            <div>
                                <dt class="text-helper">PayHere order</dt>
                                <dd class="font-medium break-all">{{ $agreement->order_id }}</dd>
                            </div>
                            <div>
                                <dt class="text-helper">Authorization status</dt>
                                <dd class="font-medium" data-testid="payhere-agreement-status">{{ $agreement->status->customerLabel() }}</dd>
                            </div>
                        @endif
                    </dl>
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap gap-3">
                <x-ui.button :href="route('billing.usage')" variant="primary">Back to billing</x-ui.button>
            </div>
        </div>
    </x-layout.content-container>
</x-layout.app>

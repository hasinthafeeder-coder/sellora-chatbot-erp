<x-layout.app title="Orders">
    <x-layout.content-container>
        <x-layout.page-header
            title="Orders"
            description="Draft, proposed, and confirmed orders. Review status, fulfilment, and payment are tracked separately."
        >
            <x-slot:primaryAction>
                <x-ui.button href="{{ route('orders.create') }}">
                    <x-ui.icon name="plus" class="h-4 w-4" />
                    New draft order
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <x-feedback.alert tone="info" class="mb-6" title="Staff review guidance">
            Open pending staff review orders to inspect details before confirming. Confirmation does not deduct stock or mark payment received (LD-1).
            Chatbot proposals remain Stored as proposed until an authorised staff member confirms.
        </x-feedback.alert>

        <x-ui.card class="mb-4">
        <form method="get" action="{{ route('orders.index') }}" class="flex flex-wrap items-end gap-3 p-4" aria-label="Filter orders">
            <div class="flex flex-col gap-1.5">
                <label for="filter-status" class="text-label">Order status</label>
                <x-forms.select
                    name="status"
                    id="filter-status"
                    class="min-w-44"
                    :value="$filters['status'] ?? ''"
                    :options="[
                        ['value' => '', 'label' => 'All statuses'],
                        ['value' => 'draft', 'label' => 'Draft'],
                        ['value' => 'proposed', 'label' => 'Pending staff review (proposed)'],
                        ['value' => 'confirmed', 'label' => 'Confirmed'],
                    ]"
                />
            </div>
            <div class="flex flex-col gap-1.5">
                <label for="filter-payment-status" class="text-label">Payment</label>
                <x-forms.select
                    name="payment_status"
                    id="filter-payment-status"
                    class="min-w-40"
                    :value="$filters['payment_status'] ?? ''"
                    :options="[
                        ['value' => '', 'label' => 'All payments'],
                        ['value' => 'unpaid', 'label' => 'Unpaid'],
                        ['value' => 'under_review', 'label' => 'Under review'],
                        ['value' => 'partially_paid', 'label' => 'Partially paid'],
                        ['value' => 'paid', 'label' => 'Paid'],
                    ]"
                />
            </div>
            <x-ui.button type="submit" variant="secondary">Apply filters</x-ui.button>
            @if (($filters['status'] ?? null) || ($filters['payment_status'] ?? null))
                <x-ui.button variant="secondary" href="{{ route('orders.index') }}">Clear</x-ui.button>
            @endif
        </form>
        </x-ui.card>

        <x-layout.section title="Order list" class="mb-2">
        <x-tables.data-table
            :empty="$orders->total() === 0"
            empty-title="{{ ($filters['status'] ?? null) || ($filters['payment_status'] ?? null) ? 'No orders match these filters' : 'No orders yet' }}"
            empty-description="Create a draft order, or wait for a chatbot proposal after the customer confirms an itemized summary. Neither path changes stock."
        >
            <x-slot:emptyAction>
                <x-ui.button href="{{ route('orders.create') }}">New draft order</x-ui.button>
            </x-slot:emptyAction>

            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Order</x-tables.table-cell>
                        <x-tables.table-cell header>Review status</x-tables.table-cell>
                        <x-tables.table-cell header>Source</x-tables.table-cell>
                        <x-tables.table-cell header>Customer</x-tables.table-cell>
                        <x-tables.table-cell header>Items</x-tables.table-cell>
                        <x-tables.table-cell header>Fulfilment</x-tables.table-cell>
                        <x-tables.table-cell header>Payment</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Total</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Created</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($orders as $order)
                        @php
                            $isConfirmed = $order->status === \App\Domain\Orders\Enums\OrderStatus::Confirmed;
                            $paymentState = $order->paymentState();
                        @endphp
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <a href="{{ route('orders.show', $order) }}" class="font-medium text-foreground hover:text-primary-700">
                                    #{{ $order->id }}
                                </a>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <x-ui.badge :tone="$order->status->staffReviewTone()" :title="'Stored status: '.$order->status->value">
                                    {{ $order->status->staffReviewLabel() }}
                                </x-ui.badge>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($order->isChatbotProposal())
                                    <x-ui.badge tone="info">Chatbot proposal</x-ui.badge>
                                @else
                                    <span class="text-sm text-muted">Staff draft</span>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="text-muted">{{ $order->customer_name ?: '—' }}</span>
                                @if ($order->customer_phone)
                                    <span class="mt-0.5 block text-helper">{{ $order->customer_phone }}</span>
                                @endif
                                @if ($order->customer_id)
                                    <span class="mt-0.5 block text-helper">Customer #{{ $order->customer_id }}</span>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="font-financial text-sm">{{ $order->items_count }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($isConfirmed)
                                    @php $fulfilmentState = $order->fulfilmentState(); @endphp
                                    <x-ui.badge :tone="$fulfilmentState->tone()">{{ $fulfilmentState->label() }}</x-ui.badge>
                                @else
                                    <span class="text-sm text-muted">—</span>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($isConfirmed)
                                    <x-ui.badge :tone="$paymentState->tone()">{{ $paymentState->label() }}</x-ui.badge>
                                @else
                                    <span class="text-sm text-muted">—</span>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <x-ui.money :amount="$order->total" :code="$order->currency ?: $currency" size="sm" />
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right text-sm text-muted">
                                {{ $order->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>

            <x-slot:footer>
                {{ $orders->links() }}
            </x-slot:footer>
        </x-tables.data-table>
        </x-layout.section>
    </x-layout.content-container>
</x-layout.app>

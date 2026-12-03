@php
    $hasFilters = ($filters['from'] ?? null) || ($filters['to'] ?? null) || ($filters['payment_status'] ?? null);
@endphp

<x-layout.app title="Sales">
    <x-layout.content-container>
        <x-layout.page-header
            title="Sales"
            description="Confirmed orders that are fully fulfilled. Manage in-progress orders under Orders."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Sales'],
            ]"
        >
            <x-slot:primaryAction>
                <x-ui.button variant="secondary" href="{{ route('orders.index') }}">
                    <x-ui.icon name="clipboard-list" class="h-4 w-4" />
                    Go to Orders
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <x-feedback.alert tone="info" class="mb-6" title="Completed sale">
            Requires confirmed status and fully fulfilled lines. Payment does not affect inclusion. Dates use confirmation time in {{ $timezone }}.
        </x-feedback.alert>

        <x-ui.card class="mb-4">
        <form method="get" action="{{ route('sales') }}" class="flex flex-wrap items-end gap-3 p-4" aria-label="Filter sales">
            <div class="flex flex-col gap-1.5">
                <label for="sales-from" class="text-label">Confirmed from</label>
                <x-forms.input id="sales-from" type="date" name="from" :value="$filters['from'] ?? ''" />
                @error('from')
                    <p class="text-sm text-danger" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <div class="flex flex-col gap-1.5">
                <label for="sales-to" class="text-label">Confirmed to</label>
                <x-forms.input id="sales-to" type="date" name="to" :value="$filters['to'] ?? ''" />
                @error('to')
                    <p class="text-sm text-danger" role="alert">{{ $message }}</p>
                @enderror
            </div>
            <div class="flex flex-col gap-1.5">
                <label for="sales-payment-status" class="text-label">Payment</label>
                <x-forms.select
                    name="payment_status"
                    id="sales-payment-status"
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
            @if ($hasFilters)
                <x-ui.button variant="secondary" href="{{ route('sales') }}">Clear</x-ui.button>
            @endif
        </form>
        </x-ui.card>

        <x-layout.section title="Completed sales">
        <x-tables.data-table
            :empty="$sales->total() === 0"
            empty-title="{{ $hasFilters ? 'No completed sales match these filters' : 'No completed sales yet' }}"
            empty-description="A sale appears here once a confirmed order is fully fulfilled. Confirmed orders that are unfulfilled or only partially fulfilled stay under Orders."
        >
            <x-slot:emptyAction>
                <x-ui.button href="{{ route('orders.index', ['status' => 'confirmed']) }}">View confirmed orders</x-ui.button>
            </x-slot:emptyAction>

            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Order</x-tables.table-cell>
                        <x-tables.table-cell header>Customer</x-tables.table-cell>
                        <x-tables.table-cell header>Items</x-tables.table-cell>
                        <x-tables.table-cell header>Payment</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Total</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Confirmed</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Fulfilled (approx.)</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($sales as $order)
                        @php
                            $paymentState = $order->paymentState();
                            $fulfilledAt = $order->fulfilled_at_max
                                ? \Carbon\CarbonImmutable::parse($order->fulfilled_at_max, 'UTC')->timezone($timezone)
                                : null;
                        @endphp
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <a href="{{ route('sales.show', $order) }}" class="font-medium text-foreground hover:text-primary-700">
                                    #{{ $order->id }}
                                </a>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="text-muted">{{ $order->customer_name ?: ($order->customer?->name ?: '—') }}</span>
                                @if ($order->customer_phone)
                                    <span class="mt-0.5 block text-helper">{{ $order->customer_phone }}</span>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="font-financial text-sm">{{ $order->items_count }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <x-ui.badge :tone="$paymentState->tone()">{{ $paymentState->label() }}</x-ui.badge>
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <x-ui.money :amount="$order->total" :code="$order->currency ?: $currency" size="sm" />
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right text-sm text-muted">
                                {{ $order->confirmed_at?->timezone($timezone)->format('Y-m-d H:i') ?? '—' }}
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right text-sm text-muted">
                                {{ $fulfilledAt?->format('Y-m-d H:i') ?? '—' }}
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>

            <x-slot:footer>
                {{ $sales->links() }}
            </x-slot:footer>
        </x-tables.data-table>
        </x-layout.section>
    </x-layout.content-container>
</x-layout.app>

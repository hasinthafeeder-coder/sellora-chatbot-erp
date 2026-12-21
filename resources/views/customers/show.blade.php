<x-layout.app title="Customer">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="{{ $customer->name }}"
            description="Purchase history and confirmed spend for this customer."
            :breadcrumbs="[
                ['label' => 'Customers', 'href' => route('customers.index')],
                ['label' => $customer->name],
            ]"
        >
            <x-slot:primaryAction>
                <x-ui.button variant="secondary" href="{{ route('customers.edit', $customer) }}">Edit</x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <div class="mb-8 grid gap-4 sm:grid-cols-3">
            <x-ui.card class="p-4">
                <p class="text-label">Confirmed orders</p>
                <p class="mt-2 text-2xl font-semibold">{{ $insight['confirmed_order_count'] }}</p>
            </x-ui.card>
            <x-ui.card class="p-4">
                <p class="text-label">Total spend</p>
                <p class="mt-2 text-2xl font-semibold">{{ $currency }} {{ $insight['total_spend'] }}</p>
            </x-ui.card>
            <x-ui.card class="p-4">
                <p class="text-label">Phone</p>
                <p class="mt-2 text-lg font-medium">{{ $customer->phone ?: '—' }}</p>
            </x-ui.card>
        </div>

        @if (count($insight['previously_purchased']) > 0)
            <x-layout.section title="Previously purchased" class="mb-8">
                <ul class="space-y-2 text-sm">
                    @foreach ($insight['previously_purchased'] as $item)
                        <li class="flex justify-between gap-4 border-b border-border py-2">
                            <span>{{ $item['product_name'] }}</span>
                            <span class="text-muted-foreground">× {{ $item['quantity'] }}</span>
                        </li>
                    @endforeach
                </ul>
            </x-layout.section>
        @endif

        <x-layout.section title="Orders">
            <x-tables.data-table
                :empty="$orders->total() === 0"
                empty-title="No orders yet"
                empty-description="Orders linked to this customer will appear here."
            >
                <x-tables.table>
                    <x-tables.table-header>
                        <x-tables.table-row>
                            <x-tables.table-cell header>Order</x-tables.table-cell>
                            <x-tables.table-cell header>Status</x-tables.table-cell>
                            <x-tables.table-cell header>Items</x-tables.table-cell>
                            <x-tables.table-cell header class="text-right">Total</x-tables.table-cell>
                        </x-tables.table-row>
                    </x-tables.table-header>
                    <tbody>
                        @foreach ($orders as $order)
                            <x-tables.table-row>
                                <x-tables.table-cell>
                                    <a class="font-medium text-foreground underline-offset-2 hover:underline" href="{{ route('orders.show', $order) }}">
                                        #{{ $order->id }}
                                    </a>
                                </x-tables.table-cell>
                                <x-tables.table-cell>{{ $order->status?->staffReviewLabel() ?? $order->status }}</x-tables.table-cell>
                                <x-tables.table-cell>{{ $order->items_count }}</x-tables.table-cell>
                                <x-tables.table-cell class="text-right">{{ $order->currency }} {{ $order->total }}</x-tables.table-cell>
                            </x-tables.table-row>
                        @endforeach
                    </tbody>
                </x-tables.table>
            </x-tables.data-table>

            <div class="mt-4">
                {{ $orders->links() }}
            </div>
        </x-layout.section>
    </x-layout.content-container>
</x-layout.app>

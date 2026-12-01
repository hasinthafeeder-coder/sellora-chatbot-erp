<x-layout.app title="Orders">
    <x-layout.content-container>
        <x-layout.page-header
            title="Orders"
            description="Draft orders and chatbot proposals for the active business. Proposed chatbot orders appear as Pending Staff Review. Reviewing does not confirm a sale or change stock."
        >
            <x-slot:primaryAction>
                <x-ui.button href="{{ route('orders.create') }}">
                    <x-ui.icon name="plus" class="h-4 w-4" />
                    New draft order
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <x-ui.card class="mb-6 border-warning-border bg-warning-bg/40">
            <p class="text-sm font-medium text-foreground">Staff review guidance</p>
            <p class="mt-1 text-helper">
                Open a <span class="font-medium text-foreground">Pending Staff Review</span> order to inspect customer details and line items.
                Sale confirmation, fulfilment, and stock issue remain blocked until Task 32 is specified and explicitly released.
                Customer chat confirmation only creates a proposed order (LD-1).
            </p>
        </x-ui.card>

        <x-tables.data-table
            :empty="$orders->total() === 0"
            empty-title="No orders yet"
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
                        <x-tables.table-cell header class="text-right">Total</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Created</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($orders as $order)
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <a href="{{ route('orders.show', $order) }}" class="font-medium text-foreground hover:text-primary-700">
                                    #{{ $order->id }}
                                </a>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <x-ui.badge :tone="$order->status->staffReviewTone()">
                                    {{ $order->status->staffReviewLabel() }}
                                </x-ui.badge>
                                <span class="mt-0.5 block text-helper">Stored as {{ $order->status->value }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($order->isChatbotProposal())
                                    <span class="text-sm text-foreground">Chatbot proposal</span>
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
    </x-layout.content-container>
</x-layout.app>

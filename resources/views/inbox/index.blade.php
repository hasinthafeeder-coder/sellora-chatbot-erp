<x-layout.app title="Staff inbox">
    <x-layout.content-container>
        <x-layout.page-header
            title="Staff inbox"
            description="Open items that need staff attention for {{ $business->name }}."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Staff inbox'],
            ]"
        />

        <x-feedback.alert tone="neutral" class="mb-6">
            This list is read-only. Outbound notifications are disabled in this environment.
        </x-feedback.alert>

        <x-layout.section title="Open items">
        <x-tables.data-table
            :empty="$items->total() === 0"
            empty-title="No open inbox items"
            empty-description="Items appear when an order cannot be confirmed for lack of stock, or bank-transfer evidence needs review."
        >
            <x-slot:emptyAction>
                <x-ui.button variant="secondary" href="{{ route('orders.index') }}">Go to orders</x-ui.button>
            </x-slot:emptyAction>

            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Type</x-tables.table-cell>
                        <x-tables.table-cell header>Summary</x-tables.table-cell>
                        <x-tables.table-cell header>Order</x-tables.table-cell>
                        <x-tables.table-cell header>Status</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Created</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($items as $item)
                        @php
                            $typeLabel = match ($item->type) {
                                \App\Domain\StaffInbox\Enums\StaffInboxItemType::InsufficientStockConfirm => 'Insufficient stock',
                                \App\Domain\StaffInbox\Enums\StaffInboxItemType::PaymentReview => 'Payment review',
                                \App\Domain\StaffInbox\Enums\StaffInboxItemType::CustomerChangeRequest => 'Customer change',
                                \App\Domain\StaffInbox\Enums\StaffInboxItemType::OrderLifecycle => 'Order lifecycle',
                                \App\Domain\StaffInbox\Enums\StaffInboxItemType::DeliveryReview => 'Delivery review',
                            };
                            $typeTone = match ($item->type) {
                                \App\Domain\StaffInbox\Enums\StaffInboxItemType::InsufficientStockConfirm => 'warning',
                                \App\Domain\StaffInbox\Enums\StaffInboxItemType::PaymentReview => 'info',
                                default => 'neutral',
                            };
                            $statusTone = match ($item->status) {
                                \App\Domain\StaffInbox\Enums\StaffInboxItemStatus::Open => 'warning',
                                \App\Domain\StaffInbox\Enums\StaffInboxItemStatus::Assigned => 'info',
                                \App\Domain\StaffInbox\Enums\StaffInboxItemStatus::Resolved => 'success',
                            };
                            $statusLabel = match ($item->status) {
                                \App\Domain\StaffInbox\Enums\StaffInboxItemStatus::Open => 'Open',
                                \App\Domain\StaffInbox\Enums\StaffInboxItemStatus::Assigned => 'Assigned',
                                \App\Domain\StaffInbox\Enums\StaffInboxItemStatus::Resolved => 'Resolved',
                            };
                        @endphp
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <x-ui.badge :tone="$typeTone">{{ $typeLabel }}</x-ui.badge>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="line-clamp-2 max-w-md text-sm text-muted">{{ $item->summary ?: '?' }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($item->order)
                                    <a href="{{ route('orders.show', $item->order) }}" class="font-medium text-foreground hover:text-primary-700">
                                        #{{ $item->order->id }}
                                    </a>
                                @else
                                    <span class="text-sm text-muted">?</span>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <x-ui.badge :tone="$statusTone">{{ $statusLabel }}</x-ui.badge>
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right text-sm text-muted">
                                {{ $item->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>

            <x-slot:footer>
                {{ $items->links() }}
            </x-slot:footer>
        </x-tables.data-table>
        </x-layout.section>
    </x-layout.content-container>
</x-layout.app>
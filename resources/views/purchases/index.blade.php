@php
    use App\Domain\Purchases\Enums\PurchaseStatus;
@endphp

<x-layout.app title="Purchases">
    <x-layout.content-container>
        <x-layout.page-header
            title="Purchases"
            description="Record supplier purchases for the active business. Stock increases only when a purchase is received."
        >
            <x-slot:primaryAction>
                <x-ui.button href="{{ route('purchases.create') }}">
                    <x-ui.icon name="plus" class="h-4 w-4" />
                    New purchase
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <x-tables.data-table
            :empty="$purchases->total() === 0"
            empty-title="No purchases yet"
            empty-description="Create a draft purchase with line costs. Receiving the purchase updates stock through inventory."
        >
            <x-slot:emptyAction>
                <x-ui.button href="{{ route('purchases.create') }}">New purchase</x-ui.button>
            </x-slot:emptyAction>

            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Purchase</x-tables.table-cell>
                        <x-tables.table-cell header>Status</x-tables.table-cell>
                        <x-tables.table-cell header>Supplier</x-tables.table-cell>
                        <x-tables.table-cell header>Items</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Total</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Created</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($purchases as $purchase)
                        @php
                            $statusTone = match ($purchase->status) {
                                PurchaseStatus::Received => 'success',
                                PurchaseStatus::Draft => 'neutral',
                                default => 'neutral',
                            };
                        @endphp
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <a href="{{ route('purchases.show', $purchase) }}" class="font-medium text-foreground hover:text-primary-700">
                                    #{{ $purchase->id }}
                                </a>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <x-ui.badge :tone="$statusTone">{{ ucfirst($purchase->status->value) }}</x-ui.badge>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="text-muted">{{ $purchase->supplier?->name ?: '—' }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="font-financial text-sm">{{ $purchase->items_count }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <x-ui.money :amount="$purchase->total" :code="$purchase->currency ?: $currency" size="sm" />
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right text-sm text-muted">
                                {{ $purchase->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>

            <x-slot:footer>
                {{ $purchases->links() }}
            </x-slot:footer>
        </x-tables.data-table>
    </x-layout.content-container>
</x-layout.app>

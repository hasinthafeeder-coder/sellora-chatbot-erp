@php
    $isSearch = filled($search);
    $modalErrors = $errors->any() && old('ui_context') === 'modal';
    $openAdjustVariantId = $modalErrors ? old('ui_variant_id') : null;
@endphp

<x-layout.app title="Inventory">
    <x-layout.content-container>
        <x-layout.page-header
            title="Inventory"
            description="View stock levels and record auditable movements for this business."
        />

        <x-layout.list-toolbar>
            <form method="get" action="{{ route('inventory.index') }}" class="min-w-0 flex-1 sm:max-w-md">
                <label for="inventory-search" class="sr-only">Search stock</label>
                <x-forms.search-input
                    id="inventory-search"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search by product or variant SKU"
                />
            </form>
            @if ($isSearch)
                <x-ui.button variant="ghost" size="sm" href="{{ route('inventory.index') }}">
                    Clear search
                </x-ui.button>
            @endif
        </x-layout.list-toolbar>

        <x-tables.data-table
            :empty="$variants->total() === 0"
            :empty-title="$isSearch ? 'No stock rows found' : 'No variants in stock list'"
            :empty-description="$isSearch ? 'No variants match this search.' : 'Create a product with a variant in Catalog, then record stock movements here.'"
        >
            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Product</x-tables.table-cell>
                        <x-tables.table-cell header>Variant</x-tables.table-cell>
                        <x-tables.table-cell header>SKU</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Stock</x-tables.table-cell>
                        <x-tables.table-cell header>Availability</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($variants as $variant)
                        @php
                            $qty = (int) $variant->stock_quantity;
                            $hasStock = $qty > 0;
                            $adjustingThis = $modalErrors
                                && (string) $openAdjustVariantId === (string) $variant->id;
                        @endphp
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <span class="font-medium text-foreground">{{ $variant->product?->name ?? '—' }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                {{ $variant->name }}
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="rounded-md bg-secondary-50 px-1.5 py-0.5 font-mono text-xs text-secondary-700">{{ $variant->sku }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <span @class([
                                    'font-financial text-sm',
                                    'text-danger' => ! $hasStock,
                                    'text-foreground' => $hasStock,
                                ])>
                                    {{ $variant->stock_quantity }}
                                </span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($hasStock)
                                    <x-ui.badge tone="success">In stock</x-ui.badge>
                                @else
                                    <x-ui.badge tone="danger">Out of stock</x-ui.badge>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <x-tables.table-actions>
                                    @can('catalog.manage')
                                    <x-inventory.stock-adjustment-dialog
                                        :name="'stock-adjust-'.$variant->id"
                                        :variant="$variant"
                                        :open="$adjustingThis"
                                        :show-errors="$adjustingThis"
                                        :quantity-delta="$adjustingThis ? old('quantity_delta', '') : ''"
                                        :reason="$adjustingThis ? old('reason', '') : ''"
                                        :reference="$adjustingThis ? old('reference', '') : ''"
                                        :idempotency-key="$adjustingThis ? old('idempotency_key') : null"
                                    >
                                        <x-slot:trigger>
                                            <x-ui.button
                                                variant="ghost"
                                                size="sm"
                                                href="{{ route('inventory.show', $variant) }}"
                                                x-on:click.prevent="show()"
                                            >
                                                Adjust
                                            </x-ui.button>
                                        </x-slot:trigger>
                                    </x-inventory.stock-adjustment-dialog>
                                    @endcan
                                    <x-ui.button variant="ghost" size="sm" href="{{ route('inventory.show', $variant) }}">
                                        Movements
                                    </x-ui.button>
                                </x-tables.table-actions>
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>

            <x-slot:footer>
                {{ $variants->links() }}
            </x-slot:footer>
        </x-tables.data-table>
    </x-layout.content-container>
</x-layout.app>

{{-- Read-only product details for members without catalog.manage. Never shows cost or minimum price. --}}
<x-layout.app title="Product">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="{{ $product->name }}"
            description="SKU {{ $product->sku }} · {{ $product->category?->name ?? 'No category' }}"
            :breadcrumbs="[
                ['label' => 'Products', 'href' => route('products.index')],
                ['label' => $product->name],
            ]"
        />

        <div class="space-y-8">
            <x-ui.card>
                <div class="space-y-4">
                    @if ($product->is_active)
                        <x-ui.badge tone="success">Active</x-ui.badge>
                    @else
                        <x-ui.badge tone="neutral">Inactive</x-ui.badge>
                    @endif

                    @if (filled($product->image_path))
                        <img
                            src="{{ route('products.image', $product) }}?v={{ $product->updated_at?->timestamp }}"
                            alt="Image of {{ $product->name }}"
                            class="h-48 w-48 rounded-xl border border-border bg-secondary-50 object-cover"
                        >
                    @endif

                    @if (filled($product->description))
                        <p class="text-body whitespace-pre-line text-foreground">{{ $product->description }}</p>
                    @endif
                </div>
            </x-ui.card>

            <x-tables.data-table
                :empty="$product->variants->isEmpty()"
                empty-title="No variants yet"
                empty-description="This product has no variants."
            >
                <x-tables.table>
                    <x-tables.table-header>
                        <x-tables.table-row>
                            <x-tables.table-cell header>Variant</x-tables.table-cell>
                            <x-tables.table-cell header>SKU</x-tables.table-cell>
                            <x-tables.table-cell header class="text-right">Price</x-tables.table-cell>
                            <x-tables.table-cell header class="text-right">Stock</x-tables.table-cell>
                            <x-tables.table-cell header>For sale</x-tables.table-cell>
                        </x-tables.table-row>
                    </x-tables.table-header>
                    <tbody>
                        @foreach ($product->variants as $variant)
                            <x-tables.table-row>
                                <x-tables.table-cell>{{ $variant->name }}</x-tables.table-cell>
                                <x-tables.table-cell>{{ $variant->sku }}</x-tables.table-cell>
                                <x-tables.table-cell class="text-right font-financial">{{ $currency }} {{ $variant->price }}</x-tables.table-cell>
                                <x-tables.table-cell class="text-right font-financial">{{ $variant->stock_quantity }}</x-tables.table-cell>
                                <x-tables.table-cell>{{ $variant->is_available ? 'Yes' : 'No' }}</x-tables.table-cell>
                            </x-tables.table-row>
                        @endforeach
                    </tbody>
                </x-tables.table>
            </x-tables.data-table>
        </div>
    </x-layout.content-container>
</x-layout.app>

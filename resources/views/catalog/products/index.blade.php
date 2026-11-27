@php
    $isSearch = filled($search);
@endphp

<x-layout.app title="Products">
    <x-layout.content-container>
        <x-layout.page-header
            title="Products"
            description="Manage your business catalog."
        >
            <x-slot:secondaryActions>
                <x-ui.button variant="secondary" href="{{ route('categories.index') }}">
                    <x-ui.icon name="folder-tree" class="h-4 w-4" />
                    Categories
                </x-ui.button>
            </x-slot:secondaryActions>
            <x-slot:primaryAction>
                <x-ui.button href="{{ route('products.create') }}">
                    <x-ui.icon name="plus" class="h-4 w-4" />
                    Add product
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <x-layout.list-toolbar>
            <form method="get" action="{{ route('products.index') }}" class="min-w-0 flex-1 sm:max-w-md">
                <label for="product-search" class="sr-only">Search products</label>
                <x-forms.search-input
                    id="product-search"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search by name or SKU"
                />
            </form>
            @if ($isSearch)
                <x-ui.button variant="ghost" size="sm" href="{{ route('products.index') }}">
                    Clear search
                </x-ui.button>
            @endif
        </x-layout.list-toolbar>

        <x-tables.data-table
            :empty="$products->total() === 0"
            :empty-title="$isSearch ? 'No products found' : 'No products yet'"
            :empty-description="$isSearch ? 'No products match this search.' : 'Create a product to start building this business catalog.'"
        >
            @unless ($isSearch)
                <x-slot:emptyAction>
                    <x-ui.button href="{{ route('products.create') }}">Add product</x-ui.button>
                </x-slot:emptyAction>
            @endunless

            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Name</x-tables.table-cell>
                        <x-tables.table-cell header>SKU</x-tables.table-cell>
                        <x-tables.table-cell header>Category</x-tables.table-cell>
                        <x-tables.table-cell header>Status</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($products as $product)
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <a href="{{ route('products.edit', $product) }}" class="font-medium text-foreground hover:text-primary-700">
                                    {{ $product->name }}
                                </a>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="rounded-md bg-secondary-50 px-1.5 py-0.5 font-mono text-xs text-secondary-700">{{ $product->sku }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="text-muted">{{ $product->category?->name ?? '—' }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($product->is_active)
                                    <x-ui.badge tone="success">Active</x-ui.badge>
                                @else
                                    <x-ui.badge tone="neutral">Inactive</x-ui.badge>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <x-tables.table-actions>
                                    <x-ui.button variant="ghost" size="sm" href="{{ route('products.edit', $product) }}">
                                        Edit
                                    </x-ui.button>
                                </x-tables.table-actions>
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>

            <x-slot:footer>
                {{ $products->links() }}
            </x-slot:footer>
        </x-tables.data-table>
    </x-layout.content-container>
</x-layout.app>

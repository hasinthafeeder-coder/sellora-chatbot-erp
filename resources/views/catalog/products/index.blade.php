@php
    $isSearch = filled($search);
    $modalErrors = $errors->any() && old('ui_context') === 'modal';
    $openCreateModal = $modalErrors && blank(old('ui_product_id'));
    $openEditProductId = $modalErrors ? old('ui_product_id') : null;
@endphp

<x-layout.app title="Products">
    <x-layout.content-container>
        <x-layout.page-header title="Products" description="Manage your business catalog.">
            <x-slot:secondaryActions>
                <x-ui.button variant="secondary" href="{{ route('categories.index') }}">
                    <x-ui.icon name="folder-tree" class="h-4 w-4" />
                    Categories
                </x-ui.button>
            </x-slot:secondaryActions>
            @can('catalog.manage')
                <x-slot:primaryAction>
                    <x-catalog.product-quick-form-dialog name="product-create" title="Add product"
                        description="Create a catalog product for the active business." :action="route('products.store')" method="post"
                        submit-label="Create product" :categories="$categories" :currency="$currency" :open="$openCreateModal"
                        :show-errors="$openCreateModal">
                        <x-slot:trigger>
                            <x-ui.button href="{{ route('products.create') }}" x-on:click.prevent="show()">
                                <x-ui.icon name="plus" class="h-4 w-4" />
                                Add product
                            </x-ui.button>
                        </x-slot:trigger>
                    </x-catalog.product-quick-form-dialog>
                </x-slot:primaryAction>
            @endcan
        </x-layout.page-header>

        @if (session('success'))
            <x-feedback.alert tone="success" class="mb-4">{{ session('success') }}</x-feedback.alert>
        @endif

        <x-layout.list-toolbar>
            <form method="get" action="{{ route('products.index') }}" class="min-w-0 flex-1 sm:max-w-md">
                <label for="product-search" class="sr-only">Search products</label>
                <x-forms.search-input id="product-search" name="q" value="{{ $search }}"
                    placeholder="Search by name or SKU" />
            </form>
            @if ($isSearch)
                <x-ui.button variant="ghost" size="sm" href="{{ route('products.index') }}">
                    Clear search
                </x-ui.button>
            @endif
        </x-layout.list-toolbar>

        <x-tables.data-table :empty="$products->total() === 0" :empty-title="$isSearch ? 'No products found' : 'No products yet'" :empty-description="$isSearch
            ? 'No products match this search.'
            : 'Create a product to start building this business catalog.'">
            @if (! $isSearch && auth()->user()->can('catalog.manage'))
                <x-slot:emptyAction>
                    <x-ui.button href="{{ route('products.create') }}"
                        x-on:click.prevent="$dispatch('sellora-dialog-open', 'product-create')">
                        Add product
                    </x-ui.button>
                </x-slot:emptyAction>
            @endif

            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header><span class="sr-only">Image</span></x-tables.table-cell>
                        <x-tables.table-cell header>Name</x-tables.table-cell>
                        <x-tables.table-cell header>SKU</x-tables.table-cell>
                        <x-tables.table-cell header>Category</x-tables.table-cell>
                        <x-tables.table-cell header>Status</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($products as $product)
                        @php
                            $editingThis = $modalErrors && (string) $openEditProductId === (string) $product->id;
                        @endphp
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                @if (filled($product->image_path))
                                    <img src="{{ route('products.image', $product) }}?v={{ $product->updated_at?->timestamp }}"
                                        alt="" loading="lazy"
                                        class="h-10 w-10 rounded-lg border border-border bg-secondary-50 object-cover">
                                @else
                                    <span class="flex h-10 w-10 items-center justify-center rounded-lg border border-border bg-secondary-50 text-muted"
                                        aria-hidden="true">
                                        <x-ui.icon name="inbox" class="h-4 w-4" />
                                    </span>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <a href="{{ route('products.edit', $product) }}"
                                    class="font-medium text-foreground hover:text-primary-700">
                                    {{ $product->name }}
                                </a>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span
                                    class="rounded-md bg-secondary-50 px-1.5 py-0.5 font-mono text-xs text-secondary-700">{{ $product->sku }}</span>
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
                                    {{-- The edit dialog contains the cost price, so it is not rendered at all without catalog.manage. --}}
                                    @can('catalog.manage')
                                        <x-catalog.product-quick-form-dialog :name="'product-edit-' . $product->id" title="Edit product"
                                            description="Update catalog details for the active business." :action="route('products.update', $product)"
                                            method="put" submit-label="Save changes" :categories="$categories" :currency="$currency"
                                            :product="$product" :open="$editingThis" :show-errors="$editingThis">
                                            <x-slot:trigger>
                                                <x-ui.button variant="ghost" size="sm"
                                                    href="{{ route('products.edit', $product) }}"
                                                    x-on:click.prevent="show()">
                                                    Edit
                                                </x-ui.button>
                                            </x-slot:trigger>
                                        </x-catalog.product-quick-form-dialog>
                                    @else
                                        <x-ui.button variant="ghost" size="sm" href="{{ route('products.edit', $product) }}">
                                            View
                                        </x-ui.button>
                                    @endcan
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

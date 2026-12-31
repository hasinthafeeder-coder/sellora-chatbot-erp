@php
    $isSearch = filled($search);
@endphp

<x-layout.app title="Categories">
    <x-layout.content-container>
        <x-layout.page-header
            title="Categories"
            description="Organize your product catalog."
        >
            <x-slot:secondaryActions>
                <x-ui.button variant="secondary" href="{{ route('products.index') }}">
                    <x-ui.icon name="package" class="h-4 w-4" />
                    Products
                </x-ui.button>
            </x-slot:secondaryActions>
            @can('catalog.manage')
                <x-slot:primaryAction>
                    <x-ui.button href="{{ route('categories.create') }}">
                        <x-ui.icon name="plus" class="h-4 w-4" />
                        Add category
                    </x-ui.button>
                </x-slot:primaryAction>
            @endcan
        </x-layout.page-header>

        <x-layout.list-toolbar>
            <form method="get" action="{{ route('categories.index') }}" class="min-w-0 flex-1 sm:max-w-md">
                <label for="category-search" class="sr-only">Search categories</label>
                <x-forms.search-input
                    id="category-search"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search categories"
                />
            </form>
            @if ($isSearch)
                <x-ui.button variant="ghost" size="sm" href="{{ route('categories.index') }}">
                    Clear search
                </x-ui.button>
            @endif
        </x-layout.list-toolbar>

        <x-tables.data-table
            :empty="$categories->total() === 0"
            :empty-title="$isSearch ? 'No categories found' : 'No categories yet'"
            :empty-description="$isSearch ? 'No categories match this search.' : 'Create a category to organize products for this business.'"
        >
            @if (! $isSearch && auth()->user()->can('catalog.manage'))
                <x-slot:emptyAction>
                    <x-ui.button href="{{ route('categories.create') }}">Add category</x-ui.button>
                </x-slot:emptyAction>
            @endif

            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Name</x-tables.table-cell>
                        <x-tables.table-cell header>Products</x-tables.table-cell>
                        <x-tables.table-cell header>Status</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($categories as $category)
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                @can('catalog.manage')
                                    <a href="{{ route('categories.edit', $category) }}" class="font-medium text-foreground hover:text-primary-700">
                                        {{ $category->name }}
                                    </a>
                                @else
                                    <span class="font-medium text-foreground">{{ $category->name }}</span>
                                @endcan
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="font-financial text-sm">{{ $category->products_count }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($category->is_active)
                                    <x-ui.badge tone="success">Active</x-ui.badge>
                                @else
                                    <x-ui.badge tone="neutral">Inactive</x-ui.badge>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <x-tables.table-actions>
                                    @can('catalog.manage')
                                        <x-ui.button variant="ghost" size="sm" href="{{ route('categories.edit', $category) }}">
                                            Edit
                                        </x-ui.button>
                                    @endcan
                                </x-tables.table-actions>
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>

            <x-slot:footer>
                {{ $categories->links() }}
            </x-slot:footer>
        </x-tables.data-table>
    </x-layout.content-container>
</x-layout.app>

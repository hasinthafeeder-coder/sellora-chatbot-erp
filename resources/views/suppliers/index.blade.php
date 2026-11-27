@php
    $isSearch = filled($search);
@endphp

<x-layout.app title="Suppliers">
    <x-layout.content-container>
        <x-layout.page-header
            title="Suppliers"
            description="Manage supplier records for this business."
        >
            <x-slot:primaryAction>
                <x-ui.button href="{{ route('suppliers.create') }}">
                    <x-ui.icon name="plus" class="h-4 w-4" />
                    Add supplier
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <x-layout.list-toolbar>
            <form method="get" action="{{ route('suppliers.index') }}" class="min-w-0 flex-1 sm:max-w-md">
                <label for="supplier-search" class="sr-only">Search suppliers</label>
                <x-forms.search-input
                    id="supplier-search"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search by name or phone"
                />
            </form>
            @if ($isSearch)
                <x-ui.button variant="ghost" size="sm" href="{{ route('suppliers.index') }}">
                    Clear search
                </x-ui.button>
            @endif
        </x-layout.list-toolbar>

        <x-tables.data-table
            :empty="$suppliers->total() === 0"
            :empty-title="$isSearch ? 'No suppliers found' : 'No suppliers yet'"
            :empty-description="$isSearch ? 'No suppliers match this search.' : 'Create a supplier record for this business.'"
        >
            @unless ($isSearch)
                <x-slot:emptyAction>
                    <x-ui.button href="{{ route('suppliers.create') }}">Add supplier</x-ui.button>
                </x-slot:emptyAction>
            @endunless

            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Name</x-tables.table-cell>
                        <x-tables.table-cell header>Phone</x-tables.table-cell>
                        <x-tables.table-cell header>Status</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($suppliers as $supplier)
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <a href="{{ route('suppliers.edit', $supplier) }}" class="font-medium text-foreground hover:text-primary-700">
                                    {{ $supplier->name }}
                                </a>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="text-muted">{{ $supplier->phone ?: '—' }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($supplier->is_active)
                                    <x-ui.badge tone="success">Active</x-ui.badge>
                                @else
                                    <x-ui.badge tone="neutral">Inactive</x-ui.badge>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <x-tables.table-actions>
                                    <x-ui.button variant="ghost" size="sm" href="{{ route('suppliers.edit', $supplier) }}">
                                        Edit
                                    </x-ui.button>
                                </x-tables.table-actions>
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>

            <x-slot:footer>
                {{ $suppliers->links() }}
            </x-slot:footer>
        </x-tables.data-table>
    </x-layout.content-container>
</x-layout.app>

@php
    $isSearch = filled($search);
@endphp

<x-layout.app title="Customers">
    <x-layout.content-container>
        <x-layout.page-header
            title="Customers"
            description="Manage customer records for this business."
        >
            <x-slot:primaryAction>
                <x-ui.button href="{{ route('customers.create') }}">
                    <x-ui.icon name="plus" class="h-4 w-4" />
                    Add customer
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <x-layout.list-toolbar>
            <form method="get" action="{{ route('customers.index') }}" class="min-w-0 flex-1 sm:max-w-md">
                <label for="customer-search" class="sr-only">Search customers</label>
                <x-forms.search-input
                    id="customer-search"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search by name or phone"
                />
            </form>
            @if ($isSearch)
                <x-ui.button variant="ghost" size="sm" href="{{ route('customers.index') }}">
                    Clear search
                </x-ui.button>
            @endif
        </x-layout.list-toolbar>

        <x-tables.data-table
            :empty="$customers->total() === 0"
            :empty-title="$isSearch ? 'No customers found' : 'No customers yet'"
            :empty-description="$isSearch ? 'No customers match this search.' : 'Create a customer record for this business.'"
        >
            @unless ($isSearch)
                <x-slot:emptyAction>
                    <x-ui.button href="{{ route('customers.create') }}">Add customer</x-ui.button>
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
                    @foreach ($customers as $customer)
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <a href="{{ route('customers.edit', $customer) }}" class="font-medium text-foreground hover:text-primary-700">
                                    {{ $customer->name }}
                                </a>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="text-muted">{{ $customer->phone ?: '—' }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($customer->is_active)
                                    <x-ui.badge tone="success">Active</x-ui.badge>
                                @else
                                    <x-ui.badge tone="neutral">Inactive</x-ui.badge>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <x-tables.table-actions>
                                    <x-ui.button variant="ghost" size="sm" href="{{ route('customers.edit', $customer) }}">
                                        Edit
                                    </x-ui.button>
                                </x-tables.table-actions>
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>

            <x-slot:footer>
                {{ $customers->links() }}
            </x-slot:footer>
        </x-tables.data-table>
    </x-layout.content-container>
</x-layout.app>

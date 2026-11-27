@php
    $isSearch = filled($search);
@endphp

<x-layout.app title="Expenses">
    <x-layout.content-container>
        <x-layout.page-header
            title="Expenses"
            description="Record operating expenses for this business. Amounts use fixed-precision money."
        >
            <x-slot:primaryAction>
                <x-ui.button href="{{ route('expenses.create') }}">
                    <x-ui.icon name="plus" class="h-4 w-4" />
                    Add expense
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <x-layout.list-toolbar>
            <form method="get" action="{{ route('expenses.index') }}" class="min-w-0 flex-1 sm:max-w-md">
                <label for="expense-search" class="sr-only">Search expenses</label>
                <x-forms.search-input
                    id="expense-search"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search by description"
                />
            </form>
            @if ($isSearch)
                <x-ui.button variant="ghost" size="sm" href="{{ route('expenses.index') }}">
                    Clear search
                </x-ui.button>
            @endif
        </x-layout.list-toolbar>

        <x-tables.data-table
            :empty="$expenses->total() === 0"
            :empty-title="$isSearch ? 'No expenses found' : 'No expenses yet'"
            :empty-description="$isSearch ? 'No expenses match this search.' : 'Record an operating expense for this business.'"
        >
            @unless ($isSearch)
                <x-slot:emptyAction>
                    <x-ui.button href="{{ route('expenses.create') }}">Add expense</x-ui.button>
                </x-slot:emptyAction>
            @endunless

            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Description</x-tables.table-cell>
                        <x-tables.table-cell header>Date</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Amount</x-tables.table-cell>
                        <x-tables.table-cell header>Status</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($expenses as $expense)
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <a href="{{ route('expenses.edit', $expense) }}" class="font-medium text-foreground hover:text-primary-700">
                                    {{ $expense->description }}
                                </a>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="text-muted">{{ $expense->occurred_on?->format('Y-m-d') }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <x-ui.money :amount="$expense->amount" :code="$expense->currency ?: $currency" size="sm" />
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($expense->is_active)
                                    <x-ui.badge tone="success">Active</x-ui.badge>
                                @else
                                    <x-ui.badge tone="neutral">Inactive</x-ui.badge>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <x-tables.table-actions>
                                    <x-ui.button variant="ghost" size="sm" href="{{ route('expenses.edit', $expense) }}">
                                        Edit
                                    </x-ui.button>
                                </x-tables.table-actions>
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>

            <x-slot:footer>
                {{ $expenses->links() }}
            </x-slot:footer>
        </x-tables.data-table>
    </x-layout.content-container>
</x-layout.app>

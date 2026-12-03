@php
    $isSearch = filled($search);
    $modalErrors = $errors->any() && old('ui_context') === 'modal';
    $openCreateModal = $modalErrors && blank(old('ui_expense_id'));
    $openEditExpenseId = $modalErrors ? old('ui_expense_id') : null;
    $timezoneHint = 'Dates are entered as calendar dates for this business ('.$timezone.').';
@endphp

<x-layout.app title="Expenses">
    <x-layout.content-container>
        <x-layout.page-header
            title="Expenses"
            description="Record operating expenses for this business. Amounts use fixed-precision money."
        >
            <x-slot:primaryAction>
                <x-expenses.quick-form-dialog
                    name="expense-create"
                    title="Add expense"
                    :description="'Record a business-owned operating expense. Currency follows this business ('.$currency.').'"
                    :action="route('expenses.store')"
                    method="post"
                    submit-label="Record expense"
                    :currency="$currency"
                    field-id-prefix="expense-create-"
                    :field-description="$openCreateModal ? old('description', '') : ''"
                    :field-amount="$openCreateModal ? old('amount', '') : ''"
                    :field-occurred-on="$openCreateModal ? old('occurred_on', $defaultOccurredOn) : $defaultOccurredOn"
                    :field-is-active="$openCreateModal ? (string) old('is_active', '1') === '1' : true"
                    :timezone-hint="$timezoneHint"
                    :open="$openCreateModal"
                    :show-errors="$openCreateModal"
                >
                    <x-slot:trigger>
                        <x-ui.button href="{{ route('expenses.create') }}" x-on:click.prevent="show()">
                            <x-ui.icon name="plus" class="h-4 w-4" />
                            Add expense
                        </x-ui.button>
                    </x-slot:trigger>
                </x-expenses.quick-form-dialog>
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
                    <x-ui.button
                        href="{{ route('expenses.create') }}"
                        x-on:click.prevent="$dispatch('sellora-dialog-open', 'expense-create')"
                    >
                        Add expense
                    </x-ui.button>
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
                        @php
                            $editingThis = $modalErrors
                                && (string) $openEditExpenseId === (string) $expense->id;
                            $rowCurrency = $expense->currency ?: $currency;
                        @endphp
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
                                <x-ui.money :amount="$expense->amount" :code="$rowCurrency" size="sm" />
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
                                    <x-expenses.quick-form-dialog
                                        :name="'expense-edit-'.$expense->id"
                                        title="Edit expense"
                                        :description="'Update a business-owned expense record. Dates use '.$timezone.'.'"
                                        :action="route('expenses.update', $expense)"
                                        method="put"
                                        submit-label="Save changes"
                                        :currency="$rowCurrency"
                                        :field-id-prefix="'expense-edit-'.$expense->id.'-'"
                                        :field-description="$editingThis ? old('description', $expense->description) : $expense->description"
                                        :field-amount="$editingThis ? old('amount', (string) $expense->amount) : (string) $expense->amount"
                                        :field-occurred-on="$editingThis ? old('occurred_on', $expense->occurred_on?->format('Y-m-d')) : $expense->occurred_on?->format('Y-m-d')"
                                        :field-is-active="$editingThis ? (string) old('is_active', $expense->is_active ? '1' : '0') === '1' : (bool) $expense->is_active"
                                        :timezone-hint="$timezoneHint"
                                        :open="$editingThis"
                                        :expense-id="$expense->id"
                                        :show-errors="$editingThis"
                                    >
                                        <x-slot:trigger>
                                            <x-ui.button
                                                variant="ghost"
                                                size="sm"
                                                href="{{ route('expenses.edit', $expense) }}"
                                                x-on:click.prevent="show()"
                                            >
                                                Edit
                                            </x-ui.button>
                                        </x-slot:trigger>
                                    </x-expenses.quick-form-dialog>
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

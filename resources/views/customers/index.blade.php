@php
    $isSearch = filled($search);
    $modalErrors = $errors->any() && old('ui_context') === 'modal';
    $openCreateModal = $modalErrors && blank(old('ui_customer_id'));
    $openEditCustomerId = $modalErrors ? old('ui_customer_id') : null;
@endphp

<x-layout.app title="Customers">
    <x-layout.content-container>
        <x-layout.page-header
            title="Customers"
            description="Manage customer records for this business."
        >
            <x-slot:primaryAction>
                <x-customers.quick-form-dialog
                    name="customer-create"
                    title="Add customer"
                    description="Create a business-owned customer record."
                    :action="route('customers.store')"
                    method="post"
                    submit-label="Create customer"
                    field-id-prefix="customer-create-"
                    :field-name="$openCreateModal ? old('name', '') : ''"
                    :field-phone="$openCreateModal ? old('phone', '') : ''"
                    :field-is-active="$openCreateModal ? (string) old('is_active', '1') === '1' : true"
                    :open="$openCreateModal"
                    :show-errors="$openCreateModal"
                >
                    <x-slot:trigger>
                        <x-ui.button href="{{ route('customers.create') }}" x-on:click.prevent="show()">
                            <x-ui.icon name="plus" class="h-4 w-4" />
                            Add customer
                        </x-ui.button>
                    </x-slot:trigger>
                </x-customers.quick-form-dialog>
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
                    <x-ui.button
                        href="{{ route('customers.create') }}"
                        x-on:click.prevent="$dispatch('sellora-dialog-open', 'customer-create')"
                    >
                        Add customer
                    </x-ui.button>
                </x-slot:emptyAction>
            @endunless

            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Name</x-tables.table-cell>
                        <x-tables.table-cell header>Phone</x-tables.table-cell>
                        <x-tables.table-cell header>Confirmed spend</x-tables.table-cell>
                        <x-tables.table-cell header>Status</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($customers as $customer)
                        @php
                            $editingThis = $modalErrors
                                && (string) $openEditCustomerId === (string) $customer->id;
                            $spend = $spendIndex[$customer->id] ?? ['confirmed_order_count' => 0, 'total_spend' => '0.00'];
                        @endphp
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <a href="{{ route('customers.show', $customer) }}" class="font-medium text-foreground hover:text-primary-700">
                                    {{ $customer->name }}
                                </a>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="text-muted">{{ $customer->phone ?: '—' }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="text-sm">{{ $currency }} {{ $spend['total_spend'] }}</span>
                                <span class="block text-xs text-muted-foreground">{{ $spend['confirmed_order_count'] }} orders</span>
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
                                    <x-customers.quick-form-dialog
                                        :name="'customer-edit-'.$customer->id"
                                        title="Edit customer"
                                        description="Update a business-owned customer record."
                                        :action="route('customers.update', $customer)"
                                        method="put"
                                        submit-label="Save changes"
                                        :field-id-prefix="'customer-edit-'.$customer->id.'-'"
                                        :field-name="$editingThis ? old('name', $customer->name) : $customer->name"
                                        :field-phone="$editingThis ? old('phone', $customer->phone) : $customer->phone"
                                        :field-is-active="$editingThis ? (string) old('is_active', $customer->is_active ? '1' : '0') === '1' : (bool) $customer->is_active"
                                        :open="$editingThis"
                                        :customer-id="$customer->id"
                                        :show-errors="$editingThis"
                                    >
                                        <x-slot:trigger>
                                            <x-ui.button
                                                variant="ghost"
                                                size="sm"
                                                href="{{ route('customers.edit', $customer) }}"
                                                x-on:click.prevent="show()"
                                            >
                                                Edit
                                            </x-ui.button>
                                        </x-slot:trigger>
                                    </x-customers.quick-form-dialog>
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

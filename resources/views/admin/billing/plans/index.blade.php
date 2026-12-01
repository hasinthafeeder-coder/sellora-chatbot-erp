@php
    $isSearch = filled($search);
@endphp

<x-layout.admin title="Billing Plans">
    <x-layout.page-header
        title="AI usage billing plans"
        description="Configure monthly included allowance and extra-usage rates. Commercial values must be entered explicitly — nothing is invented as production pricing."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Billing plans'],
        ]"
    >
        <x-slot:secondaryActions>
            <x-ui.button href="{{ route('admin.billing.usage.index') }}" variant="ghost" size="sm">Usage</x-ui.button>
            <x-ui.button href="{{ route('admin.billing.assignments.create') }}" variant="secondary" size="sm">Assign plan</x-ui.button>
        </x-slot:secondaryActions>
        <x-slot:primaryAction>
            <x-ui.button href="{{ route('admin.billing.plans.create') }}" size="sm">Create plan</x-ui.button>
        </x-slot:primaryAction>
    </x-layout.page-header>

    <x-layout.list-toolbar>
        <form method="get" action="{{ route('admin.billing.plans.index') }}" class="min-w-0 flex-1 sm:max-w-md">
            <label for="plan-search" class="sr-only">Search plans</label>
            <x-forms.search-input
                id="plan-search"
                name="q"
                value="{{ $search }}"
                placeholder="Search by name or code"
            />
        </form>
    </x-layout.list-toolbar>

    <x-tables.data-table
        :empty="$plans->total() === 0"
        :empty-title="$isSearch ? 'No plans found' : 'No billing plans yet'"
        :empty-description="$isSearch ? 'No plans match this search.' : 'Create a plan before assigning tenants.'"
    >
        <x-tables.table>
            <x-tables.table-header>
                <x-tables.table-row>
                    <x-tables.table-cell header>Plan</x-tables.table-cell>
                    <x-tables.table-cell header>Unit</x-tables.table-cell>
                    <x-tables.table-cell header>Included</x-tables.table-cell>
                    <x-tables.table-cell header>Extra rate</x-tables.table-cell>
                    <x-tables.table-cell header>Status</x-tables.table-cell>
                    <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                </x-tables.table-row>
            </x-tables.table-header>
            <tbody>
                @foreach ($plans as $plan)
                    <x-tables.table-row>
                        <x-tables.table-cell>
                            <span class="font-medium text-foreground">{{ $plan->name }}</span>
                            <span class="text-helper mt-0.5 block">{{ $plan->code }}</span>
                        </x-tables.table-cell>
                        <x-tables.table-cell>{{ $plan->billing_unit->label() }}</x-tables.table-cell>
                        <x-tables.table-cell>{{ number_format($plan->included_units) }}</x-tables.table-cell>
                        <x-tables.table-cell>
                            {{ $plan->extra_unit_rate }} {{ $plan->currency }}
                        </x-tables.table-cell>
                        <x-tables.table-cell>
                            @if ($plan->is_active)
                                <x-ui.badge tone="success">Active</x-ui.badge>
                            @else
                                <x-ui.badge tone="neutral">Inactive</x-ui.badge>
                            @endif
                        </x-tables.table-cell>
                        <x-tables.table-cell class="text-right">
                            <x-tables.table-actions>
                                <x-ui.button href="{{ route('admin.billing.plans.edit', $plan) }}" variant="secondary" size="sm">
                                    Edit
                                </x-ui.button>
                                @if ($plan->is_active)
                                    <form method="post" action="{{ route('admin.billing.plans.deactivate', $plan) }}">
                                        @csrf
                                        <x-ui.button type="submit" variant="danger" size="sm">Deactivate</x-ui.button>
                                    </form>
                                @else
                                    <form method="post" action="{{ route('admin.billing.plans.activate', $plan) }}">
                                        @csrf
                                        <x-ui.button type="submit" variant="secondary" size="sm">Activate</x-ui.button>
                                    </form>
                                @endif
                            </x-tables.table-actions>
                        </x-tables.table-cell>
                    </x-tables.table-row>
                @endforeach
            </tbody>
        </x-tables.table>
        @if ($plans->hasPages())
            <div class="mt-4">{{ $plans->links() }}</div>
        @endif
    </x-tables.data-table>
</x-layout.admin>

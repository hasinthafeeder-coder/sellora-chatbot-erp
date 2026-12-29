@php
    $isSearch = filled($search);
@endphp

<x-layout.admin title="Business Directory">
    <x-layout.page-header
        title="Tenant business directory"
        description="Review business accounts and control activation status. This directory does not expose tenant catalog, orders, conversations, or credentials."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Business Directory'],
        ]"
    />

    <x-layout.list-toolbar>
        <form method="get" action="{{ route('admin.businesses.index') }}" class="min-w-0 flex-1 sm:max-w-md">
            <label for="business-search" class="sr-only">Search businesses</label>
            <x-forms.search-input
                id="business-search"
                name="q"
                value="{{ $search }}"
                placeholder="Search by business name"
            />
        </form>
        @if ($isSearch)
            <x-ui.button variant="ghost" size="sm" href="{{ route('admin.businesses.index') }}">
                Clear search
            </x-ui.button>
        @endif
    </x-layout.list-toolbar>

    <x-tables.data-table
        :empty="$businesses->total() === 0"
        :empty-title="$isSearch ? 'No businesses found' : 'No businesses yet'"
        :empty-description="$isSearch ? 'No businesses match this search.' : 'No tenant businesses have been registered yet.'"
    >
        <x-tables.table>
            <x-tables.table-header>
                <x-tables.table-row>
                    <x-tables.table-cell header>Business</x-tables.table-cell>
                    <x-tables.table-cell header>Status</x-tables.table-cell>
                    <x-tables.table-cell header>Created</x-tables.table-cell>
                    <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                </x-tables.table-row>
            </x-tables.table-header>
            <tbody>
                @foreach ($businesses as $business)
                    <x-tables.table-row>
                        <x-tables.table-cell>
                            <a href="{{ route('admin.businesses.show', $business) }}" class="font-medium text-foreground hover:underline">{{ $business->name }}</a>
                        </x-tables.table-cell>
                        <x-tables.table-cell>
                            @if ($business->is_active)
                                <x-ui.badge tone="success">Active</x-ui.badge>
                            @else
                                <x-ui.badge tone="neutral">Inactive</x-ui.badge>
                            @endif
                        </x-tables.table-cell>
                        <x-tables.table-cell>
                            <span class="text-sm text-muted">
                                {{ $business->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}
                            </span>
                        </x-tables.table-cell>
                        <x-tables.table-cell class="text-right">
                            <x-tables.table-actions>
                                <x-ui.button variant="ghost" size="sm" href="{{ route('admin.businesses.show', $business) }}">
                                    Manage
                                </x-ui.button>
                                @if ($business->is_active)
                                    <x-ui.confirm-action
                                        name="deactivate-business-{{ $business->id }}"
                                        title="Deactivate business account?"
                                        description="The business stays in the directory. Tenant data is not deleted."
                                        :action="route('admin.businesses.deactivate', $business)"
                                        confirm-label="Deactivate"
                                    >
                                        <x-slot:trigger>
                                            <x-ui.button type="button" variant="danger" size="sm">
                                                Deactivate
                                            </x-ui.button>
                                        </x-slot:trigger>
                                        Deactivate
                                        <span class="font-medium text-foreground">{{ $business->name }}</span>?
                                        Activation status changes only; memberships and tenant records are preserved.
                                    </x-ui.confirm-action>
                                @else
                                    <x-ui.confirm-action
                                        name="activate-business-{{ $business->id }}"
                                        title="Activate business account?"
                                        description="Members of an active business can use the tenant workspace again."
                                        :action="route('admin.businesses.activate', $business)"
                                        confirm-label="Activate"
                                        confirm-variant="secondary"
                                    >
                                        <x-slot:trigger>
                                            <x-ui.button type="button" variant="secondary" size="sm">
                                                Activate
                                            </x-ui.button>
                                        </x-slot:trigger>
                                        Activate
                                        <span class="font-medium text-foreground">{{ $business->name }}</span>?
                                    </x-ui.confirm-action>
                                @endif
                            </x-tables.table-actions>
                        </x-tables.table-cell>
                    </x-tables.table-row>
                @endforeach
            </tbody>
        </x-tables.table>

        <x-slot:footer>
            {{ $businesses->links() }}
        </x-slot:footer>
    </x-tables.data-table>
</x-layout.admin>

<x-layout.app title="Edit customer">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Edit customer"
            description="Update a business-owned customer record."
            :breadcrumbs="[
                ['label' => 'Customers', 'href' => route('customers.index')],
                ['label' => $customer->name],
            ]"
        >
            @if ($customer->is_active && auth()->user()->can('deactivate', $customer))
                <x-slot:secondaryActions>
                    <x-ui.confirm-action
                        name="deactivate-customer-{{ $customer->id }}"
                        title="Deactivate customer?"
                        description="Inactive customers remain available for historical reference."
                        :action="route('customers.deactivate', $customer)"
                        confirm-label="Deactivate"
                    >
                        <x-slot:trigger>
                            <x-ui.button type="button" variant="danger">Deactivate</x-ui.button>
                        </x-slot:trigger>
                        Deactivate
                        <span class="font-medium text-foreground">{{ $customer->name }}</span>?
                        This does not permanently delete the record.
                    </x-ui.confirm-action>
                </x-slot:secondaryActions>
            @endif
        </x-layout.page-header>

        <form method="post" action="{{ route('customers.update', $customer) }}" class="space-y-8">
            @csrf
            @method('PUT')

            <x-ui.card>
                <x-forms.form-section title="Customer details">
                    @include('customers.partials.form-fields', [
                        'idPrefix' => '',
                        'name' => old('name', $customer->name),
                        'phone' => old('phone', $customer->phone),
                        'isActive' => (string) old('is_active', $customer->is_active ? '1' : '0') === '1',
                    ])
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('customers.index') }}">Back to customers</x-ui.button>
                <x-ui.button type="submit">Save changes</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

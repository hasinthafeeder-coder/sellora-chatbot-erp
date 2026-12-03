<x-layout.app title="Add customer">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Add customer"
            description="Create a business-owned customer record."
            :breadcrumbs="[
                ['label' => 'Customers', 'href' => route('customers.index')],
                ['label' => 'Add customer'],
            ]"
        />

        <form method="post" action="{{ route('customers.store') }}" class="space-y-8">
            @csrf

            <x-ui.card>
                <x-forms.form-section title="Customer details">
                    @include('customers.partials.form-fields', [
                        'idPrefix' => '',
                        'name' => old('name', ''),
                        'phone' => old('phone', ''),
                        'isActive' => (string) old('is_active', '1') === '1',
                    ])
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('customers.index') }}">Cancel</x-ui.button>
                <x-ui.button type="submit">Create customer</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

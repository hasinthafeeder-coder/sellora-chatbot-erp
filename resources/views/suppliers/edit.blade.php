<x-layout.app title="Edit supplier">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Edit supplier"
            description="Update a business-owned supplier record."
            :breadcrumbs="[
                ['label' => 'Suppliers', 'href' => route('suppliers.index')],
                ['label' => $supplier->name],
            ]"
        >
            @if ($supplier->is_active)
                <x-slot:secondaryActions>
                    <x-ui.confirm-action
                        name="deactivate-supplier-{{ $supplier->id }}"
                        title="Deactivate supplier?"
                        description="Inactive suppliers remain available for historical reference."
                        :action="route('suppliers.deactivate', $supplier)"
                        confirm-label="Deactivate"
                    >
                        <x-slot:trigger>
                            <x-ui.button type="button" variant="danger">Deactivate</x-ui.button>
                        </x-slot:trigger>
                        Deactivate
                        <span class="font-medium text-foreground">{{ $supplier->name }}</span>?
                        This does not permanently delete the record.
                    </x-ui.confirm-action>
                </x-slot:secondaryActions>
            @endif
        </x-layout.page-header>

        <form method="post" action="{{ route('suppliers.update', $supplier) }}" class="space-y-8">
            @csrf
            @method('PUT')

            <x-ui.card>
                <x-forms.form-section title="Supplier details">
                    <x-forms.form-field label="Name" htmlFor="name" required :error="$errors->first('name')">
                        <x-forms.input
                            id="name"
                            name="name"
                            value="{{ old('name', $supplier->name) }}"
                            required
                            :invalid="$errors->has('name')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field label="Phone" htmlFor="phone" :error="$errors->first('phone')">
                        <x-forms.input
                            id="phone"
                            name="phone"
                            value="{{ old('phone', $supplier->phone) }}"
                            :invalid="$errors->has('phone')"
                        />
                    </x-forms.form-field>

                    <input type="hidden" name="is_active" value="0">
                    <x-forms.checkbox
                        id="is_active"
                        name="is_active"
                        value="1"
                        label="Active"
                        description="Inactive suppliers remain available for historical reference."
                        :checked="(string) old('is_active', $supplier->is_active ? '1' : '0') === '1'"
                    />
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('suppliers.index') }}">Back to suppliers</x-ui.button>
                <x-ui.button type="submit">Save changes</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

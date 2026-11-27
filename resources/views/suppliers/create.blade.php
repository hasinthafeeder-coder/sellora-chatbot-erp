<x-layout.app title="Add supplier">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Add supplier"
            description="Create a business-owned supplier record."
            :breadcrumbs="[
                ['label' => 'Suppliers', 'href' => route('suppliers.index')],
                ['label' => 'Add supplier'],
            ]"
        />

        <form method="post" action="{{ route('suppliers.store') }}" class="space-y-8">
            @csrf

            <x-ui.card>
                <x-forms.form-section title="Supplier details">
                    <x-forms.form-field label="Name" htmlFor="name" required :error="$errors->first('name')">
                        <x-forms.input
                            id="name"
                            name="name"
                            value="{{ old('name') }}"
                            required
                            :invalid="$errors->has('name')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field label="Phone" htmlFor="phone" :error="$errors->first('phone')">
                        <x-forms.input
                            id="phone"
                            name="phone"
                            value="{{ old('phone') }}"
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
                        :checked="(string) old('is_active', '1') === '1'"
                    />
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('suppliers.index') }}">Cancel</x-ui.button>
                <x-ui.button type="submit">Create supplier</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

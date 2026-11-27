<x-layout.app title="Add category">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Add category"
            description="Create a business-owned product category."
            :breadcrumbs="[
                ['label' => 'Categories', 'href' => route('categories.index')],
                ['label' => 'Add category'],
            ]"
        />

        <form method="post" action="{{ route('categories.store') }}" class="space-y-8">
            @csrf

            <x-ui.card>
                <x-forms.form-section title="Category details">
                    <x-forms.form-field label="Name" htmlFor="name" required :error="$errors->first('name')">
                        <x-forms.input
                            id="name"
                            name="name"
                            value="{{ old('name') }}"
                            required
                            :invalid="$errors->has('name')"
                        />
                    </x-forms.form-field>

                    <input type="hidden" name="is_active" value="0">
                    <x-forms.checkbox
                        id="is_active"
                        name="is_active"
                        value="1"
                        label="Active"
                        description="Inactive categories are hidden from new product assignments."
                        :checked="(string) old('is_active', '1') === '1'"
                    />
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('categories.index') }}">Cancel</x-ui.button>
                <x-ui.button type="submit">Create category</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

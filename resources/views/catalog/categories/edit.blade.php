<x-layout.app title="Edit category">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Edit category"
            description="Update a business-owned category."
            :breadcrumbs="[
                ['label' => 'Categories', 'href' => route('categories.index')],
                ['label' => $category->name],
            ]"
        >
            @if ($category->is_active)
                <x-slot:secondaryActions>
                    <x-ui.confirm-action
                        name="deactivate-category-{{ $category->id }}"
                        title="Deactivate category?"
                        description="Inactive categories remain historically referenced."
                        :action="route('categories.deactivate', $category)"
                        confirm-label="Deactivate"
                    >
                        <x-slot:trigger>
                            <x-ui.button type="button" variant="danger">Deactivate</x-ui.button>
                        </x-slot:trigger>
                        Deactivate
                        <span class="font-medium text-foreground">{{ $category->name }}</span>?
                        This does not permanently delete the category.
                    </x-ui.confirm-action>
                </x-slot:secondaryActions>
            @endif
        </x-layout.page-header>

        <form method="post" action="{{ route('categories.update', $category) }}" class="space-y-8">
            @csrf
            @method('PUT')

            <x-ui.card>
                <x-forms.form-section title="Category details">
                    <x-forms.form-field label="Name" htmlFor="name" required :error="$errors->first('name')">
                        <x-forms.input
                            id="name"
                            name="name"
                            value="{{ old('name', $category->name) }}"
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
                        description="Inactive categories remain historically referenced."
                        :checked="(string) old('is_active', $category->is_active ? '1' : '0') === '1'"
                    />
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('categories.index') }}">Back to categories</x-ui.button>
                <x-ui.button type="submit">Save changes</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

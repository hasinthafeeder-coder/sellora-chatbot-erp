@php
    $categoryOptions = collect([
        ['value' => '', 'label' => 'No category'],
    ])->concat(
        $categories->map(fn ($category) => [
            'value' => (string) $category->id,
            'label' => $category->name,
        ])
    )->all();
@endphp

<x-layout.app title="Add product">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Add product"
            description="Create a catalog product for the active business."
            :breadcrumbs="[
                ['label' => 'Products', 'href' => route('products.index')],
                ['label' => 'Add product'],
            ]"
        />

        <form method="post" action="{{ route('products.store') }}" class="space-y-8">
            @csrf

            <x-ui.card>
                <x-forms.form-section
                    title="Product details"
                    description="Products belong to the active business. SKUs must be unique within this business."
                >
                    <x-forms.form-field label="Name" htmlFor="name" required :error="$errors->first('name')">
                        <x-forms.input
                            id="name"
                            name="name"
                            value="{{ old('name') }}"
                            required
                            :invalid="$errors->has('name')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field label="SKU" htmlFor="sku" required :error="$errors->first('sku')">
                        <x-forms.input
                            id="sku"
                            name="sku"
                            value="{{ old('sku') }}"
                            required
                            :invalid="$errors->has('sku')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field label="Description" htmlFor="description" :error="$errors->first('description')">
                        <x-forms.textarea
                            id="description"
                            name="description"
                            :invalid="$errors->has('description')"
                        >{{ old('description') }}</x-forms.textarea>
                    </x-forms.form-field>

                    <x-forms.form-field label="Category" htmlFor="category_id" :error="$errors->first('category_id')" helper-text="Optional. Only categories from this business can be assigned.">
                        <x-forms.select
                            id="category_id"
                            name="category_id"
                            :options="$categoryOptions"
                            value="{{ old('category_id', '') }}"
                            :invalid="$errors->has('category_id')"
                        />
                    </x-forms.form-field>

                    <input type="hidden" name="is_active" value="0">
                    <x-forms.checkbox
                        id="is_active"
                        name="is_active"
                        value="1"
                        label="Active"
                        description="Inactive products stay in history but are hidden from the AI catalog."
                        :checked="(string) old('is_active', '1') === '1'"
                    />
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section
                    title="Initial pricing (optional)"
                    description="Selling price and cost price are separate. Leave blank to create the product without a variant. Stock is not adjusted here."
                >
                    <x-forms.form-field label="Variant name" htmlFor="variant_name" :error="$errors->first('variant_name')">
                        <x-forms.input
                            id="variant_name"
                            name="variant_name"
                            value="{{ old('variant_name') }}"
                            :invalid="$errors->has('variant_name')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field label="Variant SKU" htmlFor="variant_sku" :error="$errors->first('variant_sku')">
                        <x-forms.input
                            id="variant_sku"
                            name="variant_sku"
                            value="{{ old('variant_sku') }}"
                            :invalid="$errors->has('variant_sku')"
                        />
                    </x-forms.form-field>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-forms.form-field
                            label="Selling price ({{ $currency }})"
                            htmlFor="selling_price"
                            :error="$errors->first('selling_price')"
                        >
                            <x-forms.input
                                id="selling_price"
                                name="selling_price"
                                type="number"
                                step="0.01"
                                min="0"
                                value="{{ old('selling_price') }}"
                                :invalid="$errors->has('selling_price')"
                            />
                        </x-forms.form-field>

                        <x-forms.form-field
                            label="Cost price ({{ $currency }})"
                            htmlFor="cost_price"
                            :error="$errors->first('cost_price')"
                            helper-text="Internal only. Never shown to customers or AI replies."
                        >
                            <x-forms.input
                                id="cost_price"
                                name="cost_price"
                                type="number"
                                step="0.01"
                                min="0"
                                value="{{ old('cost_price') }}"
                                :invalid="$errors->has('cost_price')"
                            />
                        </x-forms.form-field>
                    </div>
                </x-forms.form-section>
            </x-ui.card>

            <p class="text-helper">You can add a product image after the product is created, from the edit page.</p>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('products.index') }}">Cancel</x-ui.button>
                <x-ui.button type="submit">Create product</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

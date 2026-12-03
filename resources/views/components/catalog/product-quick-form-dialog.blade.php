@props([
    'name',
    'title',
    'description' => null,
    'action',
    'method' => 'post',
    'submitLabel',
    'categories',
    'currency',
    'product' => null,
    'open' => false,
    'showErrors' => false,
])

@php
    $isPut = strtoupper((string) $method) === 'PUT';
    $fieldIdPrefix = $product ? 'product-edit-' . $product->id . '-' : 'product-create-';
    $categoryOptions = collect([['value' => '', 'label' => 'No category']])->concat(
        $categories->map(
            fn($category) => [
                'value' => (string) $category->id,
                'label' => $category->name,
            ],
        ),
    );

    if ($product?->category && !$categories->contains('id', $product->category_id)) {
        $categoryOptions->push([
            'value' => (string) $product->category_id,
            'label' => $product->category->name . ' (inactive)',
        ]);
    }

    $categoryOptions = $categoryOptions->all();
    $variants = $product?->variants ?? collect();
    $productName = $product?->name ?? '';
    $productSku = $product?->sku ?? '';
    $productDescription = $product?->description ?? '';
    $productCategoryId = $product?->category_id ?? '';
    $productIsActive = $product?->is_active ?? true;
@endphp

<x-ui.dialog :title="$title" :description="$description" :name="$name" :open="$open">
    @isset($trigger)
        <x-slot:trigger>
            {{ $trigger }}
        </x-slot:trigger>
    @endisset

    @if ($showErrors && $errors->any())
        <x-feedback.alert tone="danger" class="mb-4" title="Could not save product">
            Please correct the highlighted fields and try again.
        </x-feedback.alert>
    @endif

    <form method="post" action="{{ $action }}" class="space-y-5"
        x-on:submit="
            if ($el.dataset.submitting === '1') {
                $event.preventDefault();
                return;
            }
            $el.dataset.submitting = '1';
            const submitButton = $el.querySelector('[type=submit]');
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.setAttribute('aria-busy', 'true');
            }
        ">
        @csrf
        @if ($isPut)
            @method('PUT')
        @endif

        <input type="hidden" name="ui_context" value="modal">
        @if ($product)
            <input type="hidden" name="ui_product_id" value="{{ $product->id }}">
        @endif

        <x-forms.form-field label="Name" :html-for="$fieldIdPrefix . 'name'" required :error="$showErrors ? $errors->first('name') : null">
            <x-forms.input :id="$fieldIdPrefix . 'name'" name="name" :value="$showErrors ? old('name', $productName) : $productName" required :invalid="$showErrors && $errors->has('name')"
                :autofocus="!$product" />
        </x-forms.form-field>

        <x-forms.form-field label="SKU" :html-for="$fieldIdPrefix . 'sku'" required :error="$showErrors ? $errors->first('sku') : null">
            <x-forms.input :id="$fieldIdPrefix . 'sku'" name="sku" :value="$showErrors ? old('sku', $productSku) : $productSku" required :invalid="$showErrors && $errors->has('sku')" />
        </x-forms.form-field>

        <x-forms.form-field label="Description" :html-for="$fieldIdPrefix . 'description'" :error="$showErrors ? $errors->first('description') : null">
            <x-forms.textarea :id="$fieldIdPrefix . 'description'" name="description"
                :invalid="$showErrors && $errors->has('description')">{{ $showErrors ? old('description', $productDescription) : $productDescription }}</x-forms.textarea>
        </x-forms.form-field>

        <x-forms.form-field label="Category" :html-for="$fieldIdPrefix . 'category_id'" :error="$showErrors ? $errors->first('category_id') : null">
            <x-forms.select :id="$fieldIdPrefix . 'category_id'" name="category_id" :options="$categoryOptions" :value="$showErrors ? old('category_id', $productCategoryId) : $productCategoryId"
                :invalid="$showErrors && $errors->has('category_id')" />
        </x-forms.form-field>

        <div>
            <input type="hidden" name="is_active" value="0">
            <x-forms.checkbox :id="$fieldIdPrefix . 'is_active'" name="is_active" value="1" label="Active"
                description="Inactive products are hidden from the AI catalog." :checked="(string) ($showErrors ? old('is_active', $productIsActive ? '1' : '0') : ($productIsActive ? '1' : '0')) === '1'" />
        </div>

        @if (!$product)
            <div class="space-y-4 border-t border-border pt-4">
                <h3 class="text-label">Initial pricing (optional)</h3>
                <x-forms.form-field label="Variant name" :html-for="$fieldIdPrefix . 'variant_name'" :error="$showErrors ? $errors->first('variant_name') : null">
                    <x-forms.input :id="$fieldIdPrefix . 'variant_name'" name="variant_name" :value="$showErrors ? old('variant_name', '') : ''" :invalid="$showErrors && $errors->has('variant_name')" />
                </x-forms.form-field>

                <x-forms.form-field label="Variant SKU" :html-for="$fieldIdPrefix . 'variant_sku'" :error="$showErrors ? $errors->first('variant_sku') : null">
                    <x-forms.input :id="$fieldIdPrefix . 'variant_sku'" name="variant_sku" :value="$showErrors ? old('variant_sku', '') : ''" :invalid="$showErrors && $errors->has('variant_sku')" />
                </x-forms.form-field>

                <div class="grid gap-4 sm:grid-cols-2">
                    <x-forms.form-field label="Selling price ({{ $currency }})" :html-for="$fieldIdPrefix . 'selling_price'"
                        :error="$showErrors ? $errors->first('selling_price') : null">
                        <x-forms.input :id="$fieldIdPrefix . 'selling_price'" name="selling_price" type="number" step="0.01"
                            min="0" :value="$showErrors ? old('selling_price', '') : ''" :invalid="$showErrors && $errors->has('selling_price')" />
                    </x-forms.form-field>

                    <x-forms.form-field label="Cost price ({{ $currency }})" :html-for="$fieldIdPrefix . 'cost_price'" :error="$showErrors ? $errors->first('cost_price') : null"
                        helper-text="Internal only. Not shown to customers or AI replies.">
                        <x-forms.input :id="$fieldIdPrefix . 'cost_price'" name="cost_price" type="number" step="0.01" min="0"
                            :value="$showErrors ? old('cost_price', '') : ''" :invalid="$showErrors && $errors->has('cost_price')" />
                    </x-forms.form-field>
                </div>
            </div>
        @else
            <div class="space-y-4 border-t border-border pt-4">
                <h3 class="text-label">Variants and pricing</h3>
                @forelse ($variants as $index => $variant)
                    <div class="space-y-4 rounded-md border border-border p-3">
                        <input type="hidden" name="variants[{{ $index }}][id]" value="{{ $variant->id }}">
                        <x-forms.form-field label="Variant name" :html-for="$fieldIdPrefix . 'variant-' . $index . '-name'" required :error="$showErrors ? $errors->first('variants.' . $index . '.name') : null">
                            <x-forms.input :id="$fieldIdPrefix . 'variant-' . $index . '-name'" name="variants[{{ $index }}][name]"
                                :value="$showErrors
                                    ? old('variants.' . $index . '.name', $variant->name)
                                    : $variant->name" required :invalid="$showErrors && $errors->has('variants.' . $index . '.name')" />
                        </x-forms.form-field>
                        <x-forms.form-field label="Variant SKU" :html-for="$fieldIdPrefix . 'variant-' . $index . '-sku'" required :error="$showErrors ? $errors->first('variants.' . $index . '.sku') : null">
                            <x-forms.input :id="$fieldIdPrefix . 'variant-' . $index . '-sku'" name="variants[{{ $index }}][sku]"
                                :value="$showErrors
                                    ? old('variants.' . $index . '.sku', $variant->sku)
                                    : $variant->sku" required :invalid="$showErrors && $errors->has('variants.' . $index . '.sku')" />
                        </x-forms.form-field>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-forms.form-field label="Selling price ({{ $currency }})" :html-for="$fieldIdPrefix . 'variant-' . $index . '-price'" required
                                :error="$showErrors ? $errors->first('variants.' . $index . '.price') : null">
                                <x-forms.input :id="$fieldIdPrefix . 'variant-' . $index . '-price'" name="variants[{{ $index }}][price]"
                                    type="number" step="0.01" min="0" :value="$showErrors
                                        ? old('variants.' . $index . '.price', $variant->price)
                                        : $variant->price" required
                                    :invalid="$showErrors && $errors->has('variants.' . $index . '.price')" />
                            </x-forms.form-field>
                            <x-forms.form-field label="Cost price ({{ $currency }})" :html-for="$fieldIdPrefix . 'variant-' . $index . '-cost_price'"
                                :error="$showErrors ? $errors->first('variants.' . $index . '.cost_price') : null" helper-text="Internal only.">
                                <x-forms.input :id="$fieldIdPrefix . 'variant-' . $index . '-cost_price'" name="variants[{{ $index }}][cost_price]"
                                    type="number" step="0.01" min="0" :value="$showErrors
                                        ? old('variants.' . $index . '.cost_price', $variant->cost_price)
                                        : $variant->cost_price"
                                    :invalid="$showErrors && $errors->has('variants.' . $index . '.cost_price')" />
                            </x-forms.form-field>
                        </div>
                        <div>
                            <input type="hidden" name="variants[{{ $index }}][is_available]" value="0">
                            <x-forms.checkbox :id="$fieldIdPrefix . 'variant-' . $index . '-is_available'" name="variants[{{ $index }}][is_available]"
                                value="1" label="Available for sale" :checked="(string) ($showErrors ? old('variants.'.$index.'.is_available', $variant->is_available ? '1' : '0') : ($variant->is_available ? '1' : '0')) === '1'" />
                        </div>
                        <p class="text-helper">Current stock: {{ $variant->stock_quantity }}. Manage quantities in
                            Inventory.</p>
                    </div>
                @empty
                    <p class="text-helper">This product has no variants. The current catalog workflow does not add
                        variants here.</p>
                @endforelse
            </div>
        @endif

        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-border pt-4">
            <x-ui.button type="button" variant="secondary" x-on:click="hide()">
                Cancel
            </x-ui.button>
            <x-ui.button type="submit">
                {{ $submitLabel }}
            </x-ui.button>
        </div>
    </form>
</x-ui.dialog>

@php
    $categoryOptions = collect([
        ['value' => '', 'label' => 'No category'],
    ])->concat(
        $categories->map(fn ($category) => [
            'value' => (string) $category->id,
            'label' => $category->name,
        ])
    );

    if ($product->category && ! $categories->contains('id', $product->category_id)) {
        $categoryOptions->push([
            'value' => (string) $product->category_id,
            'label' => $product->category->name.' (inactive)',
        ]);
    }

    $categoryOptions = $categoryOptions->all();
@endphp

<x-layout.app title="Edit product">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Edit product"
            description="Update catalog details for the active business."
            :breadcrumbs="[
                ['label' => 'Products', 'href' => route('products.index')],
                ['label' => $product->name],
            ]"
        >
            @if ($product->is_active)
                <x-slot:secondaryActions>
                    <x-ui.confirm-action
                        name="deactivate-product-{{ $product->id }}"
                        title="Deactivate product?"
                        description="Inactive products remain available for historical reference."
                        :action="route('products.deactivate', $product)"
                        confirm-label="Deactivate"
                    >
                        <x-slot:trigger>
                            <x-ui.button type="button" variant="danger">Deactivate</x-ui.button>
                        </x-slot:trigger>
                        Deactivate
                        <span class="font-medium text-foreground">{{ $product->name }}</span>?
                        This does not permanently delete the product.
                    </x-ui.confirm-action>
                </x-slot:secondaryActions>
            @endif
        </x-layout.page-header>

        @if (session('success'))
            <x-feedback.alert tone="success" class="mb-4">{{ session('success') }}</x-feedback.alert>
        @endif

        @php
            $imageMaxMb = round(((int) config('sellora.media.product_image_max_bytes', 5242880)) / 1048576, 1);
            $hasImage = filled($product->image_path);
        @endphp

        <x-ui.card class="mb-8">
            <x-forms.form-section
                title="Product image"
                description="JPG, PNG or WebP, up to {{ $imageMaxMb }} MB. Images are private to this business and only shown to signed-in members."
            >
                @if ($hasImage)
                    <img
                        src="{{ route('products.image', $product) }}?v={{ $product->updated_at?->timestamp }}"
                        alt="Image of {{ $product->name }}"
                        class="h-48 w-48 rounded-xl border border-border bg-secondary-50 object-cover"
                    >
                @else
                    <x-feedback.empty-state
                        title="No image yet"
                        description="Upload a product photo to show it in the catalog."
                    />
                @endif

                <form method="post" action="{{ route('products.image.store', $product) }}" enctype="multipart/form-data" class="space-y-3">
                    @csrf
                    <x-forms.form-field
                        :label="$hasImage ? 'Replace image' : 'Upload image'"
                        htmlFor="product-image"
                        :error="$errors->first('image')"
                    >
                        <input
                            type="file"
                            name="image"
                            id="product-image"
                            accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                            required
                            class="block w-full text-sm text-foreground"
                        >
                    </x-forms.form-field>
                    <x-ui.button type="submit" variant="secondary">
                        {{ $hasImage ? 'Replace image' : 'Upload image' }}
                    </x-ui.button>
                </form>

                @if ($hasImage)
                    <form method="post" action="{{ route('products.image.destroy', $product) }}">
                        @csrf
                        @method('DELETE')
                        <x-ui.button type="submit" variant="danger">Remove image</x-ui.button>
                    </form>
                @endif
            </x-forms.form-section>
        </x-ui.card>

        <form method="post" action="{{ route('products.update', $product) }}" class="space-y-8">
            @csrf
            @method('PUT')

            <x-ui.card>
                <x-forms.form-section title="Product details">
                    <x-forms.form-field label="Name" htmlFor="name" required :error="$errors->first('name')">
                        <x-forms.input
                            id="name"
                            name="name"
                            value="{{ old('name', $product->name) }}"
                            required
                            :invalid="$errors->has('name')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field label="SKU" htmlFor="sku" required :error="$errors->first('sku')">
                        <x-forms.input
                            id="sku"
                            name="sku"
                            value="{{ old('sku', $product->sku) }}"
                            required
                            :invalid="$errors->has('sku')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field label="Description" htmlFor="description" :error="$errors->first('description')">
                        <x-forms.textarea
                            id="description"
                            name="description"
                            :invalid="$errors->has('description')"
                        >{{ old('description', $product->description) }}</x-forms.textarea>
                    </x-forms.form-field>

                    <x-forms.form-field label="Category" htmlFor="category_id" :error="$errors->first('category_id')">
                        <x-forms.select
                            id="category_id"
                            name="category_id"
                            :options="$categoryOptions"
                            value="{{ old('category_id', $product->category_id) }}"
                            :invalid="$errors->has('category_id')"
                        />
                    </x-forms.form-field>

                    <input type="hidden" name="is_active" value="0">
                    <x-forms.checkbox
                        id="is_active"
                        name="is_active"
                        value="1"
                        label="Active"
                        description="Inactive products remain historically referenced and are hidden from the AI catalog."
                        :checked="(string) old('is_active', $product->is_active ? '1' : '0') === '1'"
                    />
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section
                    title="Variants and pricing"
                    description="Selling price and cost price are distinct. Stock is read-only here — change quantities via Inventory movements."
                >
                    @forelse ($product->variants as $index => $variant)
                        <div class="space-y-4 rounded-xl border border-border bg-secondary-50/30 p-5">
                            <input type="hidden" name="variants[{{ $index }}][id]" value="{{ $variant->id }}">

                            <x-forms.form-field
                                label="Variant name"
                                :htmlFor="'variant_name_'.$index"
                                required
                                :error="$errors->first('variants.'.$index.'.name')"
                            >
                                <x-forms.input
                                    :id="'variant_name_'.$index"
                                    name="variants[{{ $index }}][name]"
                                    value="{{ old('variants.'.$index.'.name', $variant->name) }}"
                                    required
                                    :invalid="$errors->has('variants.'.$index.'.name')"
                                />
                            </x-forms.form-field>

                            <x-forms.form-field
                                label="Variant SKU"
                                :htmlFor="'variant_sku_'.$index"
                                required
                                :error="$errors->first('variants.'.$index.'.sku')"
                            >
                                <x-forms.input
                                    :id="'variant_sku_'.$index"
                                    name="variants[{{ $index }}][sku]"
                                    value="{{ old('variants.'.$index.'.sku', $variant->sku) }}"
                                    required
                                    :invalid="$errors->has('variants.'.$index.'.sku')"
                                />
                            </x-forms.form-field>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <x-forms.form-field
                                    label="Selling price ({{ $currency }})"
                                    :htmlFor="'variant_price_'.$index"
                                    required
                                    :error="$errors->first('variants.'.$index.'.price')"
                                >
                                    <x-forms.input
                                        :id="'variant_price_'.$index"
                                        name="variants[{{ $index }}][price]"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value="{{ old('variants.'.$index.'.price', $variant->price) }}"
                                        required
                                        :invalid="$errors->has('variants.'.$index.'.price')"
                                    />
                                </x-forms.form-field>

                                <x-forms.form-field
                                    label="Cost price ({{ $currency }})"
                                    :htmlFor="'variant_cost_'.$index"
                                    :error="$errors->first('variants.'.$index.'.cost_price')"
                                    helper-text="Internal only. Not exposed to AI or customers."
                                >
                                    <x-forms.input
                                        :id="'variant_cost_'.$index"
                                        name="variants[{{ $index }}][cost_price]"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value="{{ old('variants.'.$index.'.cost_price', $variant->cost_price) }}"
                                        :invalid="$errors->has('variants.'.$index.'.cost_price')"
                                    />
                                </x-forms.form-field>
                            </div>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <x-forms.form-field
                                    label="Minimum selling price ({{ $currency }})"
                                    :htmlFor="'variant_min_price_'.$index"
                                    :error="$errors->first('variants.'.$index.'.minimum_selling_price')"
                                    helper-text="Lowest price the chatbot may negotiate to. Leave blank for no negotiation (selling price is the floor)."
                                >
                                    <x-forms.input
                                        :id="'variant_min_price_'.$index"
                                        name="variants[{{ $index }}][minimum_selling_price]"
                                        type="number"
                                        step="0.01"
                                        min="0"
                                        value="{{ old('variants.'.$index.'.minimum_selling_price', $variant->minimum_selling_price) }}"
                                        :invalid="$errors->has('variants.'.$index.'.minimum_selling_price')"
                                    />
                                </x-forms.form-field>
                            </div>

                            <div class="grid gap-4 sm:grid-cols-2">
                                <x-forms.form-field
                                    label="Current stock (read-only)"
                                    :htmlFor="'variant_stock_'.$index"
                                    helper-text="Change stock via Inventory movements — catalog forms cannot mutate stock."
                                >
                                    <x-forms.input
                                        :id="'variant_stock_'.$index"
                                        type="number"
                                        value="{{ $variant->stock_quantity }}"
                                        disabled
                                        readonly
                                    />
                                </x-forms.form-field>

                                <div class="pt-6">
                                    <input type="hidden" name="variants[{{ $index }}][is_available]" value="0">
                                    <x-forms.checkbox
                                        :id="'variant_available_'.$index"
                                        name="variants[{{ $index }}][is_available]"
                                        value="1"
                                        label="Available for sale"
                                        :checked="(string) old('variants.'.$index.'.is_available', $variant->is_available ? '1' : '0') === '1'"
                                    />
                                </div>
                            </div>
                        </div>
                    @empty
                        <x-feedback.empty-state
                            title="No variants yet"
                            description="This product has no variants. Create one later when the variant workflow is locked, or recreate with optional initial pricing."
                        />
                    @endforelse
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('products.index') }}">Back to products</x-ui.button>
                <x-ui.button type="submit">Save changes</x-ui.button>
            </div>
        </form>

        @if ($product->variants->isNotEmpty())
            <x-ui.card class="mt-8">
                <x-forms.form-section
                    title="Variant images"
                    description="Optional. A variant image is preferred over the product image where a specific variant is shown."
                >
                    @foreach ($product->variants as $variant)
                        @php
                            $variantHasImage = filled($variant->image_path);
                            $variantErrorKey = 'variant_image_'.$variant->id;
                        @endphp
                        <div class="space-y-3 rounded-xl border border-border bg-secondary-50/30 p-5">
                            <p class="text-sm font-medium text-foreground">{{ $variant->name }}</p>

                            @if ($variantHasImage)
                                <img
                                    src="{{ route('products.variants.image', [$product, $variant]) }}?v={{ $variant->updated_at?->timestamp }}"
                                    alt="Image of {{ $product->name }} — {{ $variant->name }}"
                                    class="h-32 w-32 rounded-xl border border-border bg-secondary-50 object-cover"
                                >
                            @else
                                <p class="text-helper">No variant image.</p>
                            @endif

                            <form method="post" action="{{ route('products.variants.image.store', [$product, $variant]) }}" enctype="multipart/form-data" class="space-y-3">
                                @csrf
                                <x-forms.form-field
                                    :label="$variantHasImage ? 'Replace variant image' : 'Upload variant image'"
                                    :htmlFor="'variant-image-'.$variant->id"
                                    :error="$errors->first($variantErrorKey)"
                                >
                                    <input
                                        type="file"
                                        name="image"
                                        id="variant-image-{{ $variant->id }}"
                                        accept=".jpg,.jpeg,.png,.webp,image/jpeg,image/png,image/webp"
                                        required
                                        class="block w-full text-sm text-foreground"
                                    >
                                </x-forms.form-field>
                                <x-ui.button type="submit" variant="secondary" size="sm">
                                    {{ $variantHasImage ? 'Replace' : 'Upload' }}
                                </x-ui.button>
                            </form>

                            @if ($variantHasImage)
                                <form method="post" action="{{ route('products.variants.image.destroy', [$product, $variant]) }}">
                                    @csrf
                                    @method('DELETE')
                                    <x-ui.button type="submit" variant="danger" size="sm">Remove image</x-ui.button>
                                </form>
                            @endif
                        </div>
                    @endforeach
                </x-forms.form-section>
            </x-ui.card>
        @endif
    </x-layout.content-container>
</x-layout.app>

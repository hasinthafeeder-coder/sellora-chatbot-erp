@php
    $variantOptions = $variants->map(fn ($variant) => [
        'id' => $variant->id,
        'label' => trim(($variant->product?->name ?? 'Product').' — '.$variant->name.' ('.$variant->sku.')'),
        'cost_price' => (string) ($variant->cost_price ?? '0.00'),
        'sku' => $variant->sku,
    ])->values();

    $oldItems = collect(old('items', [['product_variant_id' => '', 'quantity' => 1, 'unit_cost' => '']]))
        ->map(fn ($item) => [
            'product_variant_id' => (string) ($item['product_variant_id'] ?? ''),
            'quantity' => (int) ($item['quantity'] ?? 1),
            'unit_cost' => (string) ($item['unit_cost'] ?? ''),
        ])
        ->values()
        ->all();
@endphp

<x-layout.app title="New purchase">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="New purchase"
            description="Enter purchase costs for this receipt. Creating a draft does not change stock until you receive it."
            :breadcrumbs="[
                ['label' => 'Purchases', 'href' => route('purchases.index')],
                ['label' => 'New purchase'],
            ]"
        />

        @if ($variants->isEmpty())
            <x-feedback.empty-state
                title="No purchasable variants"
                description="Add an active product with an available variant before creating a purchase."
            >
                <x-slot:action>
                    <x-ui.button href="{{ route('products.create') }}">Add product</x-ui.button>
                </x-slot:action>
            </x-feedback.empty-state>
        @else
            <form
                method="post"
                action="{{ route('purchases.store') }}"
                class="space-y-8"
                x-data="purchaseDraftForm(@js($variantOptions), @js($oldItems), @js($currency))"
            >
                @csrf

                <x-ui.card>
                    <x-forms.form-section
                        title="Supplier"
                        description="Optional. Supplier must belong to this business when selected."
                    >
                        <x-forms.form-field label="Supplier" htmlFor="supplier_id" :error="$errors->first('supplier_id')">
                            <x-forms.select
                                id="supplier_id"
                                name="supplier_id"
                                :invalid="$errors->has('supplier_id')"
                            >
                                <option value="">No supplier</option>
                                @foreach ($suppliers as $supplier)
                                    <option value="{{ $supplier->id }}" @selected((string) old('supplier_id') === (string) $supplier->id)>
                                        {{ $supplier->name }}
                                    </option>
                                @endforeach
                            </x-forms.select>
                        </x-forms.form-field>

                        <x-forms.form-field label="Notes" htmlFor="notes" :error="$errors->first('notes')">
                            <x-forms.textarea
                                id="notes"
                                name="notes"
                                :invalid="$errors->has('notes')"
                            >{{ old('notes') }}</x-forms.textarea>
                        </x-forms.form-field>
                    </x-forms.form-section>
                </x-ui.card>

                <x-ui.card>
                    <x-forms.form-section
                        title="Line items"
                        description="Purchase cost is recorded per line and kept historically. It is not the selling price."
                    >
                        @if ($errors->has('items') || $errors->has('items.*'))
                            <x-feedback.alert tone="danger" class="mb-4">
                                {{ $errors->first('items') ?: $errors->first('items.*') }}
                            </x-feedback.alert>
                        @endif

                        <div class="space-y-3">
                            <template x-for="(line, index) in lines" :key="index">
                                <div class="grid gap-3 rounded-lg border border-border bg-secondary-50/40 p-4 sm:grid-cols-[1fr_6rem_8rem_auto]">
                                    <div>
                                        <label class="text-label mb-1 block" x-bind:for="'variant-'+index">Variant</label>
                                        <x-forms.select
                                            x-bind:name="'items['+index+'][product_variant_id]'"
                                            x-bind:id="'variant-'+index"
                                            x-model="line.product_variant_id"
                                            x-on:change="suggestCost(line)"
                                            required
                                        >
                                            <option value="">Select variant</option>
                                            <template x-for="option in variants" :key="option.id">
                                                <option :value="String(option.id)" x-text="option.label"></option>
                                            </template>
                                        </x-forms.select>
                                    </div>
                                    <div>
                                        <label class="text-label mb-1 block" x-bind:for="'qty-'+index">Quantity</label>
                                        <x-forms.input
                                            type="number"
                                            min="1"
                                            step="1"
                                            required
                                            x-bind:name="'items['+index+'][quantity]'"
                                            x-bind:id="'qty-'+index"
                                            x-model.number="line.quantity"
                                        />
                                    </div>
                                    <div>
                                        <label class="text-label mb-1 block" x-bind:for="'cost-'+index">Purchase cost</label>
                                        <x-forms.input
                                            type="text"
                                            inputmode="decimal"
                                            required
                                            placeholder="0.00"
                                            x-bind:name="'items['+index+'][unit_cost]'"
                                            x-bind:id="'cost-'+index"
                                            x-model="line.unit_cost"
                                        />
                                    </div>
                                    <div class="flex items-end">
                                        <x-ui.button type="button" variant="ghost" size="sm" x-on:click="removeLine(index)" x-bind:disabled="lines.length === 1">
                                            Remove
                                        </x-ui.button>
                                    </div>
                                </div>
                            </template>
                        </div>

                        <div class="mt-5 flex flex-col gap-3 border-t border-border pt-4 sm:flex-row sm:items-center sm:justify-between">
                            <x-ui.button type="button" variant="secondary" size="sm" x-on:click="addLine()">
                                Add line
                            </x-ui.button>
                            <p class="text-body text-muted sm:text-right">
                                Estimated total
                                <span class="ml-2 font-financial text-base font-semibold text-foreground" x-text="formatMoney(estimatedTotal())"></span>
                            </p>
                        </div>
                    </x-forms.form-section>
                </x-ui.card>

                <div class="flex flex-wrap items-center justify-end gap-2 border-t border-border pt-6">
                    <x-ui.button variant="secondary" href="{{ route('purchases.index') }}">Cancel</x-ui.button>
                    <x-ui.button type="submit">Create draft purchase</x-ui.button>
                </div>
            </form>
        @endif
    </x-layout.content-container>
</x-layout.app>

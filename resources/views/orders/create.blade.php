@php
    $variantOptions = $variants->map(fn ($variant) => [
        'id' => $variant->id,
        'label' => trim(($variant->product?->name ?? 'Product').' — '.$variant->name.' ('.$variant->sku.')'),
        'price' => (string) $variant->price,
        'sku' => $variant->sku,
    ])->values();

    $oldItems = collect(old('items', [['product_variant_id' => '', 'quantity' => 1]]))
        ->map(fn ($item) => [
            'product_variant_id' => (string) ($item['product_variant_id'] ?? ''),
            'quantity' => (int) ($item['quantity'] ?? 1),
        ])
        ->values()
        ->all();
@endphp

<x-layout.app title="New draft order">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="New draft order"
            description="Prices and totals are calculated on the server from the catalog. Creating a draft does not change stock."
            :breadcrumbs="[
                ['label' => 'Orders', 'href' => route('orders.index')],
                ['label' => 'New draft order'],
            ]"
        />

        @if ($variants->isEmpty())
            <x-feedback.empty-state
                title="No sellable variants"
                description="Add an active product with an available variant before creating an order."
            >
                <x-slot:action>
                    <x-ui.button href="{{ route('products.create') }}">Add product</x-ui.button>
                </x-slot:action>
            </x-feedback.empty-state>
        @else
            <form
                method="post"
                action="{{ route('orders.store') }}"
                class="space-y-8"
                x-data="orderDraftForm(@js($variantOptions), @js($oldItems), @js($currency))"
            >
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) str()->uuid()) }}">

                <x-ui.card>
                    <x-forms.form-section
                        title="Line items"
                        description="Select catalog variants. Displayed prices are for reference only; the server re-reads selling prices on save."
                    >
                        @if ($errors->has('items') || $errors->has('items.*'))
                            <x-feedback.alert tone="danger" class="mb-4">
                                {{ $errors->first('items') ?: $errors->first('items.*') }}
                            </x-feedback.alert>
                        @endif

                        <div class="space-y-3">
                            <template x-for="(line, index) in lines" :key="index">
                                <div class="grid gap-3 rounded-lg border border-border bg-secondary-50/40 p-4 sm:grid-cols-[1fr_7rem_auto]">
                                    <div>
                                        <label class="text-label mb-1 block" x-bind:for="'variant-'+index">Variant</label>
                                        <x-forms.select
                                            x-bind:name="'items['+index+'][product_variant_id]'"
                                            x-bind:id="'variant-'+index"
                                            x-model="line.product_variant_id"
                                            required
                                        >
                                            <option value="">Select variant</option>
                                            <template x-for="option in variants" :key="option.id">
                                                <option :value="String(option.id)" x-text="option.label"></option>
                                            </template>
                                        </x-forms.select>
                                        <p class="text-helper mt-1" x-show="linePrice(line)" x-cloak x-text="'Catalog price: '+formatMoney(linePrice(line))"></p>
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
                                <span class="text-helper ml-1 block sm:inline">(server recalculates)</span>
                            </p>
                        </div>
                    </x-forms.form-section>
                </x-ui.card>

                <x-ui.card>
                    <x-forms.form-section
                        title="Customer details (optional)"
                        description="Link an active customer from this business, or leave blank for a walk-in draft. Linked name and phone are snapshotted on save."
                    >
                        <x-forms.form-field label="Customer" htmlFor="customer_id" :error="$errors->first('customer_id')">
                            <x-forms.select
                                id="customer_id"
                                name="customer_id"
                                :invalid="$errors->has('customer_id')"
                            >
                                <option value="">No customer</option>
                                @foreach ($customers as $customer)
                                    <option value="{{ $customer->id }}" @selected((string) old('customer_id') === (string) $customer->id)>
                                        {{ $customer->name }}@if ($customer->phone) — {{ $customer->phone }}@endif
                                    </option>
                                @endforeach
                            </x-forms.select>
                        </x-forms.form-field>

                        <x-forms.form-field
                            label="Customer name"
                            htmlFor="customer_name"
                            :error="$errors->first('customer_name')"
                            helper-text="Used when no customer is selected. Ignored when a customer is linked."
                        >
                            <x-forms.input
                                id="customer_name"
                                name="customer_name"
                                value="{{ old('customer_name') }}"
                                :invalid="$errors->has('customer_name')"
                            />
                        </x-forms.form-field>

                        <x-forms.form-field
                            label="Phone"
                            htmlFor="customer_phone"
                            :error="$errors->first('customer_phone')"
                            helper-text="Used when no customer is selected. Ignored when a customer is linked."
                        >
                            <x-forms.input
                                id="customer_phone"
                                name="customer_phone"
                                value="{{ old('customer_phone') }}"
                                :invalid="$errors->has('customer_phone')"
                            />
                        </x-forms.form-field>

                        <x-forms.form-field label="Delivery address" htmlFor="delivery_address" :error="$errors->first('delivery_address')">
                            <x-forms.textarea
                                id="delivery_address"
                                name="delivery_address"
                                :invalid="$errors->has('delivery_address')"
                            >{{ old('delivery_address') }}</x-forms.textarea>
                        </x-forms.form-field>

                        <x-forms.form-field
                            label="Payment method note"
                            htmlFor="payment_method"
                            :error="$errors->first('payment_method')"
                            helper-text="Optional label only (e.g. cash). Does not process payments."
                        >
                            <x-forms.input
                                id="payment_method"
                                name="payment_method"
                                value="{{ old('payment_method') }}"
                                :invalid="$errors->has('payment_method')"
                            />
                        </x-forms.form-field>

                        <x-forms.form-field
                            label="Delivery fee ({{ $currency }})"
                            htmlFor="delivery_fee_amount"
                            :error="$errors->first('delivery_fee_amount')"
                            helper-text="Optional. Leave blank to use the business knowledge fee when configured, or leave undetermined (never invented)."
                        >
                            <x-forms.input
                                id="delivery_fee_amount"
                                name="delivery_fee_amount"
                                type="number"
                                min="0"
                                step="0.01"
                                value="{{ old('delivery_fee_amount') }}"
                                :invalid="$errors->has('delivery_fee_amount')"
                            />
                        </x-forms.form-field>
                    </x-forms.form-section>
                </x-ui.card>

                <div class="flex flex-wrap items-center justify-end gap-2 border-t border-border pt-6">
                    <x-ui.button variant="secondary" href="{{ route('orders.index') }}">Cancel</x-ui.button>
                    <x-ui.button type="submit">Create draft order</x-ui.button>
                </div>
            </form>
        @endif
    </x-layout.content-container>
</x-layout.app>

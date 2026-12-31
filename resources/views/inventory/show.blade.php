@php
    use App\Domain\Inventory\Enums\StockMovementType;
@endphp

<x-layout.app title="Stock movements">
    <x-layout.content-container>
        <x-layout.page-header
            title="{{ $variant->name }}"
            description="Product: {{ $variant->product?->name ?? '—' }} · SKU {{ $variant->sku }}"
            :breadcrumbs="[
                ['label' => 'Inventory', 'href' => route('inventory.index')],
                ['label' => $variant->name],
            ]"
        />

        <x-ui.card class="mb-6 flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between">
            <div>
                <p class="text-helper font-medium tracking-wide uppercase">Current stock</p>
                <p class="mt-1 font-financial text-3xl tracking-tight text-foreground">{{ $variant->stock_quantity }}</p>
            </div>
            <div>
                @if ((int) $variant->stock_quantity > 0)
                    <x-ui.badge tone="success">In stock</x-ui.badge>
                @else
                    <x-ui.badge tone="danger">Out of stock</x-ui.badge>
                @endif
            </div>
        </x-ui.card>

        <div @class(['mb-8 grid gap-6', 'lg:grid-cols-2' => auth()->user()->can('catalog.manage')])>
            @can('catalog.manage')
            <x-ui.card>
                <x-forms.form-section
                    title="Record movement"
                    description="Every stock change is stored as an append-only movement. Mistakes are corrected with a compensating movement."
                >
                    <form
                        method="post"
                        action="{{ route('inventory.movements.store', $variant) }}"
                        class="space-y-4"
                        x-data="{ type: @js(old('movement_type', StockMovementType::Receipt->value)) }"
                    >
                        @csrf

                        <x-forms.form-field label="Movement type" htmlFor="movement_type" :error="$errors->first('movement_type')">
                            <x-forms.select
                                id="movement_type"
                                name="movement_type"
                                x-model="type"
                                :invalid="$errors->has('movement_type')"
                            >
                                @foreach ($movementTypes as $type)
                                    <option value="{{ $type->value }}" @selected(old('movement_type', StockMovementType::Receipt->value) === $type->value)>
                                        {{ str_replace('_', ' ', ucfirst($type->value)) }}
                                    </option>
                                @endforeach
                            </x-forms.select>
                        </x-forms.form-field>

                        <div x-show="type !== 'adjustment'" x-cloak>
                            <x-forms.form-field label="Quantity" htmlFor="quantity" :error="$errors->first('quantity')">
                                <x-forms.input
                                    id="quantity"
                                    name="quantity"
                                    type="number"
                                    min="1"
                                    step="1"
                                    value="{{ old('quantity') }}"
                                    :invalid="$errors->has('quantity')"
                                />
                            </x-forms.form-field>
                        </div>

                        <div x-show="type === 'adjustment'" x-cloak>
                            <x-forms.form-field
                                label="Quantity delta"
                                htmlFor="quantity_delta"
                                helper-text="Use a positive number to increase stock, or a negative number to decrease."
                                :error="$errors->first('quantity_delta')"
                            >
                                <x-forms.input
                                    id="quantity_delta"
                                    name="quantity_delta"
                                    type="number"
                                    step="1"
                                    value="{{ old('quantity_delta') }}"
                                    :invalid="$errors->has('quantity_delta')"
                                />
                            </x-forms.form-field>
                        </div>

                        <x-forms.form-field
                            label="Reason"
                            htmlFor="reason"
                            helper-text="Required for adjustments."
                            :error="$errors->first('reason')"
                        >
                            <x-forms.textarea
                                id="reason"
                                name="reason"
                                rows="3"
                                :invalid="$errors->has('reason')"
                            >{{ old('reason') }}</x-forms.textarea>
                        </x-forms.form-field>

                        <x-forms.form-field label="Reference (optional)" htmlFor="reference" :error="$errors->first('reference')">
                            <x-forms.input
                                id="reference"
                                name="reference"
                                type="text"
                                value="{{ old('reference') }}"
                                :invalid="$errors->has('reference')"
                            />
                        </x-forms.form-field>

                        <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) str()->uuid()) }}">

                        <div class="flex justify-end">
                            <x-ui.button type="submit">Record movement</x-ui.button>
                        </div>
                    </form>
                </x-forms.form-section>
            </x-ui.card>
            @endcan

            <x-ui.card>
                <x-forms.form-section
                    title="Movement history"
                    description="Append-only audit trail for this variant."
                >
                    <x-tables.data-table
                        :empty="$movements->total() === 0"
                        empty-title="No movements yet"
                        empty-description="Record an opening balance or receipt to start the audit trail."
                    >
                        <x-tables.table>
                            <x-tables.table-header>
                                <x-tables.table-row>
                                    <x-tables.table-cell header>When</x-tables.table-cell>
                                    <x-tables.table-cell header>Type</x-tables.table-cell>
                                    <x-tables.table-cell header class="text-right">Delta</x-tables.table-cell>
                                    <x-tables.table-cell header class="text-right">Result</x-tables.table-cell>
                                </x-tables.table-row>
                            </x-tables.table-header>
                            <tbody>
                                @foreach ($movements as $movement)
                                    <x-tables.table-row>
                                        <x-tables.table-cell>
                                            {{ $movement->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}
                                            @if ($movement->reason)
                                                <div class="mt-0.5 text-helper">{{ $movement->reason }}</div>
                                            @endif
                                        </x-tables.table-cell>
                                        <x-tables.table-cell>
                                            <x-ui.badge tone="neutral">{{ str_replace('_', ' ', $movement->movement_type->value) }}</x-ui.badge>
                                        </x-tables.table-cell>
                                        <x-tables.table-cell @class([
                                            'text-right font-financial',
                                            'text-success' => $movement->quantity_delta > 0,
                                            'text-danger' => $movement->quantity_delta < 0,
                                        ])>
                                            {{ $movement->quantity_delta > 0 ? '+'.$movement->quantity_delta : $movement->quantity_delta }}
                                        </x-tables.table-cell>
                                        <x-tables.table-cell class="text-right font-financial">
                                            {{ $movement->resulting_quantity }}
                                        </x-tables.table-cell>
                                    </x-tables.table-row>
                                @endforeach
                            </tbody>
                        </x-tables.table>

                        <x-slot:footer>
                            {{ $movements->links() }}
                        </x-slot:footer>
                    </x-tables.data-table>
                </x-forms.form-section>
            </x-ui.card>
        </div>
    </x-layout.content-container>
</x-layout.app>

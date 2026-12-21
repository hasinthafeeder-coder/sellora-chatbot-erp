<x-layout.app title="Delivery fees">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Delivery fee rules"
            description="Configure islandwide or location-based fees. Explicit order amounts still win. Fees are never invented when no rule matches."
            :breadcrumbs="[
                ['label' => 'Orders', 'href' => route('orders.index')],
                ['label' => 'Delivery fees'],
            ]"
        />

        <x-ui.card class="mb-8">
            <form method="post" action="{{ route('delivery-fees.store') }}" class="space-y-4 p-4">
                @csrf
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="match_type" class="text-label">Match type</label>
                        <x-forms.select
                            id="match_type"
                            name="match_type"
                            :value="old('match_type', 'islandwide')"
                            :options="[
                                ['value' => 'islandwide', 'label' => 'Islandwide'],
                                ['value' => 'district', 'label' => 'District'],
                                ['value' => 'city', 'label' => 'City'],
                                ['value' => 'postal', 'label' => 'Postal code'],
                            ]"
                        />
                    </div>
                    <div>
                        <label for="match_value" class="text-label">Match value</label>
                        <x-forms.input id="match_value" name="match_value" :value="old('match_value')" placeholder="Leave blank for islandwide" />
                    </div>
                    <div>
                        <label for="fee_amount" class="text-label">Fee ({{ $currency }})</label>
                        <x-forms.input id="fee_amount" name="fee_amount" :value="old('fee_amount')" />
                        @error('fee_amount')
                            <p class="mt-1 text-sm text-danger" role="alert">{{ $message }}</p>
                        @enderror
                    </div>
                    <div>
                        <label for="priority" class="text-label">Priority (lower first)</label>
                        <x-forms.input id="priority" type="number" name="priority" :value="old('priority', 100)" min="1" max="1000" />
                    </div>
                </div>
                <x-ui.button type="submit">Add rule</x-ui.button>
            </form>
        </x-ui.card>

        <x-tables.data-table
            :empty="$rules->isEmpty()"
            empty-title="No delivery fee rules"
            empty-description="Add an islandwide or location rule, or keep using the business knowledge flat fee."
        >
            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Type</x-tables.table-cell>
                        <x-tables.table-cell header>Value</x-tables.table-cell>
                        <x-tables.table-cell header>Fee</x-tables.table-cell>
                        <x-tables.table-cell header>Priority</x-tables.table-cell>
                        <x-tables.table-cell header>Status</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($rules as $rule)
                        <x-tables.table-row>
                            <x-tables.table-cell>{{ $rule->match_type }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $rule->match_value ?: '—' }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $currency }} {{ $rule->fee_amount }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $rule->priority }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $rule->is_active ? 'Active' : 'Inactive' }}</x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                @if ($rule->is_active)
                                    <form method="post" action="{{ route('delivery-fees.deactivate', $rule) }}">
                                        @csrf
                                        <x-ui.button type="submit" variant="danger" size="sm">Deactivate</x-ui.button>
                                    </form>
                                @endif
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>
        </x-tables.data-table>
    </x-layout.content-container>
</x-layout.app>

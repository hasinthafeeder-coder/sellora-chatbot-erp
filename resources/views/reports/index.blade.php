@php
    $hasFilters = ($filters['from'] ?? null) || ($filters['to'] ?? null);
@endphp

<x-layout.app title="Reports">
    <x-layout.content-container>
        <x-layout.page-header
            title="Reports"
            description="Sales, stock, expenses, and observed ad attribution for this business."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Reports'],
            ]"
        >
            <x-slot:primaryAction>
                <x-ui.button
                    variant="secondary"
                    href="{{ route('reports.sales-csv', request()->only(['from', 'to'])) }}"
                >
                    Export sales CSV
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        @if ($error)
            <x-feedback.alert tone="danger" class="mb-6" title="Invalid date range">
                {{ $error }}
            </x-feedback.alert>
        @endif

        <x-ui.card class="mb-4">
            <form method="get" action="{{ route('reports') }}" class="flex flex-wrap items-end gap-3 p-4" aria-label="Filter reports">
                <div class="flex flex-col gap-1.5">
                    <label for="reports-from" class="text-label">From</label>
                    <x-forms.input id="reports-from" type="date" name="from" :value="$filters['from'] ?? ''" />
                </div>
                <div class="flex flex-col gap-1.5">
                    <label for="reports-to" class="text-label">To</label>
                    <x-forms.input id="reports-to" type="date" name="to" :value="$filters['to'] ?? ''" />
                </div>
                <x-ui.button type="submit" variant="secondary">Apply</x-ui.button>
                @if ($hasFilters)
                    <x-ui.button variant="secondary" href="{{ route('reports') }}">Clear</x-ui.button>
                @endif
            </form>
        </x-ui.card>

        @if ($overview)
            <x-feedback.alert tone="info" class="mb-6" title="Profit unavailable">
                {{ $overview['profit']['reason'] }}
            </x-feedback.alert>

            <div class="mb-8 grid gap-4 md:grid-cols-3">
                <x-ui.card class="p-4">
                    <p class="text-label">Confirmed sales</p>
                    <p class="mt-2 text-2xl font-semibold text-foreground">{{ $overview['sales']['confirmed_order_count'] }}</p>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ $currency }} {{ $overview['sales']['gross_sales_total'] }} gross
                    </p>
                </x-ui.card>
                <x-ui.card class="p-4">
                    <p class="text-label">Stock on hand</p>
                    <p class="mt-2 text-2xl font-semibold text-foreground">{{ $overview['stock']['units_on_hand'] }}</p>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ $overview['stock']['available_skus'] }} available SKUs
                    </p>
                </x-ui.card>
                <x-ui.card class="p-4">
                    <p class="text-label">Expenses</p>
                    <p class="mt-2 text-2xl font-semibold text-foreground">{{ $currency }} {{ $overview['expenses']['expense_total'] }}</p>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ $overview['expenses']['expense_count'] }} active expenses in range
                    </p>
                </x-ui.card>
            </div>

            <x-layout.section title="Observed ad attribution">
                @php
                    $spend = $roasReport['spend'] ?? ($attribution['ad_spend'] ?? []);
                    $roas = $roasReport['roas'] ?? null;
                @endphp
                <x-feedback.alert tone="info" class="mb-4" title="Spend and ROAS">
                    @if (!empty($spend['available']))
                        Synchronized spend {{ $currency }} {{ $spend['spend_total'] }}.
                        @if ($roas && !empty($roas['available']))
                            ROAS {{ $roas['value'] }}.
                        @elseif ($roas)
                            {{ $roas['reason'] }}
                        @endif
                    @else
                        {{ $spend['reason'] ?? ($attribution['ad_spend']['reason'] ?? 'Ad spend sync unavailable.') }}
                        <a class="underline" href="{{ route('integrations.meta-ads.show') }}">Configure Meta Ads</a>
                    @endif
                </x-feedback.alert>

                <x-tables.data-table
                    :empty="count($attribution['items'] ?? []) === 0"
                    empty-title="No attributed confirmed sales"
                    empty-description="Attribution appears when WhatsApp referral identifiers are captured and linked to orders."
                >
                    <x-tables.table>
                        <x-tables.table-header>
                            <x-tables.table-row>
                                <x-tables.table-cell header>Source</x-tables.table-cell>
                                <x-tables.table-cell header>Quality</x-tables.table-cell>
                                <x-tables.table-cell header>Orders</x-tables.table-cell>
                                <x-tables.table-cell header class="text-right">Revenue</x-tables.table-cell>
                            </x-tables.table-row>
                        </x-tables.table-header>
                        <tbody>
                            @foreach ($attribution['items'] ?? [] as $row)
                                <x-tables.table-row>
                                    <x-tables.table-cell>
                                        {{ $row['source_type'] ?: 'unknown' }}
                                        @if ($row['source_id'])
                                            <span class="block text-sm text-muted-foreground">{{ $row['source_id'] }}</span>
                                        @endif
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>{{ $row['link_quality'] }}</x-tables.table-cell>
                                    <x-tables.table-cell>{{ $row['order_count'] }}</x-tables.table-cell>
                                    <x-tables.table-cell class="text-right">{{ $currency }} {{ $row['revenue_total'] }}</x-tables.table-cell>
                                </x-tables.table-row>
                            @endforeach
                        </tbody>
                    </x-tables.table>
                </x-tables.data-table>
            </x-layout.section>
        @endif
    </x-layout.content-container>
</x-layout.app>

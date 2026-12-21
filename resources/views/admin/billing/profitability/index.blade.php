<x-layout.admin title="Credits & profitability">
    <x-layout.page-header
        title="AI credits, cost & profitability"
        description="Period metrics from server-side ledgers. Estimates are labelled; unavailable expense categories are not invented."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Credits & profitability'],
        ]"
    />

    <div
        class="space-y-6"
        x-data
        x-init="setInterval(() => { if (!document.hidden) window.location.reload() }, {{ (int) ($refreshSeconds ?? 30) * 1000 }})"
    >
        <x-ui.card>
            <form method="get" action="{{ route('admin.billing.profitability.index') }}" class="grid gap-4 sm:grid-cols-4">
                <x-forms.form-field label="From" htmlFor="from">
                    <x-forms.input id="from" name="from" type="date" value="{{ $from }}" />
                </x-forms.form-field>
                <x-forms.form-field label="To" htmlFor="to">
                    <x-forms.input id="to" name="to" type="date" value="{{ $to }}" />
                </x-forms.form-field>
                <x-forms.form-field label="Business" htmlFor="business_id">
                    <x-forms.select id="business_id" name="business_id">
                        <option value="">All businesses</option>
                        @foreach ($businesses as $business)
                            <option value="{{ $business->id }}" @selected((string) $selectedBusinessId === (string) $business->id)>
                                {{ $business->name }}
                            </option>
                        @endforeach
                    </x-forms.select>
                </x-forms.form-field>
                <div class="flex items-end">
                    <x-ui.button type="submit">Filter</x-ui.button>
                </div>
            </form>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section
                title="Platform summary"
                description="Period {{ $summary['period']['from'] }} → {{ $summary['period']['to'] }} ({{ $summary['period']['timezone'] }}, {{ $summary['period']['currency'] }})."
            >
                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div>
                        <dt class="text-helper">Active paid subscriptions</dt>
                        <dd class="font-medium">{{ $summary['active_paid_subscriptions'] }}</dd>
                    </div>
                    <div>
                        <dt class="text-helper">Recognized subscription revenue (est.)</dt>
                        <dd class="font-medium">{{ $summary['recognized_subscription_revenue']['amount'] }} LKR</dd>
                    </div>
                    <div>
                        <dt class="text-helper">Verified prepaid credit revenue (est.)</dt>
                        <dd class="font-medium">{{ $summary['verified_prepaid_credit_purchase_revenue']['amount'] }} LKR</dd>
                    </div>
                    <div>
                        <dt class="text-helper">Welcome credits issued (non-revenue)</dt>
                        <dd class="font-medium">{{ $summary['promotional_welcome_credits_issued']['amount'] }} LKR</dd>
                    </div>
                    <div>
                        <dt class="text-helper">AI requests</dt>
                        <dd class="font-medium">{{ number_format($summary['ai_request_count']) }}</dd>
                    </div>
                    <div>
                        <dt class="text-helper">Estimated provider cost</dt>
                        <dd class="font-medium">
                            {{ $summary['estimated_provider_cost']['amount'] }} LKR
                            <span class="text-helper">({{ $summary['estimated_provider_cost']['incomplete_count'] }} incomplete)</span>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-helper">Reconciled provider cost</dt>
                        <dd class="font-medium">{{ $summary['reconciled_provider_cost']['amount'] }} LKR</dd>
                    </div>
                    <div>
                        <dt class="text-helper">Estimated gross contribution</dt>
                        <dd class="font-medium">{{ $summary['estimated_gross_contribution']['amount'] }} LKR</dd>
                        <p class="text-helper">{{ $summary['estimated_gross_contribution']['formula'] }}</p>
                    </div>
                    <div>
                        <dt class="text-helper">Estimated net profit</dt>
                        <dd class="font-medium">{{ $summary['estimated_net_profit']['amount'] }} LKR</dd>
                        <p class="text-helper">{{ $summary['estimated_net_profit']['note'] }}</p>
                    </div>
                </dl>
            </x-forms.form-section>
        </x-ui.card>

        <x-layout.section title="Per-business usage" description="Paginated live view. Open a business for attempt-level detail.">
            <x-tables.data-table
                :empty="$paginator->total() === 0"
                empty-title="No businesses"
                empty-description="Create a business to see credit metering rows."
            >
                <x-tables.table>
                    <x-tables.table-header>
                        <x-tables.table-row>
                            <x-tables.table-cell header>Business</x-tables.table-cell>
                            <x-tables.table-cell header>Subscription</x-tables.table-cell>
                            <x-tables.table-cell header>Spendable</x-tables.table-cell>
                            <x-tables.table-cell header>Credit debits</x-tables.table-cell>
                            <x-tables.table-cell header>Est. provider cost</x-tables.table-cell>
                            <x-tables.table-cell header>Gross contrib.</x-tables.table-cell>
                            <x-tables.table-cell header>Net profit</x-tables.table-cell>
                            <x-tables.table-cell header></x-tables.table-cell>
                        </x-tables.table-row>
                    </x-tables.table-header>
                    <tbody>
                        @foreach ($rows as $row)
                            <x-tables.table-row>
                                <x-tables.table-cell>
                                    {{ $row['business_name'] }}
                                    <div class="text-helper">#{{ $row['business_id'] }}</div>
                                </x-tables.table-cell>
                                <x-tables.table-cell>{{ $row['subscription_status'] }}</x-tables.table-cell>
                                <x-tables.table-cell>{{ $row['spendable_credits'] }}</x-tables.table-cell>
                                <x-tables.table-cell>{{ $row['customer_credit_debits'] }}</x-tables.table-cell>
                                <x-tables.table-cell>
                                    {{ $row['estimated_provider_cost'] }}
                                    @if ($row['incomplete_cost_count'] > 0)
                                        <span class="text-helper">({{ $row['incomplete_cost_count'] }} incomplete)</span>
                                    @endif
                                </x-tables.table-cell>
                                <x-tables.table-cell>{{ $row['estimated_gross_contribution'] }}</x-tables.table-cell>
                                <x-tables.table-cell>
                                    <span class="text-helper">{{ $row['net_profit_status'] }}</span>
                                </x-tables.table-cell>
                                <x-tables.table-cell>
                                    <x-ui.button
                                        href="{{ route('admin.billing.profitability.show', $row['business_id']) }}?from={{ $from }}&to={{ $to }}"
                                        variant="secondary"
                                        size="sm"
                                    >
                                        Detail
                                    </x-ui.button>
                                </x-tables.table-cell>
                            </x-tables.table-row>
                        @endforeach
                    </tbody>
                </x-tables.table>
            </x-tables.data-table>
            <div class="mt-4">{{ $paginator->links() }}</div>
        </x-layout.section>
    </div>
</x-layout.admin>

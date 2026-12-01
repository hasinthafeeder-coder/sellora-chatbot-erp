<x-layout.admin title="AI Usage Billing">
    <x-layout.page-header
        title="Tenant AI usage"
        description="Period summaries and immutable ledger events. Charges shown here are estimates until a finalized billing workflow exists."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Billing usage'],
        ]"
    >
        <x-slot:secondaryActions>
            <x-ui.button href="{{ route('admin.billing.plans.index') }}" variant="secondary" size="sm">Plans</x-ui.button>
        </x-slot:secondaryActions>
        <x-slot:primaryAction>
            <x-ui.button href="{{ route('admin.billing.assignments.create') }}" size="sm">Assign plan</x-ui.button>
        </x-slot:primaryAction>
    </x-layout.page-header>

    <x-ui.card class="mb-6">
        <form method="get" action="{{ route('admin.billing.usage.index') }}" class="grid gap-4 sm:grid-cols-3">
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
            <x-forms.form-field label="Period key (YYYY-MM)" htmlFor="period_key">
                <x-forms.input id="period_key" name="period_key" value="{{ $periodKey }}" placeholder="2026-11" />
            </x-forms.form-field>
            <div class="flex items-end">
                <x-ui.button type="submit">Filter</x-ui.button>
            </div>
        </form>
    </x-ui.card>

    @if ($overview)
        <x-ui.card class="mb-6">
            <x-forms.form-section title="Selected tenant overview" description="{{ $overview['estimate_label'] }}">
                @if (! $overview['configured'])
                    <x-feedback.empty-state
                        title="Unconfigured plan"
                        description="{{ $overview['message'] }}"
                    />
                @else
                    <dl class="grid gap-3 sm:grid-cols-2">
                        <div>
                            <dt class="text-helper">Plan</dt>
                            <dd class="font-medium">{{ $overview['plan']['name'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Period</dt>
                            <dd class="font-medium">{{ $overview['period']['period_key'] }} ({{ $overview['period']['timezone'] }})</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Usage / allowance</dt>
                            <dd class="font-medium">
                                {{ $overview['summary']['included_units_consumed'] }} / {{ $overview['summary']['included_allowance'] }}
                                ({{ $overview['summary']['remaining_allowance'] }} remaining)
                            </dd>
                        </div>
                        <div>
                            <dt class="text-helper">Estimated extra charges</dt>
                            <dd class="font-medium">
                                {{ $overview['summary']['estimated_extra_charges'] }} {{ $overview['summary']['currency'] }}
                                · {{ $overview['summary']['extra_billable_units'] }} extra units
                            </dd>
                        </div>
                    </dl>
                @endif
            </x-forms.form-section>
        </x-ui.card>
    @endif

    <x-layout.section title="Period summaries" description="Transactionally maintained counters with ledger-backed reconciliation.">
        <x-tables.data-table
            :empty="$summaries->total() === 0"
            empty-title="No period summaries"
            empty-description="Summaries appear after eligible usage is recorded."
        >
            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Business</x-tables.table-cell>
                        <x-tables.table-cell header>Period</x-tables.table-cell>
                        <x-tables.table-cell header>Eligible</x-tables.table-cell>
                        <x-tables.table-cell header>Included used</x-tables.table-cell>
                        <x-tables.table-cell header>Extra</x-tables.table-cell>
                        <x-tables.table-cell header>Est. charges</x-tables.table-cell>
                        <x-tables.table-cell header>Unconfigured skips</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($summaries as $summary)
                        <x-tables.table-row>
                            <x-tables.table-cell>{{ $summary->business?->name }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $summary->period_key }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $summary->total_eligible_units }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $summary->included_units_consumed }} / {{ $summary->included_allowance }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $summary->extra_billable_units }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $summary->estimated_extra_charges }} {{ $summary->currency }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $summary->unconfigured_skipped_units }}</x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>
            @if ($summaries->hasPages())
                <div class="mt-4">{{ $summaries->links() }}</div>
            @endif
        </x-tables.data-table>
    </x-layout.section>

    <x-ui.card class="mb-6">
        <x-forms.form-section
            title="Diagnostics"
            description="Billable unit successful_ai_reply remains pending business approval. Charges are estimates only."
        >
            <p class="text-body text-muted">
                Reconcile derived summaries against the immutable ledger with
                <code class="text-sm">php artisan sellora:reconcile-ai-usage-billing --business={{ $selectedBusinessId ?: 'ID' }} --period={{ $periodKey ?: 'YYYY-MM' }}</code>.
                Dry-run is the default; <code class="text-sm">--repair</code> updates summary rows only.
            </p>
        </x-forms.form-section>
    </x-ui.card>

    <x-layout.section title="Ledger events" description="Immutable usage, reversals, and safe diagnostic outcomes.">
        <x-tables.data-table
            :empty="$ledger->total() === 0"
            empty-title="No ledger events"
            empty-description="Eligible AI replies and reconciliation events appear here."
        >
            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>When</x-tables.table-cell>
                        <x-tables.table-cell header>Business</x-tables.table-cell>
                        <x-tables.table-cell header>Outcome</x-tables.table-cell>
                        <x-tables.table-cell header>Qty</x-tables.table-cell>
                        <x-tables.table-cell header>Included / Extra</x-tables.table-cell>
                        <x-tables.table-cell header>Charge</x-tables.table-cell>
                        <x-tables.table-cell header>Idempotency</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($ledger as $entry)
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                {{ $entry->usage_recorded_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}
                            </x-tables.table-cell>
                            <x-tables.table-cell>{{ $entry->business?->name }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $entry->processing_outcome->value }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $entry->quantity }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $entry->included_units_consumed }} / {{ $entry->extra_billable_units }}</x-tables.table-cell>
                            <x-tables.table-cell>{{ $entry->extra_charge_amount }} {{ $entry->currency_snapshot }}</x-tables.table-cell>
                            <x-tables.table-cell><code class="text-xs">{{ $entry->idempotency_key }}</code></x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>
            @if ($ledger->hasPages())
                <div class="mt-4">{{ $ledger->links() }}</div>
            @endif
        </x-tables.data-table>
    </x-layout.section>
</x-layout.admin>

@php
    $summary = $overview['summary'] ?? null;
    $plan = $overview['plan'] ?? null;
@endphp

<x-layout.app title="AI usage">
    <x-layout.content-container>
        <x-layout.page-header
            title="AI usage billing"
            description="{{ $overview['estimate_label'] }}"
            :breadcrumbs="[
                ['label' => 'Chatbot', 'href' => route('chatbot.index')],
                ['label' => 'AI usage'],
            ]"
        />

        @if (! $overview['configured'])
            <x-ui.card class="mb-6">
                <x-feedback.empty-state
                    title="No billing plan assigned"
                    description="{{ $overview['message'] }}"
                />
            </x-ui.card>
        @else
            <x-ui.card class="mb-6">
                <x-forms.form-section
                    title="Current period"
                    description="Allowance and charges for {{ $overview['period']['period_key'] }} ({{ $overview['period']['timezone'] }})."
                >
                    <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <div>
                            <dt class="text-helper">Plan</dt>
                            <dd class="font-medium text-foreground">{{ $plan['name'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Billing unit</dt>
                            <dd class="font-medium text-foreground">{{ $plan['billing_unit_label'] }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Extra rate</dt>
                            <dd class="font-medium text-foreground">{{ $plan['extra_unit_rate'] }} {{ $plan['currency'] }} / unit</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Included allowance</dt>
                            <dd class="font-medium text-foreground">{{ number_format($summary['included_allowance']) }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Usage consumed</dt>
                            <dd class="font-medium text-foreground">{{ number_format($summary['total_eligible_units']) }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Remaining allowance</dt>
                            <dd class="font-medium text-foreground">{{ number_format($summary['remaining_allowance']) }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Extra billable usage</dt>
                            <dd class="font-medium text-foreground">{{ number_format($summary['extra_billable_units']) }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Estimated extra charges</dt>
                            <dd class="font-medium text-foreground">
                                {{ $summary['estimated_extra_charges'] }} {{ $summary['currency'] }}
                            </dd>
                        </div>
                    </dl>
                </x-forms.form-section>
            </x-ui.card>
        @endif

        <x-ui.card>
            <x-forms.form-section
                title="Usage history"
                description="Safe event descriptions from the immutable ledger. Message contents are never shown here."
            >
                <x-tables.data-table
                    :empty="$ledger->total() === 0"
                    empty-title="No usage yet"
                    empty-description="Eligible AI replies in this period will appear here."
                >
                    <x-tables.table>
                        <x-tables.table-header>
                            <x-tables.table-row>
                                <x-tables.table-cell header>Date</x-tables.table-cell>
                                <x-tables.table-cell header>Event</x-tables.table-cell>
                                <x-tables.table-cell header>Qty</x-tables.table-cell>
                                <x-tables.table-cell header>Included / Extra</x-tables.table-cell>
                                <x-tables.table-cell header>Est. charge</x-tables.table-cell>
                                <x-tables.table-cell header>Outcome</x-tables.table-cell>
                            </x-tables.table-row>
                        </x-tables.table-header>
                        <tbody>
                            @foreach ($ledger as $entry)
                                <x-tables.table-row>
                                    <x-tables.table-cell>
                                        {{ $entry->usage_recorded_at?->timezone($business->timezone)->format('Y-m-d H:i') }}
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>
                                        {{ $entry->event_type->value }} · {{ $entry->billing_unit->label() }}
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>{{ $entry->quantity }}</x-tables.table-cell>
                                    <x-tables.table-cell>
                                        {{ $entry->included_units_consumed }} / {{ $entry->extra_billable_units }}
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>
                                        {{ $entry->extra_charge_amount }} {{ $entry->currency_snapshot }}
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>{{ $entry->processing_outcome->value }}</x-tables.table-cell>
                                </x-tables.table-row>
                            @endforeach
                        </tbody>
                    </x-tables.table>
                    @if ($ledger->hasPages())
                        <div class="mt-4">{{ $ledger->links() }}</div>
                    @endif
                </x-tables.data-table>
            </x-forms.form-section>
        </x-ui.card>
    </x-layout.content-container>
</x-layout.app>

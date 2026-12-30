<x-layout.admin title="Business billing detail">
    <x-layout.page-header
        title="{{ $business->name }}"
        description="Metered AI attempts, credit ledger context, and cost status. Provider credentials are never shown."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Credits & profitability', 'href' => route('admin.billing.profitability.index')],
            ['label' => $business->name],
        ]"
    />

    <div class="space-y-6">
        <x-ui.card>
            <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                <div>
                    <dt class="text-helper">Subscription</dt>
                    <dd class="font-medium">{{ $eligibility['code'] }}</dd>
                </div>
                <div>
                    <dt class="text-helper">Spendable credits</dt>
                    <dd class="font-medium">{{ $balance['spendable'] }} LKR</dd>
                </div>
                <div>
                    <dt class="text-helper">Reserved</dt>
                    <dd class="font-medium">{{ $balance['reserved'] }} LKR</dd>
                </div>
                <div>
                    <dt class="text-helper">Welcome remaining</dt>
                    <dd class="font-medium">{{ $balance['welcome_remaining'] }} LKR</dd>
                </div>
                <div>
                    <dt class="text-helper">Renewal remaining</dt>
                    <dd class="font-medium">{{ $balance['renewal_remaining'] }} LKR</dd>
                </div>
                <div>
                    <dt class="text-helper">Purchased remaining</dt>
                    <dd class="font-medium">{{ $balance['purchased_remaining'] }} LKR</dd>
                </div>
                <div>
                    <dt class="text-helper">Est. gross contribution</dt>
                    <dd class="font-medium">{{ $row['estimated_gross_contribution'] }} LKR</dd>
                </div>
                <div>
                    <dt class="text-helper">Net profit</dt>
                    <dd class="font-medium text-helper">{{ $row['net_profit_status'] }} — unavailable expense categories excluded</dd>
                </div>
            </dl>
            <x-ui.button class="mt-4" size="sm" variant="secondary" href="{{ route('admin.businesses.credits.create', $business) }}">Add credits</x-ui.button>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section title="Usage attempts" description="Period {{ $from }} → {{ $to }}.">
                <x-tables.data-table
                    :empty="$attempts->total() === 0"
                    empty-title="No attempts in period"
                    empty-description="Metered provider attempts will appear here."
                >
                    <x-tables.table>
                        <x-tables.table-header>
                            <x-tables.table-row>
                                <x-tables.table-cell header>When</x-tables.table-cell>
                                <x-tables.table-cell header>Provider / model</x-tables.table-cell>
                                <x-tables.table-cell header>Tokens in/out/think</x-tables.table-cell>
                                <x-tables.table-cell header>Est. cost</x-tables.table-cell>
                                <x-tables.table-cell header>Credit debit</x-tables.table-cell>
                                <x-tables.table-cell header>Rate / FX</x-tables.table-cell>
                                <x-tables.table-cell header>Outcome</x-tables.table-cell>
                            </x-tables.table-row>
                        </x-tables.table-header>
                        <tbody>
                            @foreach ($attempts as $attempt)
                                <x-tables.table-row>
                                    <x-tables.table-cell>
                                        {{ $attempt->occurred_at?->timezone('Asia/Colombo')->format('Y-m-d H:i') }}
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>
                                        {{ $attempt->provider }} / {{ $attempt->model }}
                                        <div class="text-helper">{{ $attempt->modality?->value }}</div>
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>
                                        {{ $attempt->input_tokens ?? '—' }} /
                                        {{ $attempt->output_tokens ?? '—' }} /
                                        {{ $attempt->thinking_tokens ?? '—' }}
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>
                                        @if ($attempt->estimated_provider_cost_lkr !== null)
                                            {{ $attempt->estimated_provider_cost_lkr }} LKR
                                            ({{ $attempt->provider_cost_status?->value }})
                                        @else
                                            incomplete
                                        @endif
                                        @if ($attempt->reconciled_provider_cost_lkr !== null)
                                            <div class="text-helper">Reconciled: {{ $attempt->reconciled_provider_cost_lkr }}</div>
                                        @endif
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>
                                        {{ $attempt->customer_credit_debit_lkr ?? '—' }}
                                        @if ($attempt->credit_conversion_multiplier)
                                            <div class="text-helper">× {{ $attempt->credit_conversion_multiplier }}</div>
                                        @endif
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>
                                        {{ $attempt->rate_card_version ?? '—' }} /
                                        {{ $attempt->fx_rate_version ?? '—' }}
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>{{ $attempt->outcome }}</x-tables.table-cell>
                                </x-tables.table-row>
                            @endforeach
                        </tbody>
                    </x-tables.table>
                </x-tables.data-table>
                <div class="mt-4">{{ $attempts->links() }}</div>
            </x-forms.form-section>
        </x-ui.card>
    </div>
</x-layout.admin>

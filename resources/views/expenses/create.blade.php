<x-layout.app title="Add expense">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Add expense"
            description="Record a business-owned operating expense. Currency follows this business ({{ $currency }})."
            :breadcrumbs="[
                ['label' => 'Expenses', 'href' => route('expenses.index')],
                ['label' => 'Add expense'],
            ]"
        />

        <form method="post" action="{{ route('expenses.store') }}" class="space-y-8">
            @csrf

            <x-ui.card>
                <x-forms.form-section
                    title="Expense details"
                    description="Dates are entered as calendar dates for this business ({{ $timezone }})."
                >
                    @include('expenses.partials.form-fields', [
                        'idPrefix' => '',
                        'currency' => $currency,
                        'description' => old('description', ''),
                        'amount' => old('amount', ''),
                        'occurredOn' => old('occurred_on', $defaultOccurredOn),
                        'isActive' => (string) old('is_active', '1') === '1',
                    ])
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('expenses.index') }}">Cancel</x-ui.button>
                <x-ui.button type="submit">Record expense</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

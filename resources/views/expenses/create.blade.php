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
                    <x-forms.form-field label="Description" htmlFor="description" required :error="$errors->first('description')">
                        <x-forms.input
                            id="description"
                            name="description"
                            value="{{ old('description') }}"
                            required
                            :invalid="$errors->has('description')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field
                        label="Amount ({{ $currency }})"
                        htmlFor="amount"
                        required
                        :error="$errors->first('amount')"
                    >
                        <x-forms.input
                            id="amount"
                            name="amount"
                            type="text"
                            inputmode="decimal"
                            value="{{ old('amount') }}"
                            required
                            :invalid="$errors->has('amount')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field label="Date" htmlFor="occurred_on" required :error="$errors->first('occurred_on')">
                        <x-forms.input
                            id="occurred_on"
                            name="occurred_on"
                            type="date"
                            value="{{ old('occurred_on', $defaultOccurredOn) }}"
                            required
                            :invalid="$errors->has('occurred_on')"
                        />
                    </x-forms.form-field>

                    <input type="hidden" name="is_active" value="0">
                    <x-forms.checkbox
                        id="is_active"
                        name="is_active"
                        value="1"
                        label="Active"
                        description="Inactive expenses remain available for historical reference."
                        :checked="(string) old('is_active', '1') === '1'"
                    />
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('expenses.index') }}">Cancel</x-ui.button>
                <x-ui.button type="submit">Record expense</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

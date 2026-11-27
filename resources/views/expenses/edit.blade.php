<x-layout.app title="Edit expense">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Edit expense"
            description="Update a business-owned expense record. Dates use {{ $timezone }}."
            :breadcrumbs="[
                ['label' => 'Expenses', 'href' => route('expenses.index')],
                ['label' => $expense->description],
            ]"
        >
            @if ($expense->is_active)
                <x-slot:secondaryActions>
                    <x-ui.confirm-action
                        name="deactivate-expense-{{ $expense->id }}"
                        title="Deactivate expense?"
                        description="Inactive expenses remain available for historical reference."
                        :action="route('expenses.deactivate', $expense)"
                        confirm-label="Deactivate"
                    >
                        <x-slot:trigger>
                            <x-ui.button type="button" variant="danger">Deactivate</x-ui.button>
                        </x-slot:trigger>
                        Deactivate
                        <span class="font-medium text-foreground">{{ $expense->description }}</span>?
                        This does not permanently delete the record.
                    </x-ui.confirm-action>
                </x-slot:secondaryActions>
            @endif
        </x-layout.page-header>

        <form method="post" action="{{ route('expenses.update', $expense) }}" class="space-y-8">
            @csrf
            @method('PUT')

            <x-ui.card>
                <x-forms.form-section title="Expense details">
                    <x-forms.form-field label="Description" htmlFor="description" required :error="$errors->first('description')">
                        <x-forms.input
                            id="description"
                            name="description"
                            value="{{ old('description', $expense->description) }}"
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
                            value="{{ old('amount', $expense->amount) }}"
                            required
                            :invalid="$errors->has('amount')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field label="Date" htmlFor="occurred_on" required :error="$errors->first('occurred_on')">
                        <x-forms.input
                            id="occurred_on"
                            name="occurred_on"
                            type="date"
                            value="{{ old('occurred_on', $expense->occurred_on?->format('Y-m-d')) }}"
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
                        :checked="(string) old('is_active', $expense->is_active ? '1' : '0') === '1'"
                    />
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('expenses.index') }}">Back to expenses</x-ui.button>
                <x-ui.button type="submit">Save changes</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

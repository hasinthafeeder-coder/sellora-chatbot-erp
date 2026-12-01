<x-layout.admin title="Assign Billing Plan">
    <x-layout.page-header
        title="Assign plan to business"
        description="Mid-period plan changes take effect immediately for subsequent usage. Historical ledger entries keep their original rate snapshots."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Billing plans', 'href' => route('admin.billing.plans.index')],
            ['label' => 'Assign plan'],
        ]"
    />

    <form method="post" action="{{ route('admin.billing.assignments.store') }}" class="space-y-8">
        @csrf

        @error('assignment')
            <x-feedback.alert tone="danger">{{ $message }}</x-feedback.alert>
        @enderror

        <x-ui.card>
            <x-forms.form-section title="Assignment" description="Only active plans can be assigned.">
                <x-forms.form-field label="Business" htmlFor="business_id" required :error="$errors->first('business_id')">
                    <x-forms.select id="business_id" name="business_id" required :invalid="$errors->has('business_id')">
                        <option value="">Select a business</option>
                        @foreach ($businesses as $business)
                            <option value="{{ $business->id }}" @selected((string) old('business_id') === (string) $business->id)>
                                {{ $business->name }} @unless($business->is_active)(inactive)@endunless
                            </option>
                        @endforeach
                    </x-forms.select>
                </x-forms.form-field>

                <x-forms.form-field label="Plan" htmlFor="billing_plan_id" required :error="$errors->first('billing_plan_id')">
                    <x-forms.select id="billing_plan_id" name="billing_plan_id" required :invalid="$errors->has('billing_plan_id')">
                        <option value="">Select a plan</option>
                        @foreach ($plans as $plan)
                            <option value="{{ $plan->id }}" @selected((string) old('billing_plan_id') === (string) $plan->id)>
                                {{ $plan->name }} — {{ $plan->included_units }} included / {{ $plan->extra_unit_rate }} {{ $plan->currency }}
                            </option>
                        @endforeach
                    </x-forms.select>
                </x-forms.form-field>

                <x-forms.form-field label="Notes" htmlFor="notes" :error="$errors->first('notes')">
                    <x-forms.input id="notes" name="notes" value="{{ old('notes') }}" :invalid="$errors->has('notes')" />
                </x-forms.form-field>
            </x-forms.form-section>
        </x-ui.card>

        <div class="flex flex-wrap items-center justify-end gap-2">
            <x-ui.button variant="secondary" href="{{ route('admin.billing.plans.index') }}">Cancel</x-ui.button>
            <x-ui.button type="submit">Assign plan</x-ui.button>
        </div>
    </form>
</x-layout.admin>

@php
    /** @var \App\Domain\Billing\Models\BillingPlan|null $plan */
@endphp

<form method="post" action="{{ $action }}" class="space-y-8">
    @csrf
    @if ($method !== 'post')
        @method($method)
    @endif

    @error('plan')
        <x-feedback.alert tone="danger">{{ $message }}</x-feedback.alert>
    @enderror

    <x-ui.card>
        <x-forms.form-section
            title="Plan configuration"
            description="Billable unit default proposal is Successful AI reply (pending business approval)."
        >
            <x-forms.form-field label="Name" htmlFor="name" required :error="$errors->first('name')">
                <x-forms.input
                    id="name"
                    name="name"
                    value="{{ old('name', $plan?->name) }}"
                    required
                    :invalid="$errors->has('name')"
                />
            </x-forms.form-field>

            <x-forms.form-field
                label="Stable code"
                htmlFor="code"
                :error="$errors->first('code')"
                :description="$plan ? 'Code is immutable after create.' : 'Optional. Derived from the name when omitted.'"
            >
                <x-forms.input
                    id="code"
                    name="code"
                    value="{{ old('code', $plan?->code) }}"
                    :disabled="$plan !== null"
                    :invalid="$errors->has('code')"
                />
                @if ($plan)
                    <input type="hidden" name="code" value="{{ $plan->code }}">
                @endif
            </x-forms.form-field>

            <x-forms.form-field label="Billing period" htmlFor="billing_period_kind" required :error="$errors->first('billing_period_kind')">
                <x-forms.select id="billing_period_kind" name="billing_period_kind" :invalid="$errors->has('billing_period_kind')">
                    @foreach ($periodKinds as $kind)
                        <option
                            value="{{ $kind->value }}"
                            @selected(old('billing_period_kind', $plan?->billing_period_kind?->value ?? 'calendar_month') === $kind->value)
                        >
                            {{ $kind->label() }}
                        </option>
                    @endforeach
                </x-forms.select>
            </x-forms.form-field>

            <x-forms.form-field label="Billing unit" htmlFor="billing_unit" required :error="$errors->first('billing_unit')">
                <x-forms.select id="billing_unit" name="billing_unit" :invalid="$errors->has('billing_unit')">
                    @foreach ($billingUnits as $unit)
                        <option
                            value="{{ $unit->value }}"
                            @selected(old('billing_unit', $plan?->billing_unit?->value ?? 'successful_ai_reply') === $unit->value)
                        >
                            {{ $unit->label() }} ({{ $unit->approvalStatus() }})
                        </option>
                    @endforeach
                </x-forms.select>
            </x-forms.form-field>

            <x-forms.form-field label="Included monthly units" htmlFor="included_units" required :error="$errors->first('included_units')">
                <x-forms.input
                    id="included_units"
                    name="included_units"
                    type="number"
                    min="0"
                    step="1"
                    value="{{ old('included_units', $plan?->included_units ?? 0) }}"
                    required
                    :invalid="$errors->has('included_units')"
                />
            </x-forms.form-field>

            <x-forms.form-field label="Extra-usage rate" htmlFor="extra_unit_rate" required :error="$errors->first('extra_unit_rate')">
                <x-forms.input
                    id="extra_unit_rate"
                    name="extra_unit_rate"
                    type="text"
                    inputmode="decimal"
                    value="{{ old('extra_unit_rate', $plan?->extra_unit_rate ?? '0.00') }}"
                    required
                    :invalid="$errors->has('extra_unit_rate')"
                />
            </x-forms.form-field>

            <x-forms.form-field label="Currency" htmlFor="currency" required :error="$errors->first('currency')">
                <x-forms.input
                    id="currency"
                    name="currency"
                    maxlength="3"
                    value="{{ old('currency', $plan?->currency ?? 'LKR') }}"
                    required
                    :invalid="$errors->has('currency')"
                />
            </x-forms.form-field>

            <input type="hidden" name="is_active" value="0">
            <x-forms.checkbox
                id="is_active"
                name="is_active"
                value="1"
                label="Active"
                description="Inactive plans cannot be newly assigned."
                :checked="(string) old('is_active', ($plan?->is_active ?? true) ? '1' : '0') === '1'"
            />
        </x-forms.form-section>
    </x-ui.card>

    <div class="flex flex-wrap items-center justify-end gap-2">
        <x-ui.button variant="secondary" href="{{ route('admin.billing.plans.index') }}">Cancel</x-ui.button>
        <x-ui.button type="submit">{{ $submitLabel }}</x-ui.button>
    </div>
</form>

@props([
    'idPrefix' => '',
    'currency',
    'description' => '',
    'amount' => '',
    'occurredOn' => '',
    'isActive' => true,
    'timezoneHint' => null,
    'initialFocus' => false,
])

@php
    $descriptionId = $idPrefix.'description';
    $amountId = $idPrefix.'amount';
    $occurredOnId = $idPrefix.'occurred_on';
    $isActiveId = $idPrefix.'is_active';
@endphp

<div class="space-y-4">
    @if ($timezoneHint)
        <p class="text-helper">{{ $timezoneHint }}</p>
    @endif

    <x-forms.form-field
        label="Description"
        :htmlFor="$descriptionId"
        required
        :error="$errors->first('description')"
    >
        <x-forms.input
            :id="$descriptionId"
            name="description"
            :value="$description"
            required
            @if ($initialFocus) data-dialog-initial-focus @endif
            :invalid="$errors->has('description')"
        />
    </x-forms.form-field>

    <x-forms.form-field
        label="Amount ({{ $currency }})"
        :htmlFor="$amountId"
        required
        :error="$errors->first('amount')"
    >
        <x-forms.input
            :id="$amountId"
            name="amount"
            type="text"
            inputmode="decimal"
            :value="$amount"
            required
            :invalid="$errors->has('amount')"
        />
    </x-forms.form-field>

    <x-forms.form-field
        label="Date"
        :htmlFor="$occurredOnId"
        required
        :error="$errors->first('occurred_on')"
    >
        <x-forms.input
            :id="$occurredOnId"
            name="occurred_on"
            type="date"
            :value="$occurredOn"
            required
            :invalid="$errors->has('occurred_on')"
        />
    </x-forms.form-field>

    <input type="hidden" name="is_active" value="0">
    <x-forms.checkbox
        :id="$isActiveId"
        name="is_active"
        value="1"
        label="Active"
        description="Inactive expenses remain available for historical reference."
        :checked="$isActive"
    />
</div>

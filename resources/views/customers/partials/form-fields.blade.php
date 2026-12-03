@props([
    'idPrefix' => '',
    'name' => '',
    'phone' => '',
    'isActive' => true,
    'initialFocus' => false,
])

@php
    $nameId = $idPrefix.'name';
    $phoneId = $idPrefix.'phone';
    $isActiveId = $idPrefix.'is_active';
@endphp

<div class="space-y-4">
    <x-forms.form-field
        label="Name"
        :htmlFor="$nameId"
        required
        :error="$errors->first('name')"
    >
        <x-forms.input
            :id="$nameId"
            name="name"
            :value="$name"
            required
            @if ($initialFocus) data-dialog-initial-focus @endif
            :invalid="$errors->has('name')"
        />
    </x-forms.form-field>

    <x-forms.form-field
        label="Phone"
        :htmlFor="$phoneId"
        :error="$errors->first('phone')"
    >
        <x-forms.input
            :id="$phoneId"
            name="phone"
            :value="$phone"
            :invalid="$errors->has('phone')"
        />
    </x-forms.form-field>

    <input type="hidden" name="is_active" value="0">
    <x-forms.checkbox
        :id="$isActiveId"
        name="is_active"
        value="1"
        label="Active"
        description="Inactive customers remain available for historical reference."
        :checked="$isActive"
    />
</div>

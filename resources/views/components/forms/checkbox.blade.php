@props([
    'label',
    'description' => null,
    'invalid' => false,
    'id' => null,
])

@php
    $checkboxId = $id ?? 'checkbox-'.uniqid();
    $descriptionId = $description ? $checkboxId.'-desc' : null;
@endphp

<label @class([
    'flex items-start gap-2.5',
    'cursor-not-allowed opacity-60' => $attributes->get('disabled'),
])>
    <input
        id="{{ $checkboxId }}"
        type="checkbox"
        @if ($descriptionId) aria-describedby="{{ $descriptionId }}" @endif
        {{ $attributes->class([
            'mt-0.5 h-4 w-4 rounded border-border text-primary-600',
            'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600',
            'border-danger' => $invalid,
        ])->merge([
            'aria-invalid' => $invalid ? 'true' : null,
        ]) }}
    >
    <span class="min-w-0">
        <span class="text-label block">{{ $label }}</span>
        @if ($description)
            <span id="{{ $descriptionId }}" class="text-helper mt-0.5 block">{{ $description }}</span>
        @endif
    </span>
</label>

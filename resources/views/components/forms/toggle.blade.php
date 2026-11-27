@props([
    'label',
    'description' => null,
    'checked' => false,
    'id' => null,
])

@php
    $labelId = $id ?? 'toggle-'.uniqid();
    $descriptionId = $description ? $labelId.'-desc' : null;
@endphp

<div
    x-data="{ on: @js((bool) $checked) }"
    {{ $attributes->class(['flex items-start justify-between gap-4']) }}
>
    <div class="min-w-0">
        <p id="{{ $labelId }}" class="text-label">{{ $label }}</p>
        @if ($description)
            <p id="{{ $descriptionId }}" class="text-helper mt-0.5">{{ $description }}</p>
        @endif
    </div>
    <button
        type="button"
        role="switch"
        :aria-checked="on.toString()"
        aria-labelledby="{{ $labelId }}"
        @if ($descriptionId) aria-describedby="{{ $descriptionId }}" @endif
        x-on:click="on = !on"
        class="relative inline-flex h-5 w-9 shrink-0 items-center rounded-full transition-colors focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 disabled:cursor-not-allowed disabled:opacity-50"
        :class="on ? 'bg-primary-600' : 'bg-secondary-300'"
    >
        <span
            aria-hidden="true"
            class="inline-block h-4 w-4 rounded-full bg-white shadow-sm transition-transform"
            :class="on ? 'translate-x-4' : 'translate-x-0.5'"
        ></span>
    </button>
</div>

@props([
    'label' => 'Loading…',
])

<div
    role="status"
    aria-live="polite"
    {{ $attributes->class(['flex flex-col items-center justify-center gap-2 py-8 text-muted']) }}
>
    <x-ui.icon name="loader" class="h-5 w-5 animate-spin" />
    <p class="text-sm">{{ $label }}</p>
</div>

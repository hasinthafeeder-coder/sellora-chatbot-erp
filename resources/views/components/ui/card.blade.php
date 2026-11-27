@props([
    'padding' => 'md',
])

@php
    $paddingClasses = [
        'none' => '',
        'sm' => 'p-3',
        'md' => 'p-5',
        'lg' => 'p-6',
    ];
@endphp

<div {{ $attributes->class([
    'rounded-xl border border-border bg-surface shadow-sm',
    $paddingClasses[$padding] ?? $paddingClasses['md'],
]) }}>
    {{ $slot }}
</div>

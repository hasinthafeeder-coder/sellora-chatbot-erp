@props([
    'tone' => 'neutral',
])

@php
    $toneClasses = [
        'neutral' => 'bg-secondary-100 text-secondary-700 border-secondary-200',
        'primary' => 'bg-primary-50 text-primary-700 border-primary-200',
        'success' => 'bg-success-bg text-success border-success-border',
        'warning' => 'bg-warning-bg text-warning border-warning-border',
        'danger' => 'bg-danger-bg text-danger border-danger-border',
        'info' => 'bg-info-bg text-info border-info-border',
    ];
@endphp

<span {{ $attributes->class([
    'inline-flex items-center gap-1 rounded-full border px-2 py-0.5 text-xs font-medium',
    $toneClasses[$tone] ?? $toneClasses['neutral'],
]) }}>
    {{ $slot }}
</span>

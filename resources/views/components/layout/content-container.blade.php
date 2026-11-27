@props([
    'width' => 'default',
    'narrow' => false,
])

@php
    $resolvedWidth = $narrow ? 'narrow' : $width;
    $widthClasses = [
        'default' => 'max-w-7xl',
        'narrow' => 'max-w-3xl',
        'full' => 'max-w-none',
    ];
@endphp

<div {{ $attributes->class([
    'mx-auto w-full px-4 py-6 sm:px-6 sm:py-8 lg:px-8',
    $widthClasses[$resolvedWidth] ?? $widthClasses['default'],
]) }}>
    {{ $slot }}
</div>

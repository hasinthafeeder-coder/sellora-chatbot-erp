@props([
    'variant' => 'primary',
    'size' => 'md',
    'type' => 'button',
    'loading' => false,
    'href' => null,
])

@php
    $variantClasses = [
        'primary' => 'bg-primary-600 text-inverse hover:bg-primary-700 active:bg-primary-800 shadow-sm',
        'secondary' => 'bg-surface text-foreground border border-border hover:bg-secondary-50 hover:border-border-strong active:bg-secondary-100',
        'ghost' => 'bg-transparent text-secondary-700 hover:bg-secondary-100 hover:text-foreground active:bg-secondary-200',
        'danger' => 'bg-danger text-inverse hover:bg-danger/90 active:bg-danger/80 shadow-sm',
        'icon' => 'bg-transparent text-muted hover:bg-secondary-100 hover:text-foreground active:bg-secondary-200',
    ];

    $sizeClasses = [
        'sm' => 'h-8 px-3 text-xs gap-1.5 rounded-md',
        'md' => 'h-9 px-3.5 text-sm gap-2 rounded-lg',
        'lg' => 'h-10 px-4 text-sm gap-2 rounded-lg',
    ];

    $iconSizeClasses = [
        'sm' => 'h-8 w-8 p-0 rounded-md',
        'md' => 'h-9 w-9 p-0 rounded-lg',
        'lg' => 'h-10 w-10 p-0 rounded-lg',
    ];

    $classes = [
        'inline-flex items-center justify-center font-medium transition-colors',
        'focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600',
        'disabled:pointer-events-none disabled:opacity-50',
        $variantClasses[$variant] ?? $variantClasses['primary'],
        $variant === 'icon'
            ? ($iconSizeClasses[$size] ?? $iconSizeClasses['md'])
            : ($sizeClasses[$size] ?? $sizeClasses['md']),
    ];

    $disabled = $attributes->get('disabled') || $loading;
@endphp

@if ($href)
    <a
        href="{{ $href }}"
        {{ $attributes->class($classes)->merge(['aria-busy' => $loading ? 'true' : null]) }}
    >
        {{ $slot }}
    </a>
@else
    <button
        type="{{ $type }}"
        @if ($disabled) disabled @endif
        @if ($loading) aria-busy="true" @endif
        {{ $attributes->class($classes) }}
    >
        @if ($loading)
            <x-ui.icon name="loader" class="h-4 w-4 animate-spin" />
        @endif
        @if ($variant === 'icon')
            @unless ($loading)
                {{ $slot }}
            @endunless
        @else
            {{ $slot }}
        @endif
    </button>
@endif

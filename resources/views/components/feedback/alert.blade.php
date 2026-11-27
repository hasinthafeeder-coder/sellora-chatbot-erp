@props([
    'tone' => 'info',
    'title' => null,
])

@php
    $toneConfig = [
        'neutral' => [
            'class' => 'border-border bg-secondary-50 text-foreground',
            'icon' => 'info',
        ],
        'success' => [
            'class' => 'border-success-border bg-success-bg text-success',
            'icon' => 'check-circle',
        ],
        'warning' => [
            'class' => 'border-warning-border bg-warning-bg text-warning',
            'icon' => 'alert-triangle',
        ],
        'danger' => [
            'class' => 'border-danger-border bg-danger-bg text-danger',
            'icon' => 'alert-circle',
        ],
        'info' => [
            'class' => 'border-info-border bg-info-bg text-info',
            'icon' => 'info',
        ],
    ];

    $config = $toneConfig[$tone] ?? $toneConfig['info'];
@endphp

<div
    role="alert"
    {{ $attributes->class(['flex gap-3 rounded-lg border px-3.5 py-3', $config['class']]) }}
>
    <x-ui.icon :name="$config['icon']" class="mt-0.5 h-4 w-4 shrink-0" />
    <div class="min-w-0 flex-1">
        @if ($title)
            <p class="text-label text-inherit">{{ $title }}</p>
        @endif
        <div @class(['text-sm', 'mt-0.5 opacity-90' => (bool) $title])>
            {{ $slot }}
        </div>
    </div>
</div>

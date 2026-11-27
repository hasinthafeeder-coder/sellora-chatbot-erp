@props([
    'tone' => 'success',
    'title' => null,
    'message',
])

@php
    $toneClass = match ($tone) {
        'success' => 'border-success-border text-success',
        'danger' => 'border-danger-border text-danger',
        'warning' => 'border-warning-border text-warning',
        'info' => 'border-info-border text-info',
        default => 'border-border text-foreground',
    };

    $icon = match ($tone) {
        'success' => 'check-circle',
        'danger' => 'alert-circle',
        'warning' => 'alert-triangle',
        default => 'info',
    };
@endphp

<div
    role="status"
    {{ $attributes->class([
        'flex items-start gap-3 rounded-lg border bg-surface px-3.5 py-3 shadow-md',
        'transition-opacity duration-200',
        $toneClass,
    ]) }}
>
    <x-ui.icon :name="$icon" class="mt-0.5 h-4 w-4 shrink-0" />
    <div class="min-w-0 flex-1">
        @if ($title)
            <p class="text-label text-foreground">{{ $title }}</p>
        @endif
        <p class="text-sm text-foreground">{{ $message }}</p>
    </div>
    <button
        type="button"
        aria-label="Dismiss notification"
        class="inline-flex h-8 w-8 items-center justify-center rounded-md text-muted hover:bg-secondary-100 hover:text-foreground"
        x-on:click="dismiss()"
    >
        <x-ui.icon name="x" class="h-4 w-4" />
    </button>
</div>

@props([
    'title',
    'description' => null,
])

<div {{ $attributes->class(['flex flex-col items-center justify-center gap-3.5 px-4 py-12 text-center']) }}>
    <div class="flex h-12 w-12 items-center justify-center rounded-xl border border-border bg-secondary-50 text-muted">
        @isset($icon)
            {{ $icon }}
        @else
            <x-ui.icon name="inbox" class="h-5 w-5" />
        @endisset
    </div>
    <div class="space-y-1.5">
        <h3 class="text-card-heading">{{ $title }}</h3>
        @if ($description)
            <p class="text-helper mx-auto max-w-sm">{{ $description }}</p>
        @endif
    </div>
    @isset($action)
        <div class="mt-1">{{ $action }}</div>
    @endisset
</div>

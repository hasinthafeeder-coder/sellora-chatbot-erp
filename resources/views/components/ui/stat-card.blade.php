@props([
    'title',
    'supportingText' => null,
    'changeValue' => null,
    'changeDirection' => null,
    'changeLabel' => null,
])

<x-ui.card {{ $attributes->class(['metric-accent flex flex-col gap-3 pl-5']) }}>
    <div class="flex items-start justify-between gap-3">
        <p class="text-label text-muted">{{ $title }}</p>
        @isset($icon)
            <div class="flex h-9 w-9 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                {{ $icon }}
            </div>
        @endisset
    </div>

    <div class="font-financial text-2xl tracking-tight text-foreground">
        {{ $slot }}
    </div>

    @if ($changeValue || $supportingText)
        <div class="flex flex-wrap items-center gap-2 text-helper">
            @if ($changeValue)
                <span @class([
                    'inline-flex items-center gap-1 font-medium',
                    'text-success' => $changeDirection === 'up',
                    'text-danger' => $changeDirection === 'down',
                    'text-muted' => ! in_array($changeDirection, ['up', 'down'], true),
                ])>
                    @if ($changeDirection === 'up')
                        <x-ui.icon name="trending-up" class="h-3.5 w-3.5" />
                    @elseif ($changeDirection === 'down')
                        <x-ui.icon name="trending-down" class="h-3.5 w-3.5" />
                    @endif
                    <span>{{ $changeValue }}</span>
                    @if ($changeLabel)
                        <span class="font-normal text-muted">{{ $changeLabel }}</span>
                    @endif
                </span>
            @endif
            @if ($supportingText)
                <span>{{ $supportingText }}</span>
            @endif
        </div>
    @endif
</x-ui.card>

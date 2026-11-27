@props([
    'title' => null,
    'description' => null,
])

<section {{ $attributes->class(['space-y-4']) }}>
    @if ($title || isset($action))
        <div class="flex flex-col gap-2 sm:flex-row sm:items-end sm:justify-between">
            <div class="min-w-0 space-y-1">
                @if ($title)
                    <h2 class="text-section-heading">{{ $title }}</h2>
                @endif
                @if ($description)
                    <p class="text-helper max-w-2xl">{{ $description }}</p>
                @endif
            </div>
            @isset($action)
                <div class="shrink-0">{{ $action }}</div>
            @endisset
        </div>
    @endif
    {{ $slot }}
</section>

@props([
    'title',
    'description' => null,
    'breadcrumbs' => [],
])

<header {{ $attributes->class(['mb-8 space-y-4']) }}>
    @if (count($breadcrumbs) > 0)
        <x-layout.breadcrumbs :items="$breadcrumbs" />
    @endif
    <div class="flex flex-col gap-4 border-b border-border pb-6 sm:flex-row sm:items-start sm:justify-between">
        <div class="min-w-0 space-y-1.5">
            <h1 class="text-page-title">{{ $title }}</h1>
            @if ($description)
                <p class="text-body max-w-2xl text-muted">{{ $description }}</p>
            @endif
        </div>
        @if (isset($primaryAction) || isset($secondaryActions))
            <div class="flex shrink-0 flex-wrap items-center gap-2 sm:justify-end sm:pt-0.5">
                @isset($secondaryActions)
                    {{ $secondaryActions }}
                @endisset
                @isset($primaryAction)
                    {{ $primaryAction }}
                @endisset
            </div>
        @endif
    </div>
</header>

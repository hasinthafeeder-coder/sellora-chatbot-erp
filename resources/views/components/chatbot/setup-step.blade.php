@props([
    'number',
    'title',
    'description' => null,
    'badge' => null,
    'tone' => 'neutral',
    'stepId' => null,
])

<section
    @if ($stepId) id="{{ $stepId }}" @endif
    aria-labelledby="step-{{ $number }}-title"
    class="scroll-mt-24 rounded-xl border border-border bg-surface shadow-sm"
>
    <header class="flex flex-wrap items-start gap-3 border-b border-border px-5 py-4">
        <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-primary-50 text-sm font-semibold text-primary-700" aria-hidden="true">
            {{ $number }}
        </span>
        <div class="min-w-0 flex-1">
            <h2 id="step-{{ $number }}-title" class="text-base font-semibold text-foreground">
                <span class="sr-only">Step {{ $number }}: </span>{{ $title }}
            </h2>
            @if ($description)
                <p class="text-helper mt-0.5">{{ $description }}</p>
            @endif
        </div>
        @if ($badge)
            <x-ui.badge :tone="$tone">{{ $badge }}</x-ui.badge>
        @endif
    </header>
    <div class="space-y-4 px-5 py-4">
        {{ $slot }}
    </div>
</section>

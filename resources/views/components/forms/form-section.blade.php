@props([
    'title',
    'description' => null,
])

<section {{ $attributes->class(['space-y-4']) }}>
    <header class="space-y-1">
        <h3 class="text-section-heading">{{ $title }}</h3>
        @if ($description)
            <p class="text-helper">{{ $description }}</p>
        @endif
    </header>
    <div class="space-y-4">
        {{ $slot }}
    </div>
</section>

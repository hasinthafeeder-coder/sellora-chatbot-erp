@props([
    'title',
    'description' => null,
    'name' => 'dialog',
])

@php
    $titleId = $name.'-title';
    $descriptionId = $description ? $name.'-description' : null;
@endphp

<div x-data="dialog()" x-on:keydown.window="onWindowKeydown($event)">
    @isset($trigger)
        <div x-on:click="show()">
            {{ $trigger }}
        </div>
    @endisset

    <div
        x-ref="dialogRoot"
        x-show="open"
        x-cloak
        class="fixed inset-0 z-50 flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="{{ $titleId }}"
        @if ($descriptionId)
            aria-describedby="{{ $descriptionId }}"
        @endif
        tabindex="-1"
    >
        <button
            type="button"
            class="absolute inset-0 bg-secondary-900/40"
            aria-label="Close dialog"
            tabindex="-1"
            x-on:click="hide()"
        ></button>

        <div
            x-ref="dialogPanel"
            class="relative z-10 w-full max-w-lg rounded-lg border border-border bg-surface shadow-lg"
            {{ $attributes }}
            x-on:click.stop
        >
            <div class="flex items-start justify-between gap-3 border-b border-border px-4 py-3">
                <div class="min-w-0">
                    <h2 id="{{ $titleId }}" class="text-card-heading">{{ $title }}</h2>
                    @if ($description)
                        <p id="{{ $descriptionId }}" class="text-helper mt-0.5">{{ $description }}</p>
                    @endif
                </div>
                <x-ui.button type="button" variant="icon" size="sm" aria-label="Close" x-on:click="hide()">
                    <x-ui.icon name="x" class="h-4 w-4" />
                </x-ui.button>
            </div>
            <div class="px-4 py-4">
                {{ $slot }}
            </div>
            @isset($footer)
                <div class="border-t border-border px-4 py-3">
                    {{ $footer }}
                </div>
            @endisset
        </div>
    </div>
</div>

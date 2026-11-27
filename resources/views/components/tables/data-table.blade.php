@props([
    'loading' => false,
    'empty' => false,
    'emptyTitle' => 'No results',
    'emptyDescription' => null,
    'loadingLabel' => 'Loading…',
])

<div {{ $attributes->class(['overflow-hidden rounded-xl border border-border bg-surface shadow-sm']) }}>
    <div class="overflow-x-auto">
        @if ($loading)
            <div class="p-10">
                <x-feedback.loading-state :label="$loadingLabel" />
            </div>
        @elseif ($empty)
            <div class="p-10">
                <x-feedback.empty-state :title="$emptyTitle" :description="$emptyDescription">
                    @isset($emptyAction)
                        <x-slot:action>{{ $emptyAction }}</x-slot:action>
                    @endisset
                </x-feedback.empty-state>
            </div>
        @else
            {{ $slot }}
        @endif
    </div>
    @isset($footer)
        @unless ($loading || $empty)
            <div class="border-t border-border bg-secondary-50/60 px-4 py-3">
                {{ $footer }}
            </div>
        @endunless
    @endisset
</div>

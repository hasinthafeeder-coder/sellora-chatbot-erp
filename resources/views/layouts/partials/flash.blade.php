@php
    $flashMessages = collect([
        'success' => session('success'),
        'error' => session('error'),
        'warning' => session('warning'),
        'info' => session('info'),
        'status' => session('status'),
    ])->filter();
@endphp

@if ($flashMessages->isNotEmpty())
    <div
        class="pointer-events-none fixed right-4 bottom-4 z-[60] flex w-full max-w-sm flex-col gap-2"
        aria-live="polite"
        aria-relevant="additions"
    >
        @foreach ($flashMessages as $tone => $message)
            @php
                $mappedTone = match ($tone) {
                    'error' => 'danger',
                    'status' => 'success',
                    default => $tone,
                };
            @endphp
            <div x-data="flashToast()" x-show="visible" x-cloak class="pointer-events-auto">
                <x-feedback.toast :tone="$mappedTone" :message="$message" />
            </div>
        @endforeach
    </div>
@endif

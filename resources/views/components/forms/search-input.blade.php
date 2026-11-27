@props([
    'loading' => false,
    'invalid' => false,
])

<div {{ $attributes->only('class')->class(['relative']) }}>
    <x-ui.icon
        name="search"
        class="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted"
    />
    <input
        type="search"
        @disabled($attributes->get('disabled') || $loading)
        {{ $attributes->except('class')->class([
            'h-9 w-full rounded-lg border bg-surface py-2 pr-9 pl-9 text-sm text-foreground',
            'placeholder:text-muted',
            'focus-visible:outline-2 focus-visible:outline-offset-0 focus-visible:outline-primary-600',
            'disabled:cursor-not-allowed disabled:bg-secondary-50 disabled:opacity-60',
            $invalid ? 'border-danger' : 'border-border hover:border-border-strong',
        ])->merge([
            'aria-invalid' => $invalid ? 'true' : null,
        ]) }}
    >
    @if ($loading)
        <x-ui.icon
            name="loader"
            class="absolute top-1/2 right-3 h-4 w-4 -translate-y-1/2 animate-spin text-muted"
        />
    @endif
</div>

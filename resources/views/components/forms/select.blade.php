@props([
    'options' => [],
    'placeholder' => null,
    'invalid' => false,
])

@aware([
    'htmlFor' => null,
    'error' => null,
    'helperText' => null,
])

@php
    $fieldDescribedBy = collect([
        filled($error) && $htmlFor ? $htmlFor.'-error' : null,
        ! filled($error) && filled($helperText) && $htmlFor ? $htmlFor.'-helper' : null,
    ])->filter()->implode(' ');

    $callerDescribedBy = $attributes->get('aria-describedby');
    $mergedDescribedBy = collect([
        ...preg_split('/\s+/', (string) $callerDescribedBy, -1, PREG_SPLIT_NO_EMPTY),
        ...preg_split('/\s+/', $fieldDescribedBy, -1, PREG_SPLIT_NO_EMPTY),
    ])->unique()->implode(' ') ?: null;

    $mergeAttributes = [
        'aria-invalid' => $invalid ? 'true' : null,
    ];

    if (! $attributes->has('id') && filled($htmlFor)) {
        $mergeAttributes['id'] = $htmlFor;
    }

    if ($mergedDescribedBy) {
        $mergeAttributes['aria-describedby'] = $mergedDescribedBy;
    }
@endphp

<select
    {{ $attributes
        ->except('aria-describedby')
        ->class([
            'h-9 w-full rounded-lg border bg-surface px-3 text-sm text-foreground transition-colors',
            'focus-visible:outline-2 focus-visible:outline-offset-0 focus-visible:outline-primary-600',
            'disabled:cursor-not-allowed disabled:bg-secondary-50 disabled:opacity-60',
            $invalid
                ? 'border-danger focus-visible:outline-danger'
                : 'border-border hover:border-border-strong',
        ])
        ->merge($mergeAttributes) }}
>
    @if ($placeholder)
        <option value="" disabled>{{ $placeholder }}</option>
    @endif
    @foreach ($options as $option)
        <option
            value="{{ $option['value'] }}"
            @disabled($option['disabled'] ?? false)
            @selected(($attributes->get('value') ?? null) == ($option['value'] ?? null))
        >
            {{ $option['label'] }}
        </option>
    @endforeach
    {{ $slot }}
</select>

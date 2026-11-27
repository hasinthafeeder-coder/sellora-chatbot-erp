@props([
    'amount',
    'code',
    'symbol' => null,
    'locale' => 'en-LK',
    'size' => 'md',
    'minimumFractionDigits' => 2,
    'maximumFractionDigits' => 2,
])

@php
    use App\Support\Ui\MoneyFormatter;

    $sizeClasses = [
        'sm' => 'text-sm',
        'md' => 'text-base',
        'lg' => 'text-2xl',
    ];

    // $locale retained for API compatibility; separators stay ',' / '.' (prior contract).

    $formatted = MoneyFormatter::format(
        $amount,
        $code,
        $symbol,
        (int) $minimumFractionDigits,
        (int) $maximumFractionDigits,
    );
@endphp

<span {{ $attributes->class([
    'font-financial text-foreground',
    $sizeClasses[$size] ?? $sizeClasses['md'],
]) }}>
    {{ $formatted }}
</span>

@props([
    'items' => [],
])

@if (count($items) > 0)
    <nav aria-label="Breadcrumb" {{ $attributes->class(['text-helper']) }}>
        <ol class="flex flex-wrap items-center gap-1">
            @foreach ($items as $index => $item)
                @php
                    $isLast = $index === array_key_last($items);
                @endphp
                <li class="flex items-center gap-1">
                    @if ($index > 0)
                        <x-ui.icon name="chevron-right" class="h-3.5 w-3.5 text-muted" />
                    @endif
                    @if (! empty($item['href']) && ! $isLast)
                        <a
                            href="{{ $item['href'] }}"
                            class="text-muted transition-colors hover:text-foreground"
                        >{{ $item['label'] }}</a>
                    @else
                        <span
                            @class([
                                'font-medium text-foreground' => $isLast,
                                'text-muted' => ! $isLast,
                            ])
                            @if ($isLast) aria-current="page" @endif
                        >{{ $item['label'] }}</span>
                    @endif
                </li>
            @endforeach
        </ol>
    </nav>
@endif

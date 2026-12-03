@props([
    'steps' => [],
    'layout' => 'inline',
])

<ol {{ $attributes->class([
    'grid gap-2',
    'sm:grid-cols-2' => $layout === 'inline' && count($steps) > 2,
]) }}>
    @foreach ($steps as $step)
        <li class="flex items-start gap-2 text-sm {{ $step['done'] ? 'text-foreground' : 'text-muted' }}">
            @if ($step['done'])
                <x-ui.icon name="check-circle" class="mt-0.5 h-4 w-4 shrink-0 text-success" />
                <span><span class="sr-only">Done: </span>{{ $step['label'] }}</span>
            @else
                <x-ui.icon name="circle" class="mt-0.5 h-4 w-4 shrink-0 text-border-strong" />
                <span><span class="sr-only">Not done: </span>{{ $step['label'] }}</span>
            @endif
        </li>
    @endforeach
</ol>

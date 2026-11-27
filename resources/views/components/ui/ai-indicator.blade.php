@props([
    'label' => 'Sellora AI',
    'compact' => false,
])

<span {{ $attributes->class([
    'inline-flex items-center gap-1.5 rounded-md border border-ai-border bg-ai-bg text-ai',
    $compact ? 'px-1.5 py-0.5 text-xs' : 'px-2 py-1 text-xs font-medium',
]) }}>
    <x-ui.icon name="sparkles" class="h-3.5 w-3.5" />
    <span>{{ $label }}</span>
</span>

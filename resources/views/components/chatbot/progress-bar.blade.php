@props([
    'percent' => 0,
    'done' => 0,
    'total' => 0,
    'label' => 'Setup progress',
    'unit' => 'steps',
])

@php
    $percent = max(0, min(100, (int) $percent));
@endphp

<div {{ $attributes->class('space-y-1.5') }}>
    <div class="text-helper flex items-center justify-between gap-2">
        <span>{{ $done }} of {{ $total }} {{ $unit }} complete</span>
        <span class="tabular-nums">{{ $percent }}%</span>
    </div>
    <div
        role="progressbar"
        aria-label="{{ $label }}"
        aria-valuemin="0"
        aria-valuemax="100"
        aria-valuenow="{{ $percent }}"
        class="h-1.5 w-full overflow-hidden rounded-full bg-secondary-100"
    >
        <div class="h-full rounded-full bg-primary-600 transition-all" style="width: {{ $percent }}%"></div>
    </div>
</div>

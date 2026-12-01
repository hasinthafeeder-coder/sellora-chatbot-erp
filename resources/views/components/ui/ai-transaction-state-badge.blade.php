@props([
    'state',
])

@php
    $stateConfig = [
        'suggestion' => [
            'label' => 'AI Suggestion',
            'class' => 'border-[color:var(--sellora-tx-suggestion)] text-[color:var(--sellora-tx-suggestion)] bg-ai-bg',
            'description' => 'Unvalidated AI suggestion — not a sale',
        ],
        'proposed' => [
            'label' => 'Proposed Transaction',
            'class' => 'border-[color:var(--sellora-tx-proposed)] text-[color:var(--sellora-tx-proposed)] bg-info-bg',
            'description' => 'Proposed transaction awaiting domain validation',
        ],
        'validated' => [
            'label' => 'Validated Transaction',
            'class' => 'border-[color:var(--sellora-tx-validated)] text-[color:var(--sellora-tx-validated)] bg-info-bg',
            'description' => 'Domain-validated proposed order; not yet staff-confirmed',
        ],
        'awaiting_confirmation' => [
            'label' => 'Awaiting Confirmation',
            'class' => 'border-[color:var(--sellora-tx-awaiting)] text-warning bg-warning-bg',
            'description' => 'Waiting for authorized business-member confirmation (customers cannot confirm)',
        ],
        'confirmed' => [
            'label' => 'Confirmed Transaction',
            'class' => 'border-[color:var(--sellora-tx-confirmed)] text-success bg-success-bg',
            'description' => 'Staff-confirmed transaction — system of record (Task 32 when released)',
        ],
    ];

    $config = $stateConfig[$state] ?? $stateConfig['suggestion'];
@endphp

<span
    role="status"
    title="{{ $config['description'] }}"
    aria-label="{{ $config['description'] }}"
    {{ $attributes->class([
        'inline-flex items-center rounded-md border px-2 py-0.5 text-xs font-medium',
        $config['class'],
    ]) }}
>
    {{ $config['label'] }}
</span>

@props([
    'label',
    'htmlFor' => null,
    'required' => false,
    'helperText' => null,
    'error' => null,
])

@php
    $fieldId = $htmlFor ?? 'field-'.uniqid();
    $errorId = filled($error) ? $fieldId.'-error' : null;
    $helperId = filled($helperText) ? $fieldId.'-helper' : null;
@endphp

<div {{ $attributes->class(['flex flex-col gap-1.5']) }}>
    <label for="{{ $fieldId }}" class="text-label">
        {{ $label }}
        @if ($required)
            <span class="text-danger ml-0.5" aria-hidden="true">*</span>
            <span class="sr-only"> (required)</span>
        @endif
    </label>
    {{ $slot }}
    @if ($error)
        <p id="{{ $errorId }}" role="alert" class="text-helper text-danger">{{ $error }}</p>
    @elseif ($helperText)
        <p id="{{ $helperId }}" class="text-helper">{{ $helperText }}</p>
    @endif
</div>

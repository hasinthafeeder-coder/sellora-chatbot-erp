@props([
    'name',
    'title',
    'description' => null,
    'action',
    'method' => 'post',
    'submitLabel',
    'fieldIdPrefix',
    'fieldName' => '',
    'fieldPhone' => '',
    'fieldIsActive' => true,
    'open' => false,
    'customerId' => null,
    'showErrors' => false,
])

@php
    $isPut = strtoupper((string) $method) === 'PUT';
@endphp

<x-ui.dialog
    :title="$title"
    :description="$description"
    :name="$name"
    :open="$open"
>
    @isset($trigger)
        <x-slot:trigger>
            {{ $trigger }}
        </x-slot:trigger>
    @endisset

    @if ($showErrors && $errors->any())
        <x-feedback.alert tone="danger" class="mb-4" title="Could not save customer">
            Please correct the highlighted fields and try again.
        </x-feedback.alert>
    @endif

    <form
        method="post"
        action="{{ $action }}"
        class="space-y-4"
        x-on:submit="
            if ($el.dataset.submitting === '1') {
                $event.preventDefault();
                return;
            }
            $el.dataset.submitting = '1';
            const submitButton = $el.querySelector('[type=submit]');
            if (submitButton) {
                submitButton.disabled = true;
                submitButton.setAttribute('aria-busy', 'true');
            }
        "
    >
        @csrf
        @if ($isPut)
            @method('PUT')
        @endif

        <input type="hidden" name="ui_context" value="modal">
        @if ($customerId !== null)
            <input type="hidden" name="ui_customer_id" value="{{ $customerId }}">
        @endif

        @include('customers.partials.form-fields', [
            'idPrefix' => $fieldIdPrefix,
            'name' => $fieldName,
            'phone' => $fieldPhone,
            'isActive' => $fieldIsActive,
            'initialFocus' => true,
        ])

        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-border pt-4">
            <x-ui.button type="button" variant="secondary" x-on:click="hide()">
                Cancel
            </x-ui.button>
            <x-ui.button type="submit">
                {{ $submitLabel }}
            </x-ui.button>
        </div>
    </form>
</x-ui.dialog>

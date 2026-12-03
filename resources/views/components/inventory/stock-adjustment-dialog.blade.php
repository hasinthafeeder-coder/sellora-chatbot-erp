@props([
    'name',
    'variant',
    'open' => false,
    'showErrors' => false,
    'quantityDelta' => '',
    'reason' => '',
    'reference' => '',
    'idempotencyKey' => null,
])

@php
    $productName = $variant->product?->name ?? '—';
    $fieldPrefix = $name.'-';
    $quantityDeltaId = $fieldPrefix.'quantity_delta';
    $reasonId = $fieldPrefix.'reason';
    $referenceId = $fieldPrefix.'reference';
    $resolvedIdempotencyKey = $idempotencyKey ?: (string) str()->uuid();
@endphp

<x-ui.dialog
    title="Adjust stock"
    :description="'Correct stock for '.$productName.' · '.$variant->name.'. Changes are recorded as an auditable adjustment.'"
    :name="$name"
    :open="$open"
>
    @isset($trigger)
        <x-slot:trigger>
            {{ $trigger }}
        </x-slot:trigger>
    @endisset

    @if ($showErrors && $errors->any())
        <x-feedback.alert tone="danger" class="mb-4" title="Could not adjust stock">
            Please correct the highlighted fields and try again.
        </x-feedback.alert>
    @endif

    <div class="mb-4 rounded-lg border border-border bg-secondary-50 px-3 py-2.5">
        <p class="text-sm font-medium text-foreground">{{ $productName }}</p>
        <p class="text-helper mt-0.5">
            {{ $variant->name }}
            ·
            <span class="font-mono text-xs">{{ $variant->sku }}</span>
        </p>
        <p class="mt-2 text-helper">
            Current stock
            <span class="font-financial text-base text-foreground">{{ $variant->stock_quantity }}</span>
        </p>
    </div>

    <form
        method="post"
        action="{{ route('inventory.movements.store', $variant) }}"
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

        <input type="hidden" name="ui_context" value="modal">
        <input type="hidden" name="ui_variant_id" value="{{ $variant->id }}">
        <input type="hidden" name="movement_type" value="adjustment">
        <input type="hidden" name="idempotency_key" value="{{ $resolvedIdempotencyKey }}">

        <x-forms.form-field
            label="Quantity delta"
            :htmlFor="$quantityDeltaId"
            required
            helper-text="Use a positive number to increase stock, or a negative number to decrease."
            :error="$showErrors ? $errors->first('quantity_delta') : null"
        >
            <x-forms.input
                :id="$quantityDeltaId"
                name="quantity_delta"
                type="number"
                step="1"
                value="{{ $quantityDelta }}"
                :invalid="$showErrors && $errors->has('quantity_delta')"
                data-dialog-initial-focus
            />
        </x-forms.form-field>

        <x-forms.form-field
            label="Reason"
            :htmlFor="$reasonId"
            required
            helper-text="Required for stock adjustments."
            :error="$showErrors ? $errors->first('reason') : null"
        >
            <x-forms.textarea
                :id="$reasonId"
                name="reason"
                rows="3"
                :invalid="$showErrors && $errors->has('reason')"
            >{{ $reason }}</x-forms.textarea>
        </x-forms.form-field>

        <x-forms.form-field
            label="Reference (optional)"
            :htmlFor="$referenceId"
            :error="$showErrors ? $errors->first('reference') : null"
        >
            <x-forms.input
                :id="$referenceId"
                name="reference"
                type="text"
                value="{{ $reference }}"
                :invalid="$showErrors && $errors->has('reference')"
            />
        </x-forms.form-field>

        <div class="flex flex-wrap items-center justify-end gap-2 border-t border-border pt-4">
            <x-ui.button type="button" variant="secondary" x-on:click="hide()">
                Cancel
            </x-ui.button>
            <x-ui.button type="submit">
                Record adjustment
            </x-ui.button>
        </div>
    </form>
</x-ui.dialog>

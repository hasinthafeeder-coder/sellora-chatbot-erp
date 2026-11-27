@props([
    'title',
    'description' => null,
    'name',
    'action',
    'confirmLabel' => 'Confirm',
    'cancelLabel' => 'Cancel',
    'confirmVariant' => 'danger',
])

{{--
    Accessible confirmation around an existing POST form action.
    Uses x-ui.dialog (Task 23a focus trap / Escape / restore). Cancel and Escape do not submit.
--}}
<x-ui.dialog :title="$title" :description="$description" :name="$name">
    <x-slot:trigger>
        {{ $trigger }}
    </x-slot:trigger>

    <div class="text-body text-muted">
        {{ $slot }}
    </div>

    <x-slot:footer>
        <div class="flex flex-wrap items-center justify-end gap-2">
            <x-ui.button type="button" variant="secondary" x-on:click="hide()">
                {{ $cancelLabel }}
            </x-ui.button>
            <form
                method="post"
                action="{{ $action }}"
                x-data="{ submitting: false }"
                x-on:submit="
                    if (submitting || $el.dataset.submitting === '1') {
                        $event.preventDefault();
                        return;
                    }
                    submitting = true;
                    $el.dataset.submitting = '1';
                "
            >
                @csrf
                @isset($form)
                    {{ $form }}
                @endisset
                <x-ui.button
                    type="submit"
                    :variant="$confirmVariant"
                    data-dialog-initial-focus
                    x-bind:disabled="submitting"
                    x-bind:aria-busy="submitting ? 'true' : null"
                >
                    {{ $confirmLabel }}
                </x-ui.button>
            </form>
        </div>
    </x-slot:footer>
</x-ui.dialog>

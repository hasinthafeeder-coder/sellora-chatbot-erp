@props([
    'title' => 'Something went wrong',
    'message',
    'actionLabel' => 'Try again',
    'actionHref' => null,
])

<div
    role="alert"
    {{ $attributes->class(['flex flex-col items-center justify-center gap-3 px-4 py-10 text-center']) }}
>
    <div class="flex h-10 w-10 items-center justify-center rounded-lg bg-danger-bg text-danger">
        <x-ui.icon name="alert-circle" class="h-5 w-5" />
    </div>
    <div class="space-y-1">
        <h3 class="text-card-heading">{{ $title }}</h3>
        <p class="text-helper mx-auto max-w-sm">{{ $message }}</p>
    </div>
    @isset($action)
        {{ $action }}
    @elseif ($actionHref)
        <x-ui.button variant="secondary" :href="$actionHref">{{ $actionLabel }}</x-ui.button>
    @endif
</div>

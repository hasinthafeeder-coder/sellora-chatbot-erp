@props([])

@php
    $name = $workspaceUser?->name ?? 'User';
    $email = $workspaceUser?->email ?? null;
@endphp

<div x-data="dropdown()" class="relative" x-on:keydown.escape.window="close()">
    <button
        type="button"
        aria-label="User menu"
        aria-haspopup="menu"
        :aria-expanded="open.toString()"
        x-on:click="toggle()"
        class="inline-flex h-9 w-9 items-center justify-center rounded-md bg-transparent text-muted transition-colors hover:bg-secondary-100 hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
    >
        <x-ui.icon name="user" class="h-4 w-4" />
    </button>

    <div
        x-show="open"
        x-cloak
        x-on:click.outside="close()"
        role="menu"
        class="absolute top-full right-0 z-40 mt-1 w-56 overflow-hidden rounded-lg border border-border bg-surface py-1 shadow-md"
    >
        <div class="border-b border-border px-3 py-2">
            <p class="text-label truncate">{{ $name }}</p>
            @if ($email)
                <p class="text-helper truncate">{{ $email }}</p>
            @endif
        </div>

        <button
            type="button"
            role="menuitem"
            disabled
            title="Profile is not available yet"
            class="flex w-full cursor-not-allowed items-center gap-2 px-3 py-2 text-left text-sm text-muted opacity-70"
        >
            <x-ui.icon name="user" class="h-4 w-4" />
            Profile
        </button>

        @can('settings.manage')
            <a
                href="{{ route('settings') }}"
                role="menuitem"
                class="flex w-full items-center gap-2 px-3 py-2 text-sm text-foreground transition-colors hover:bg-secondary-50"
                x-on:click="close()"
            >
                <x-ui.icon name="settings" class="h-4 w-4" />
                Settings
            </a>
        @endcan

        <div class="border-t border-border">
            <form method="POST" action="{{ route('sign-out') }}">
                @csrf
                <button
                    type="submit"
                    role="menuitem"
                    class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-foreground transition-colors hover:bg-secondary-50"
                >
                    <x-ui.icon name="log-out" class="h-4 w-4" />
                    Sign out
                </button>
            </form>
        </div>
    </div>
</div>

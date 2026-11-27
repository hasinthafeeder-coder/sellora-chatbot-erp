@props([])

<header
    {{ $attributes->class([
        'flex h-[var(--sellora-topbar-height)] items-center gap-3 border-b border-border bg-surface/95 px-3 shadow-sm backdrop-blur-sm sm:px-5',
    ]) }}
>
    <div class="flex min-w-0 flex-1 items-center gap-2.5">
        <x-ui.button
            type="button"
            variant="icon"
            class="lg:hidden"
            aria-label="Open navigation"
            aria-haspopup="dialog"
            x-ref="mobileMenuTrigger"
            x-on:click="openMobile()"
        >
            <x-ui.icon name="menu" class="h-5 w-5" />
        </x-ui.button>

        <div class="flex min-w-0 items-center gap-2 lg:hidden">
            <span class="shell-brand-mark" aria-hidden="true">S</span>
            <span class="truncate text-sm font-semibold tracking-tight text-foreground">
                Sellora
            </span>
        </div>

        <div class="hidden min-w-0 items-center gap-2 lg:flex">
            <x-layout.business-switcher />
        </div>
    </div>

    <div class="hidden max-w-md flex-1 md:block">
        <div
            class="text-helper flex h-9 items-center gap-2 rounded-lg border border-border bg-secondary-50 px-3"
            aria-disabled="true"
            title="Global search is not available yet"
        >
            <x-ui.icon name="search" class="h-4 w-4 text-muted" />
            <span class="text-muted">Search workspace</span>
            <span class="sr-only">Global search is not available yet</span>
        </div>
    </div>

    <div class="flex items-center gap-1.5">
        <x-ui.button
            type="button"
            variant="icon"
            class="hidden sm:inline-flex"
            aria-label="Notifications unavailable"
            disabled
            title="Notifications are not available yet"
        >
            <x-ui.icon name="bell" class="h-4 w-4" />
        </x-ui.button>

        <x-layout.user-menu />
    </div>
</header>

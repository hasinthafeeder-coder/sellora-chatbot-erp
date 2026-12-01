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
            <div class="min-w-0">
                <p class="text-[10px] font-semibold tracking-wider text-muted uppercase">FeederDigital</p>
                <p class="truncate text-sm font-semibold tracking-tight text-foreground">System Administration</p>
            </div>
        </div>

        <div class="hidden min-w-0 lg:block">
            <p class="text-helper">Platform administration · separate from tenant workspaces</p>
        </div>
    </div>

    <div class="flex items-center gap-1.5">
        <form method="POST" action="{{ route('sign-out') }}">
            @csrf
            <x-ui.button type="submit" variant="secondary" size="sm">
                <x-ui.icon name="log-out" class="h-4 w-4" />
                Sign out
            </x-ui.button>
        </form>
    </div>
</header>

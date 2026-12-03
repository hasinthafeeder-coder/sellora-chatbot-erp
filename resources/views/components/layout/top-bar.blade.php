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

    @if (($workspaceEligibleBusinesses ?? collect())->count() > 0)
    <div
        class="relative hidden max-w-md flex-1 md:block"
        role="search"
        x-data="workspaceSearch(@js(route('workspace.search', [], false)))"
        x-on:keydown.escape="onEscape()"
        x-on:click.outside="close()"
        x-on:focusout="$nextTick(() => { if (! $el.contains(document.activeElement)) close() })"
    >
        <label for="workspace-search-input" class="sr-only">Search workspace</label>
        <div class="relative">
            <x-ui.icon
                name="search"
                class="pointer-events-none absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 text-muted"
            />
            <input
                id="workspace-search-input"
                x-ref="input"
                x-model="query"
                type="text"
                autocomplete="off"
                spellcheck="false"
                maxlength="100"
                placeholder="Search products, customers, orders, conversations"
                role="combobox"
                aria-autocomplete="list"
                aria-haspopup="listbox"
                aria-controls="workspace-search-panel"
                x-bind:aria-expanded="open ? 'true' : 'false'"
                x-bind:aria-activedescendant="activeDescendant"
                class="h-9 w-full rounded-lg border border-border bg-surface py-2 pr-9 pl-9 text-sm text-foreground placeholder:text-muted hover:border-border-strong focus-visible:outline-2 focus-visible:outline-offset-0 focus-visible:outline-primary-600"
                x-on:input="onInput()"
                x-on:focus="openPanel()"
                x-on:keydown.arrow-down.prevent="move(1)"
                x-on:keydown.arrow-up.prevent="move(-1)"
                x-on:keydown.enter="onEnter($event)"
            >
            <x-ui.icon
                name="loader"
                class="absolute top-1/2 right-3 h-4 w-4 -translate-y-1/2 animate-spin text-muted"
                x-show="loading"
                x-cloak
            />
            <button
                type="button"
                class="absolute top-1/2 right-2 inline-flex h-6 w-6 -translate-y-1/2 items-center justify-center rounded text-muted hover:text-foreground focus-visible:outline-2 focus-visible:outline-primary-600"
                aria-label="Clear search"
                x-show="query !== '' && ! loading"
                x-cloak
                x-on:click="clear()"
            >
                <x-ui.icon name="x" class="h-4 w-4" />
            </button>
        </div>

        <p class="sr-only" role="status" aria-live="polite" x-text="open ? status : ''"></p>

        <div
            id="workspace-search-panel"
            class="absolute top-full right-0 left-0 z-50 mt-1 max-h-96 overflow-y-auto rounded-lg border border-border bg-surface shadow-lg"
            x-show="open"
            x-cloak
        >
            <p class="text-helper px-3 py-3 text-muted" x-show="loading && ! hasResults">Searching…</p>

            <p class="px-3 py-3 text-sm text-danger" x-show="error && ! loading" role="alert">
                Search is unavailable right now. Please try again.
            </p>

            <p
                class="text-helper px-3 py-3 text-muted"
                x-show="! loading && ! error && tooShort"
            >
                Type at least 2 characters to search.
            </p>

            <p
                class="text-helper px-3 py-3 text-muted"
                x-show="! loading && ! error && ! tooShort && ! hasResults"
            >
                No results found.
            </p>

            <div role="listbox" aria-label="Workspace search results" x-show="hasResults && ! error">
                <template x-for="group in groups" x-bind:key="group.key">
                    <div role="group" x-bind:aria-label="group.label">
                        <p
                            class="text-helper px-3 pt-3 pb-1 font-semibold tracking-wide text-muted uppercase"
                            x-text="group.label"
                        ></p>
                        <template x-for="item in group.items" x-bind:key="group.key + '-' + item.id">
                            <a
                                role="option"
                                tabindex="-1"
                                class="block px-3 py-2 text-sm hover:bg-secondary-50"
                                x-bind:id="optionId(item)"
                                x-bind:href="item.url"
                                x-bind:aria-selected="isActive(item) ? 'true' : 'false'"
                                x-bind:class="isActive(item) ? 'bg-secondary-50' : ''"
                                x-on:mousemove="activeIndex = items.indexOf(item)"
                            >
                                <span class="block truncate font-medium text-foreground" x-text="item.title"></span>
                                <span
                                    class="text-helper block truncate text-muted"
                                    x-show="item.subtitle"
                                    x-text="item.subtitle"
                                ></span>
                            </a>
                        </template>
                    </div>
                </template>
            </div>
        </div>
    </div>
    @endif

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

@props([
    'collapsible' => false,
    'mobile' => false,
])

@php
    use App\Support\Admin\Navigation;

    $groups = Navigation::groups();
@endphp

<aside
    @if ($collapsible)
        :data-collapsed="collapsed || undefined"
        :class="collapsed
            ? 'flex h-full flex-col border-r border-border bg-secondary-50 w-[var(--sellora-sidebar-collapsed-width)]'
            : 'flex h-full flex-col border-r border-border bg-secondary-50 w-[var(--sellora-sidebar-width)]'"
    @else
        {{ $attributes->class(['flex h-full w-[var(--sellora-sidebar-width)] flex-col border-r border-border bg-secondary-50']) }}
    @endif
>
    <div
        class="flex h-[var(--sellora-topbar-height)] items-center border-b border-border bg-surface"
        @if ($collapsible)
            :class="collapsed ? 'justify-center px-2' : 'gap-2.5 px-4'"
        @else
            class="gap-2.5 px-4"
        @endif
    >
        <span class="shell-brand-mark" aria-hidden="true">{{ \App\Support\Brand::markLetter() }}</span>
        @if ($collapsible)
            <div class="min-w-0" x-show="!collapsed" x-cloak>
                <p class="text-[10px] font-semibold tracking-wider text-muted uppercase">{{ \App\Support\Brand::operatorName() }}</p>
                <p class="truncate text-sm font-semibold tracking-tight text-foreground">{{ \App\Support\Brand::productName() }} System Administration</p>
            </div>
            <span class="sr-only" x-show="collapsed">{{ \App\Support\Brand::productName() }} System Administration</span>
        @else
            <div class="min-w-0">
                <p class="text-[10px] font-semibold tracking-wider text-muted uppercase">{{ \App\Support\Brand::operatorName() }}</p>
                <p class="truncate text-sm font-semibold tracking-tight text-foreground">{{ \App\Support\Brand::productName() }} System Administration</p>
            </div>
        @endif
    </div>

    <nav aria-label="System administration" class="flex-1 overflow-y-auto px-2.5 py-4">
        <div class="space-y-5">
            @foreach ($groups as $group)
                <div>
                    @if ($collapsible)
                        <p
                            class="text-helper mb-2 px-2.5 font-semibold tracking-wider uppercase"
                            x-show="!collapsed"
                        >{{ $group['label'] }}</p>
                        <span class="sr-only" x-show="collapsed">{{ $group['label'] }}</span>
                    @else
                        <p class="text-helper mb-2 px-2.5 font-semibold tracking-wider uppercase">{{ $group['label'] }}</p>
                    @endif

                    <ul class="space-y-0.5" data-testid="admin-nav-group-{{ $group['id'] }}">
                        @foreach ($group['items'] as $item)
                            @php
                                $active = Navigation::isItemActive($item['href']);
                                // Prefer configured relative href (tenant convention). Fall back to named route.
                                $href = $item['href'] ?? route($item['route']);
                            @endphp
                            <li>
                                <a
                                    href="{{ $href }}"
                                    data-testid="admin-nav-{{ $item['id'] }}"
                                    title="{{ $item['label'] }}"
                                    @if ($mobile) x-on:click="closeMobile()" @endif
                                    @if ($collapsible) :title="collapsed ? @js($item['label']) : null" @endif
                                    @if ($active) aria-current="page" @endif
                                    class="shell-nav-link focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
                                    @if ($collapsible) :class="collapsed ? 'justify-center px-2' : ''" @endif
                                >
                                    <x-ui.icon :name="$item['icon']" class="h-4 w-4 shrink-0 opacity-80" />
                                    <span @if ($collapsible) :class="collapsed ? 'sr-only' : ''" @endif>
                                        {{ $item['label'] }}
                                    </span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </div>
    </nav>

    @if ($collapsible)
        <div class="border-t border-border bg-surface p-2" :class="collapsed ? 'flex justify-center' : ''">
            <button
                type="button"
                class="inline-flex h-9 items-center justify-start gap-2.5 rounded-md px-3 text-xs font-medium text-secondary-700 transition-colors hover:bg-secondary-100 hover:text-foreground focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
                :class="collapsed ? 'w-auto justify-center px-2' : 'w-full'"
                :aria-label="collapsed ? 'Expand sidebar' : 'Collapse sidebar'"
                :aria-pressed="collapsed.toString()"
                x-on:click="toggleCollapsed()"
            >
                <template x-if="!collapsed">
                    <span class="inline-flex items-center gap-2.5">
                        <x-ui.icon name="panel-left-close" class="h-4 w-4" />
                        <span>Collapse</span>
                    </span>
                </template>
                <template x-if="collapsed">
                    <span class="inline-flex items-center">
                        <x-ui.icon name="panel-left-open" class="h-4 w-4" />
                    </span>
                </template>
            </button>
        </div>
    @endif
</aside>

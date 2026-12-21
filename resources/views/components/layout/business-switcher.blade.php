@props([])

@php
    /** @var \Illuminate\Support\Collection<int, \App\Domain\Businesses\Models\Business> $eligible */
    $eligible = $workspaceEligibleBusinesses ?? collect();
    $active = $workspaceBusiness ?? null;
    $count = $eligible->count();
@endphp

@if ($count === 0)
    <div {{ $attributes->class(['inline-flex h-9 max-w-xs items-center gap-2 rounded-lg border border-dashed border-border bg-secondary-50 px-2.5 text-sm']) }}>
        <span class="text-helper truncate">No business yet</span>
        <a
            href="{{ route('businesses.create') }}"
            class="shrink-0 font-medium text-primary-700 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
        >
            Create business
        </a>
    </div>
@elseif ($count === 1)
    @php
        $only = $eligible->first();
    @endphp
    <div {{ $attributes->class(['inline-flex h-9 max-w-xs items-center gap-2 rounded-lg border border-border bg-secondary-50 px-2.5 text-sm']) }}>
        <span class="flex h-5 w-5 items-center justify-center rounded bg-primary-100 text-[0.625rem] font-bold text-primary-700" aria-hidden="true">B</span>
        <span class="truncate font-medium text-foreground">{{ $only->name }}</span>
        <a
            href="{{ route('businesses.create') }}"
            class="shrink-0 font-medium text-primary-700 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
        >
            Add Business
        </a>
    </div>
@else
    <div x-data="dropdown()" class="relative" x-on:keydown.escape.window="close()">
        <button
            type="button"
            aria-haspopup="listbox"
            :aria-expanded="open.toString()"
            x-on:click="toggle()"
            class="inline-flex h-9 max-w-xs items-center gap-2 rounded-lg border border-border bg-secondary-50 px-2.5 text-sm transition-colors hover:border-border-strong hover:bg-surface focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
        >
            <span class="truncate font-medium text-foreground">{{ $active?->name ?? 'Select business' }}</span>
            <x-ui.icon name="chevrons-up-down" class="h-3.5 w-3.5 shrink-0 text-muted" />
        </button>

        <div
            x-show="open"
            x-cloak
            x-on:click.outside="close()"
            class="absolute top-full left-0 z-40 mt-1 min-w-[14rem] overflow-hidden rounded-lg border border-border bg-surface shadow-md"
        >
            <p class="text-helper border-b border-border px-3 py-2 font-medium tracking-wide uppercase">
                Businesses
            </p>
            <ul role="listbox" aria-label="Select business" class="max-h-64 overflow-auto py-1">
                @foreach ($eligible as $business)
                    @php
                        $isActive = $active !== null && (int) $active->id === (int) $business->id;
                    @endphp
                    <li role="option" aria-selected="{{ $isActive ? 'true' : 'false' }}">
                        @if ($isActive)
                            <div class="flex w-full items-center gap-2 bg-primary-50 px-3 py-2 text-left text-sm text-primary-700">
                                <span class="flex-1 truncate">{{ $business->name }}</span>
                                <x-ui.icon name="check" class="h-4 w-4 shrink-0" />
                            </div>
                        @else
                            <form method="POST" action="{{ route('business.switch') }}">
                                @csrf
                                <input type="hidden" name="business_id" value="{{ $business->id }}">
                                <button
                                    type="submit"
                                    class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm text-foreground transition-colors hover:bg-secondary-50"
                                >
                                    <span class="flex-1 truncate">{{ $business->name }}</span>
                                </button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
            <div class="border-t border-border p-1">
                <a
                    href="{{ route('businesses.create') }}"
                    class="flex w-full items-center gap-2 rounded-md px-3 py-2 text-left text-sm text-foreground transition-colors hover:bg-secondary-50"
                >
                    <x-ui.icon name="plus" class="h-4 w-4 shrink-0" />
                    Add Business
                </a>
            </div>
        </div>
    </div>
@endif

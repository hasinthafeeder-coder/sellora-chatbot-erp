<x-layout.app :title="$title">
    <x-layout.content-container>
        <x-layout.page-header
            :title="$title"
            :description="$description"
            :breadcrumbs="$breadcrumbs"
        />
        <div class="rounded-xl border border-dashed border-border bg-secondary-50/50 px-4 py-6">
            <x-feedback.empty-state
                :title="$title.' is coming later'"
                :description="$phaseNote ?? $title.' will be implemented in a later Sellora phase.'"
            >
                <x-slot:icon>
                    <x-ui.icon name="layout-dashboard" class="h-5 w-5" />
                </x-slot:icon>
                @if (! empty($actionHref) && ! empty($actionLabel))
                    <x-slot:action>
                        <x-ui.button :href="$actionHref" variant="secondary">
                            {{ $actionLabel }}
                        </x-ui.button>
                    </x-slot:action>
                @endif
            </x-feedback.empty-state>
        </div>
    </x-layout.content-container>
</x-layout.app>

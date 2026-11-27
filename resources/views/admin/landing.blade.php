<x-layout.admin title="System Administration">
    <x-layout.page-header
        title="System administration"
        description="Platform administration for FeederDigital operators. Tenant workspace access remains separate and membership-gated."
    />

    <x-layout.section title="Directory" description="Platform-scoped directories that do not open tenant workspaces.">
        <a
            href="{{ route('admin.businesses.index') }}"
            class="workspace-shortcut max-w-xl"
        >
            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                <x-ui.icon name="clipboard-list" class="h-5 w-5" />
            </span>
            <span class="min-w-0">
                <span class="text-card-heading block">Tenant business directory</span>
                <span class="text-helper mt-0.5 block">Search businesses and activate or deactivate accounts.</span>
            </span>
        </a>
    </x-layout.section>
</x-layout.admin>

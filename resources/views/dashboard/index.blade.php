<x-layout.app title="Dashboard">
    <x-layout.content-container>
        <x-layout.page-header
            title="Dashboard"
            description="{{ ($workspaceBusiness ?? null) ? 'Workspace overview for '.$workspaceBusiness->name.'.' : 'Overview of your business workspace.' }}"
        />

        @unless ($hasBusinessMembership ?? false)
            <x-ui.card padding="lg" class="text-center">
                <x-feedback.empty-state
                    title="No business membership"
                    description="Your account is signed in, but you are not a member of any active business. Create a business to start your workspace — Sellora will not assign one automatically."
                >
                    <x-slot:action>
                        <x-ui.button href="{{ route('businesses.create') }}" size="lg">
                            <x-ui.icon name="plus" class="h-4 w-4" />
                            Create business
                        </x-ui.button>
                    </x-slot:action>
                </x-feedback.empty-state>
            </x-ui.card>
        @else
            <div class="space-y-8">
                @if ($workspaceBusiness ?? null)
                    <section
                        aria-label="Active business"
                        class="overflow-hidden rounded-xl border border-border bg-surface shadow-sm"
                    >
                        <div class="flex flex-col gap-4 border-b border-border bg-primary-50/60 px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                            <div class="min-w-0 space-y-1">
                                <p class="text-helper font-semibold tracking-wider uppercase">Active business</p>
                                <h2 class="truncate text-xl font-semibold tracking-tight text-foreground">
                                    {{ $workspaceBusiness->name }}
                                </h2>
                                <p class="text-helper">
                                    {{ $workspaceBusiness->currency }}
                                    · {{ $workspaceBusiness->timezone }}
                                    @if ($workspaceBusiness->is_active)
                                        · <span class="text-success">Active</span>
                                    @else
                                        · <span class="text-muted">Inactive</span>
                                    @endif
                                </p>
                            </div>
                            <div class="flex flex-wrap gap-2">
                                <x-ui.button variant="secondary" href="{{ route('settings') }}">
                                    <x-ui.icon name="settings" class="h-4 w-4" />
                                    Settings
                                </x-ui.button>
                                <x-ui.button href="{{ route('orders.create') }}">
                                    <x-ui.icon name="plus" class="h-4 w-4" />
                                    New draft order
                                </x-ui.button>
                            </div>
                        </div>
                    </section>
                @endif

                <section aria-label="Key metrics">
                    <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                        <x-ui.stat-card title="Today's Sales" supporting-text="Awaiting authoritative data">
                            <x-slot:icon>
                                <x-ui.icon name="shopping-bag" class="h-4 w-4" />
                            </x-slot:icon>
                            <span class="inline-flex items-center" aria-label="Data not available yet">
                                <x-feedback.skeleton class="h-7 w-24" />
                            </span>
                        </x-ui.stat-card>
                        <x-ui.stat-card title="Gross Profit" supporting-text="Awaiting authoritative data">
                            <x-slot:icon>
                                <x-ui.icon name="trending-up" class="h-4 w-4" />
                            </x-slot:icon>
                            <span class="inline-flex items-center" aria-label="Data not available yet">
                                <x-feedback.skeleton class="h-7 w-24" />
                            </span>
                        </x-ui.stat-card>
                        <x-ui.stat-card title="Expenses" supporting-text="Awaiting authoritative data">
                            <x-slot:icon>
                                <x-ui.icon name="wallet" class="h-4 w-4" />
                            </x-slot:icon>
                            <span class="inline-flex items-center" aria-label="Data not available yet">
                                <x-feedback.skeleton class="h-7 w-24" />
                            </span>
                        </x-ui.stat-card>
                        <x-ui.stat-card title="Orders" supporting-text="Awaiting authoritative data">
                            <x-slot:icon>
                                <x-ui.icon name="clipboard-list" class="h-4 w-4" />
                            </x-slot:icon>
                            <span class="inline-flex items-center" aria-label="Data not available yet">
                                <x-feedback.skeleton class="h-7 w-24" />
                            </span>
                        </x-ui.stat-card>
                    </div>
                </section>

                <x-layout.section
                    title="Workspace shortcuts"
                    description="Jump into the modules available for this business."
                >
                    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
                        <a href="{{ route('customers.index') }}" class="workspace-shortcut">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                                <x-ui.icon name="users" class="h-5 w-5" />
                            </span>
                            <span class="min-w-0">
                                <span class="text-card-heading block">Customers</span>
                                <span class="text-helper mt-0.5 block">Manage customer records</span>
                            </span>
                        </a>
                        <a href="{{ route('products.index') }}" class="workspace-shortcut">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                                <x-ui.icon name="package" class="h-5 w-5" />
                            </span>
                            <span class="min-w-0">
                                <span class="text-card-heading block">Products</span>
                                <span class="text-helper mt-0.5 block">Browse and edit the catalog</span>
                            </span>
                        </a>
                        <a href="{{ route('inventory.index') }}" class="workspace-shortcut">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                                <x-ui.icon name="boxes" class="h-5 w-5" />
                            </span>
                            <span class="min-w-0">
                                <span class="text-card-heading block">Inventory</span>
                                <span class="text-helper mt-0.5 block">Review stock and movements</span>
                            </span>
                        </a>
                        <a href="{{ route('orders.index') }}" class="workspace-shortcut">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                                <x-ui.icon name="clipboard-list" class="h-5 w-5" />
                            </span>
                            <span class="min-w-0">
                                <span class="text-card-heading block">Orders</span>
                                <span class="text-helper mt-0.5 block">Draft and review sales orders</span>
                            </span>
                        </a>
                        <a href="{{ route('conversations') }}" class="workspace-shortcut">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-ai-bg text-ai">
                                <x-ui.icon name="message-square" class="h-5 w-5" />
                            </span>
                            <span class="min-w-0">
                                <span class="text-card-heading block">Conversations</span>
                                <span class="text-helper mt-0.5 block">Sales Proof chat surface</span>
                            </span>
                        </a>
                        <a href="{{ route('categories.index') }}" class="workspace-shortcut">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                                <x-ui.icon name="folder-tree" class="h-5 w-5" />
                            </span>
                            <span class="min-w-0">
                                <span class="text-card-heading block">Categories</span>
                                <span class="text-helper mt-0.5 block">Organize catalog structure</span>
                            </span>
                        </a>
                    </div>
                </x-layout.section>

                <x-layout.section
                    title="Sales overview"
                    description="Charts and trends will appear when reporting data is available."
                >
                    <div class="rounded-xl border border-dashed border-border bg-secondary-50/50 px-4 py-10">
                        <x-feedback.empty-state
                            title="No sales overview yet"
                            description="This section is reserved for backend-powered sales analytics."
                        >
                            <x-slot:icon>
                                <x-ui.icon name="bar-chart-3" class="h-5 w-5" />
                            </x-slot:icon>
                        </x-feedback.empty-state>
                    </div>
                </x-layout.section>

                <div class="grid gap-6 lg:grid-cols-2">
                    <x-layout.section
                        title="Recent sales"
                        description="Latest sales activity from your business."
                    >
                        <div class="rounded-xl border border-border bg-surface px-2 py-2 shadow-sm">
                            <x-feedback.empty-state
                                title="No recent sales"
                                description="Sales records will appear here once the Sales module is connected."
                            />
                        </div>
                    </x-layout.section>

                    <x-layout.section
                        title="Attention needed"
                        description="Items that may need operator follow-up."
                    >
                        <div class="rounded-xl border border-border bg-surface px-2 py-2 shadow-sm">
                            <x-feedback.empty-state
                                title="Nothing needs attention"
                                description="Operational alerts will appear here when available."
                            >
                                <x-slot:icon>
                                    <x-ui.icon name="check-circle" class="h-5 w-5" />
                                </x-slot:icon>
                            </x-feedback.empty-state>
                        </div>
                    </x-layout.section>
                </div>
            </div>
        @endunless
    </x-layout.content-container>
</x-layout.app>

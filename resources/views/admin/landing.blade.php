<x-layout.admin title="System Administration">
    <x-layout.page-header
        title="System administration"
        description="Platform administration for {{ \App\Support\Brand::operatorName() }} operators. Tenant workspace access remains separate and membership-gated."
    />

    <div class="space-y-8">
        <section
            aria-label="Platform context"
            class="overflow-hidden rounded-xl border border-border bg-surface shadow-sm"
        >
            <div class="flex flex-col gap-4 border-b border-border bg-primary-50/60 px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                <div class="min-w-0 space-y-1">
                    <p class="text-helper font-semibold tracking-wider uppercase">Platform boundary</p>
                    <h2 class="truncate text-xl font-semibold tracking-tight text-foreground">
                        {{ \App\Support\Brand::productName() }} System Administration
                    </h2>
                    <p class="text-helper">
                        No tenant BusinessContext · billing estimates only · Stripe webhooks verify payments
                    </p>
                </div>
                <div class="flex flex-wrap gap-2">
                    <x-ui.button variant="secondary" href="{{ route('admin.analytics.index') }}">
                        <x-ui.icon name="bar-chart-3" class="h-4 w-4" />
                        Platform analytics
                    </x-ui.button>
                    <x-ui.button variant="secondary" href="{{ route('admin.businesses.index') }}">
                        <x-ui.icon name="users" class="h-4 w-4" />
                        Business directory
                    </x-ui.button>
                    <x-ui.button href="{{ route('admin.billing.plans.create') }}">
                        <x-ui.icon name="plus" class="h-4 w-4" />
                        Create billing plan
                    </x-ui.button>
                </div>
            </div>
        </section>

        <x-layout.section title="Operations" description="Platform-wide chatbot operational analytics. No message bodies or customer personal data.">
            <a href="{{ route('admin.analytics.index') }}" class="workspace-shortcut max-w-xl">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                    <x-ui.icon name="bar-chart-3" class="h-5 w-5" />
                </span>
                <span class="min-w-0">
                    <span class="text-card-heading block">Chatbot platform analytics</span>
                    <span class="text-helper mt-0.5 block">Aggregate conversations, AI replies, handovers, and connection health.</span>
                </span>
            </a>
        </x-layout.section>

        <x-layout.section title="Directory" description="Platform-scoped directories that do not open tenant workspaces.">
            <a href="{{ route('admin.businesses.index') }}" class="workspace-shortcut max-w-xl">
                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                    <x-ui.icon name="clipboard-list" class="h-5 w-5" />
                </span>
                <span class="min-w-0">
                    <span class="text-card-heading block">Tenant business directory</span>
                    <span class="text-helper mt-0.5 block">Search businesses and activate or deactivate accounts.</span>
                </span>
            </a>
        </x-layout.section>

        <x-layout.section title="Billing" description="Hybrid AI usage plans and estimated extra charges. No payment collection.">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                <a href="{{ route('admin.billing.plans.index') }}" class="workspace-shortcut">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                        <x-ui.icon name="clipboard-list" class="h-5 w-5" />
                    </span>
                    <span class="min-w-0">
                        <span class="text-card-heading block">Billing plans</span>
                        <span class="text-helper mt-0.5 block">Configure included allowance and extra-usage rates.</span>
                    </span>
                </a>
                <a href="{{ route('admin.billing.assignments.create') }}" class="workspace-shortcut">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                        <x-ui.icon name="plus" class="h-5 w-5" />
                    </span>
                    <span class="min-w-0">
                        <span class="text-card-heading block">Assign plan</span>
                        <span class="text-helper mt-0.5 block">Attach an active plan to a tenant business.</span>
                    </span>
                </a>
                <a href="{{ route('admin.billing.usage.index') }}" class="workspace-shortcut">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                        <x-ui.icon name="wallet" class="h-5 w-5" />
                    </span>
                    <span class="min-w-0">
                        <span class="text-card-heading block">Tenant usage</span>
                        <span class="text-helper mt-0.5 block">Inspect period summaries and ledger outcomes.</span>
                    </span>
                </a>
                <a href="{{ route('admin.billing.profitability.index') }}" class="workspace-shortcut">
                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                        <x-ui.icon name="bar-chart-3" class="h-5 w-5" />
                    </span>
                    <span class="min-w-0">
                        <span class="text-card-heading block">Credits &amp; profitability</span>
                        <span class="text-helper mt-0.5 block">AI credit balances, provider cost, and contribution estimates.</span>
                    </span>
                </a>
            </div>
        </x-layout.section>

        <x-ui.card>
            <x-forms.form-section
                title="Reconciliation"
                description="Period summaries are derived aggregates. Ledger entries are authoritative and immutable."
            >
                <p class="text-body text-muted">
                    Operators reconcile summaries with
                    <code class="text-sm">php artisan sellora:reconcile-ai-usage-billing</code>
                    (dry-run by default; add <code class="text-sm">--repair</code> only after reviewing discrepancies).
                    There is no public HTTP endpoint for reconciliation.
                </p>
            </x-forms.form-section>
        </x-ui.card>
    </div>
</x-layout.admin>

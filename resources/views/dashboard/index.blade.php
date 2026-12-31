@php
    use App\Support\Ui\MoneyFormatter;

    $ai = $dashboard['ai'] ?? null;
    $billing = $dashboard['billing'] ?? null;
    $credits = $dashboard['credits'] ?? null;
    $creditBalance = is_array($credits) ? ($credits['balance'] ?? null) : null;
    $orders = $dashboard['orders'] ?? null;
    $expenses = $dashboard['expenses'] ?? null;
    $sales = $dashboard['sales'] ?? null;
    $lifecycle = $dashboard['lifecycle'] ?? null;
    $profit = $dashboard['profit'] ?? null;
    $lowStock = $dashboard['low_stock'] ?? null;
    $range = $dashboard['range'] ?? null;
    $billingSummary = is_array($billing) ? ($billing['summary'] ?? null) : null;
    $billingConfigured = (bool) ($billing['configured'] ?? false);
    $moduleEnabled = fn (string $module): bool => ($workspaceModules ?? null) === null || in_array($module, $workspaceModules, true);
    $chatbotEnabled = $moduleEnabled('chatbot');
    $erpEnabled = $moduleEnabled('erp');
@endphp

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
                    description="Your account is signed in, but you are not a member of any active business. Create a business to start your workspace — {{ \App\Support\Brand::productName() }} will not assign one automatically."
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
                @if (! empty($onboarding) && empty($onboarding['complete']) && auth()->user()->can('settings.manage'))
                    <section aria-label="Workspace setup checklist" class="space-y-4">
                        <x-ui.card padding="lg">
                            <div class="space-y-4">
                                <div class="space-y-1">
                                    <h2 class="text-lg font-semibold tracking-tight text-foreground">Workspace setup</h2>
                                    <p class="text-helper">
                                        {{ $onboarding['completed_count'] }} of {{ $onboarding['total_count'] }} readiness steps complete.
                                        Tenant isolation and membership checks are already enforced — these steps finish commercial AI readiness.
                                    </p>
                                </div>

                                @php
                                    $eligibility = $onboarding['eligibility'] ?? null;
                                @endphp
                                @if (is_array($eligibility) && ! in_array($eligibility['code'] ?? 'ok', ['ok', 'ok_credit_metering'], true))
                                    <x-feedback.alert
                                        :tone="($eligibility['enforcement_enabled'] ?? false) ? 'warning' : 'neutral'"
                                        title="{{ ($eligibility['enforcement_enabled'] ?? false) ? 'AI replies would be paused' : 'AI eligibility gap (enforcement off)' }}"
                                    >
                                        {{ $eligibility['reason'] ?? 'Billing plan or allowance needs attention.' }}
                                        @if (! ($eligibility['enforcement_enabled'] ?? false))
                                            Production should set <code class="text-xs">SELLORA_AI_ELIGIBILITY_ENFORCEMENT=true</code> after plans are assigned.
                                        @endif
                                    </x-feedback.alert>
                                @endif

                                <ul class="space-y-3">
                                    @foreach ($onboarding['items'] as $item)
                                        <li class="flex flex-col gap-2 rounded-lg border border-border px-4 py-3 sm:flex-row sm:items-center sm:justify-between">
                                            <div class="min-w-0 space-y-1">
                                                <p class="font-medium text-foreground">
                                                    @if ($item['done'])
                                                        <span class="text-success">Done</span>
                                                    @else
                                                        <span class="text-muted">Todo</span>
                                                    @endif
                                                    · {{ $item['title'] }}
                                                </p>
                                                <p class="text-helper">{{ $item['description'] }}</p>
                                            </div>
                                            @if (! $item['done'] && ! empty($item['href']))
                                                <x-ui.button href="{{ $item['href'] }}" variant="secondary" size="sm">
                                                    {{ $item['label'] ?? 'Open' }}
                                                </x-ui.button>
                                            @endif
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        </x-ui.card>
                    </section>
                @endif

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
                                @can('settings.manage')
                                    <x-ui.button variant="secondary" href="{{ route('settings') }}">
                                        <x-ui.icon name="settings" class="h-4 w-4" />
                                        Settings
                                    </x-ui.button>
                                @endcan
                                <x-ui.button href="{{ route('orders.create') }}">
                                    <x-ui.icon name="plus" class="h-4 w-4" />
                                    New draft order
                                </x-ui.button>
                            </div>
                        </div>
                    </section>
                @endif

                @if ($dashboard)
                    <x-ui.card>
                        <x-analytics.date-filter
                            :action="route('dashboard')"
                            :filters="$filters ?? []"
                            :range="$range"
                        />
                    </x-ui.card>

                    @if ($chatbotEnabled && auth()->user()->can('reports.view'))
                    <section aria-label="AI messaging activity">
                        <div class="mb-3">
                            <h2 class="text-lg font-semibold tracking-tight text-foreground">AI messaging activity</h2>
                            <p class="text-helper mt-1">
                                Period metrics from chatbot analytics for {{ $range['from_date'] }} → {{ $range['to_date'] }}.
                            </p>
                        </div>
                        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                            <x-ui.stat-card title="Inbound messages" supporting-text="Customer messages in period">
                                <x-slot:icon>
                                    <x-ui.icon name="message-square" class="h-4 w-4" />
                                </x-slot:icon>
                                {{ number_format($ai['inbound_messages']) }}
                            </x-ui.stat-card>
                            <x-ui.stat-card title="Successful AI replies" supporting-text="Outbound assistant success">
                                <x-slot:icon>
                                    <x-ui.icon name="check-circle" class="h-4 w-4" />
                                </x-slot:icon>
                                {{ number_format($ai['successful_ai_replies']) }}
                            </x-ui.stat-card>
                            <x-ui.stat-card title="AI processing failures" supporting-text="Inbound turns with ai_error">
                                <x-slot:icon>
                                    <x-ui.icon name="alert-triangle" class="h-4 w-4" />
                                </x-slot:icon>
                                {{ number_format($ai['ai_processing_failures']) }}
                            </x-ui.stat-card>
                            <x-ui.stat-card title="Human handovers" supporting-text="handover_requested events">
                                <x-slot:icon>
                                    <x-ui.icon name="users" class="h-4 w-4" />
                                </x-slot:icon>
                                {{ number_format($ai['human_handovers']) }}
                            </x-ui.stat-card>
                        </div>
                        <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                            <x-ui.stat-card title="Gateway successes" supporting-text="AI request events = success">
                                {{ number_format($ai['gateway_successful_requests']) }}
                            </x-ui.stat-card>
                            <x-ui.stat-card title="Gateway failures" supporting-text="AI request events ≠ success">
                                {{ number_format($ai['gateway_failed_requests']) }}
                            </x-ui.stat-card>
                            <x-ui.stat-card title="Awaiting human" supporting-text="Handover or missed while paused, not period-filtered">
                                {{ number_format($ai['awaiting_human']) }}
                            </x-ui.stat-card>
                        </div>
                    </section>
                    @endif

                    {{-- Everyone answering customers needs to know the bot is silent. Balances are for the owner. --}}
                    @if ($chatbotEnabled && ($credits['states']['ai_paused'] ?? false))
                        <x-feedback.alert tone="danger" title="Automatic AI replies are paused" data-testid="dashboard-ai-paused">
                            @can('billing.manage')
                                {{ $credits['states']['pause_reason'] ?? 'AI replies are paused.' }}
                            @endcan
                            New customer messages are still saved in your inbox.
                        </x-feedback.alert>
                    @endif

                    @can('billing.manage')
                    <section aria-label="AI credits" class="space-y-4">
                        @if ($chatbotEnabled && ! ($credits['states']['ai_paused'] ?? false) && ($credits['states']['low_credit_warning'] ?? false))
                            <x-feedback.alert tone="warning" title="AI credits are running low" data-testid="dashboard-credits-low">
                                LKR {{ $creditBalance['total_available'] ?? '0.00' }} left. Automatic replies pause when credits run out.
                            </x-feedback.alert>
                        @endif
                        <x-ui.card>
                            <x-forms.form-section
                                title="AI credit balance"
                                description="Ledger balances for this business (LKR). Distinct from the hybrid unit allowance below. Reservations are held, not used."
                            >
                                @if ($creditBalance === null || (($creditBalance['total_allocated'] ?? '0.00') === '0.00' && ($creditBalance['used'] ?? '0.00') === '0.00' && ($creditBalance['expired'] ?? '0.00') === '0.00'))
                                    <x-feedback.empty-state
                                        title="No AI credits allocated"
                                        description="Welcome, renewal or purchased credits will appear here after allocation."
                                    />
                                @endif

                                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-testid="dashboard-credit-balance">
                                    <div>
                                        <dt class="text-helper">Total allocated</dt>
                                        <dd class="font-medium text-foreground" data-testid="dashboard-credit-total-allocated">{{ $creditBalance['total_allocated'] ?? '0.00' }} LKR</dd>
                                    </div>
                                    <div>
                                        <dt class="text-helper">Used credits</dt>
                                        <dd class="font-medium text-foreground" data-testid="dashboard-credit-used">{{ $creditBalance['used'] ?? '0.00' }} LKR</dd>
                                    </div>
                                    <div>
                                        <dt class="text-helper">Remaining / spendable</dt>
                                        <dd class="font-medium text-foreground" data-testid="dashboard-credit-remaining">{{ $creditBalance['remaining'] ?? ($creditBalance['spendable'] ?? '0.00') }} LKR</dd>
                                    </div>
                                    <div>
                                        <dt class="text-helper">Expired (unused)</dt>
                                        <dd class="font-medium text-foreground" data-testid="dashboard-credit-expired">{{ $creditBalance['expired'] ?? '0.00' }} LKR</dd>
                                    </div>
                                </dl>
                                <div class="mt-4">
                                    <x-ui.button href="{{ route('billing.usage') }}" variant="secondary" size="sm">
                                        View AI credits &amp; usage
                                    </x-ui.button>
                                </div>
                            </x-forms.form-section>
                        </x-ui.card>
                    </section>

                    <section aria-label="AI usage allowance">
                        <x-ui.card>
                            <x-forms.form-section
                                title="AI usage allowance (calendar month)"
                                description="{{ $billing['estimate_label'] ?? 'Estimated extra-usage charges only — not an invoice.' }} Hybrid unit plan — not AI credit balances. Separate from the analytics date filter above."
                            >
                                @if (! $billingConfigured)
                                    <x-feedback.empty-state
                                        title="Billing plan not configured"
                                        description="{{ $billing['message'] ?? 'No active billing plan is assigned. Allowance and estimated extra usage are unavailable until a plan is assigned.' }}"
                                    />
                                @elseif (! is_array($billingSummary))
                                    <x-feedback.empty-state
                                        title="Usage summary unavailable"
                                        description="Billing is configured, but no period summary could be loaded."
                                    />
                                @else
                                    <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                                        <div>
                                            <dt class="text-helper">Included allowance</dt>
                                            <dd class="font-medium text-foreground">{{ number_format($billingSummary['included_allowance']) }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-helper">Remaining allowance</dt>
                                            <dd class="font-medium text-foreground">{{ number_format($billingSummary['remaining_allowance']) }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-helper">Extra billable units</dt>
                                            <dd class="font-medium text-foreground">{{ number_format($billingSummary['extra_billable_units']) }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-helper">Estimated extra usage</dt>
                                            <dd class="font-medium text-foreground">
                                                {{ MoneyFormatter::format($billingSummary['estimated_extra_charges'], $billingSummary['currency'] ?? ($workspaceBusiness->currency ?? 'LKR')) }}
                                            </dd>
                                        </div>
                                    </dl>
                                    <p class="text-helper mt-3">
                                        Estimate only — not collected here. Billable unit approval: {{ $billing['billing_unit_approval'] ?? 'pending' }}.
                                    </p>
                                    <div class="mt-4">
                                        <x-ui.button href="{{ route('billing.usage') }}" variant="secondary" size="sm">
                                            View usage history
                                        </x-ui.button>
                                    </div>
                                @endif
                            </x-forms.form-section>
                        </x-ui.card>
                    </section>

                    @endcan

                    <section aria-label="Orders and expenses">
                        <div class="mb-3">
                            <h2 class="text-lg font-semibold tracking-tight text-foreground">Orders and expenses</h2>
                            <p class="text-helper mt-1">Draft and proposed orders are not confirmed. Confirmed, fulfilment, payment, and completed-sale figures are shown separately below.</p>
                        </div>
                        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                            <x-ui.stat-card title="Draft orders" supporting-text="Created in selected period">
                                <x-slot:icon>
                                    <x-ui.icon name="clipboard-list" class="h-4 w-4" />
                                </x-slot:icon>
                                {{ number_format($orders['draft_created']) }}
                            </x-ui.stat-card>
                            <x-ui.stat-card title="Proposed orders" supporting-text="{{ $orders['proposed_label'] }} — not confirmed">
                                <x-slot:icon>
                                    <x-ui.icon name="clipboard-list" class="h-4 w-4" />
                                </x-slot:icon>
                                {{ number_format($orders['proposed_created']) }}
                            </x-ui.stat-card>
                            @if ($erpEnabled && auth()->user()->can('operations.manage'))
                                <x-ui.stat-card title="Recorded expenses" supporting-text="Active expenses in period">
                                    <x-slot:icon>
                                        <x-ui.icon name="wallet" class="h-4 w-4" />
                                    </x-slot:icon>
                                    @if ($expenses['empty'])
                                        <span class="text-muted text-base font-medium">No expenses in period</span>
                                    @else
                                        {{ MoneyFormatter::format($expenses['total_amount'], $expenses['currency']) }}
                                    @endif
                                </x-ui.stat-card>
                                <x-ui.stat-card title="Expense count" supporting-text="Active rows in period">
                                    {{ number_format($expenses['active_count']) }}
                                </x-ui.stat-card>
                            @endif
                        </div>
                        <p class="text-helper mt-3">{{ $orders['note'] }}</p>
                    </section>

                    @if ($lifecycle && $sales)
                        <section aria-label="Sales lifecycle">
                            <div class="mb-3">
                                <h2 class="text-lg font-semibold tracking-tight text-foreground">Sales lifecycle</h2>
                                <p class="text-helper mt-1">
                                    Order status, fulfilment, and payment are tracked separately. A completed sale is a confirmed order that is fully fulfilled.
                                </p>
                            </div>
                            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                                <x-ui.stat-card title="Pending chatbot proposals" supporting-text="{{ $lifecycle['pending_proposals']['empty'] ? 'None awaiting review' : $lifecycle['pending_proposals']['label'].' — current snapshot' }}">
                                    <x-slot:icon>
                                        <x-ui.icon name="clipboard-list" class="h-4 w-4" />
                                    </x-slot:icon>
                                    {{ number_format($lifecycle['pending_proposals']['count']) }}
                                </x-ui.stat-card>
                                <x-ui.stat-card title="Confirmed orders" supporting-text="{{ $lifecycle['confirmed_orders']['empty'] ? 'None confirmed in period' : 'Confirmed in selected period' }}">
                                    <x-slot:icon>
                                        <x-ui.icon name="check-circle" class="h-4 w-4" />
                                    </x-slot:icon>
                                    {{ number_format($lifecycle['confirmed_orders']['count']) }}
                                </x-ui.stat-card>
                                <x-ui.stat-card title="Completed sales" supporting-text="{{ $sales['empty'] ? 'None completed in period' : 'Confirmed and fully fulfilled' }}">
                                    <x-slot:icon>
                                        <x-ui.icon name="check-circle" class="h-4 w-4" />
                                    </x-slot:icon>
                                    {{ number_format($sales['completed_count']) }}
                                </x-ui.stat-card>
                                <x-ui.stat-card title="Pending payments" supporting-text="{{ $lifecycle['payments']['empty'] ? 'No unpaid or under-review confirmed orders' : 'Unpaid + under review — current snapshot' }}">
                                    <x-slot:icon>
                                        <x-ui.icon name="wallet" class="h-4 w-4" />
                                    </x-slot:icon>
                                    {{ number_format($lifecycle['payments']['pending_total']) }}
                                </x-ui.stat-card>
                            </div>

                            <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                                @if ($lifecycle['fulfilment']['empty'])
                                    <div class="sm:col-span-2 xl:col-span-4">
                                        <x-ui.card>
                                            <x-feedback.empty-state
                                                title="No confirmed orders to fulfil"
                                                description="Fulfilment progress appears once an order has been confirmed. Confirmation does not deduct stock."
                                            />
                                        </x-ui.card>
                                    </div>
                                @else
                                    <x-ui.stat-card title="Not fulfilled" supporting-text="Confirmed, nothing issued yet">
                                        {{ number_format($lifecycle['fulfilment']['not_fulfilled']) }}
                                    </x-ui.stat-card>
                                    <x-ui.stat-card title="Partially fulfilled" supporting-text="Some quantity issued">
                                        {{ number_format($lifecycle['fulfilment']['partial']) }}
                                    </x-ui.stat-card>
                                    <x-ui.stat-card title="Fully fulfilled" supporting-text="All confirmed orders, current snapshot">
                                        {{ number_format($lifecycle['fulfilment']['completed']) }}
                                    </x-ui.stat-card>
                                    <x-ui.stat-card title="Unpaid / under review" supporting-text="Payment status (separate from fulfilment)">
                                        {{ number_format($lifecycle['payments']['unpaid']) }} / {{ number_format($lifecycle['payments']['under_review']) }}
                                    </x-ui.stat-card>
                                @endif
                            </div>
                            <p class="text-helper mt-3">
                                {{ $lifecycle['fulfilment']['note'] }}
                                {{ $lifecycle['payments']['note'] }}
                                <a href="{{ route('sales') }}" class="font-medium text-primary-700 hover:underline">View sales</a>
                            </p>
                        </section>
                    @endif

                    <section aria-label="Unavailable metrics">
                        <div class="mb-3">
                            <h2 class="text-lg font-semibold tracking-tight text-foreground">Unavailable metrics</h2>
                            <p class="text-helper mt-1">These figures are not fabricated as zero — authoritative rules are missing.</p>
                        </div>
                        <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                            <x-ui.stat-card title="Profit" supporting-text="COGS rules not locked">
                                <span class="text-muted text-base font-medium">Unavailable</span>
                                <p class="text-helper mt-2 font-sans text-sm font-normal tracking-normal">{{ $profit['reason'] }}</p>
                            </x-ui.stat-card>
                            <x-ui.stat-card title="Low stock" supporting-text="No reorder threshold rule">
                                <span class="text-muted text-base font-medium">Unavailable</span>
                                <p class="text-helper mt-2 font-sans text-sm font-normal tracking-normal">{{ $lowStock['reason'] }}</p>
                            </x-ui.stat-card>
                        </div>
                    </section>
                @endif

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
                        @if ($erpEnabled)
                            <a href="{{ route('inventory.index') }}" class="workspace-shortcut">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                                    <x-ui.icon name="boxes" class="h-5 w-5" />
                                </span>
                                <span class="min-w-0">
                                    <span class="text-card-heading block">Inventory</span>
                                    <span class="text-helper mt-0.5 block">Review stock and movements</span>
                                </span>
                            </a>
                        @endif
                        <a href="{{ route('orders.index') }}" class="workspace-shortcut">
                            <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
                                <x-ui.icon name="clipboard-list" class="h-5 w-5" />
                            </span>
                            <span class="min-w-0">
                                <span class="text-card-heading block">Orders</span>
                                <span class="text-helper mt-0.5 block">Draft and review sales orders</span>
                            </span>
                        </a>
                        @if ($chatbotEnabled)
                            <a href="{{ route('conversations') }}" class="workspace-shortcut">
                                <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-ai-bg text-ai">
                                    <x-ui.icon name="message-square" class="h-5 w-5" />
                                </span>
                                <span class="min-w-0">
                                    <span class="text-card-heading block">Conversations</span>
                                    <span class="text-helper mt-0.5 block">Sales Proof chat surface</span>
                                </span>
                            </a>
                            @can('reports.view')
                                <a href="{{ route('chatbot.analytics') }}" class="workspace-shortcut">
                                    <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-ai-bg text-ai">
                                        <x-ui.icon name="bar-chart-3" class="h-5 w-5" />
                                    </span>
                                    <span class="min-w-0">
                                        <span class="text-card-heading block">Chatbot analytics</span>
                                        <span class="text-helper mt-0.5 block">Detailed AI operations metrics</span>
                                    </span>
                                </a>
                            @endcan
                        @endif
                    </div>
                </x-layout.section>
            </div>
        @endunless
    </x-layout.content-container>
</x-layout.app>

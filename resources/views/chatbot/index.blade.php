@php
    $status = $overview['chatbot_status'];
    $statusTone = match ($status) {
        'active' => 'success',
        'paused' => 'warning',
        default => 'neutral',
    };
    $billing = $overview['billing'];
    $health = $overview['health'] ?? [
        'setup_items' => [],
        'incomplete_setup' => false,
        'next_actions' => [],
        'recent_webhook_failures' => 0,
        'recent_ai_failures' => 0,
        'recent_ai_recoveries' => 0,
    ];
@endphp

<x-layout.app title="Chatbot">
    <x-layout.content-container>
        <x-layout.page-header
            title="Chatbot Control Center"
            description="Manage chatbot status, messaging platforms, and conversation attention for {{ $business->name }}."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Chatbot'],
            ]"
        />

        <div class="space-y-8">
            @if (session('success'))
                <x-feedback.alert tone="success">{{ session('success') }}</x-feedback.alert>
            @endif
            @if ($errors->any())
                <x-feedback.alert tone="danger">{{ $errors->first() }}</x-feedback.alert>
            @endif

            <section aria-label="Chatbot status" class="space-y-4">
                <div class="overflow-hidden rounded-xl border border-border bg-surface shadow-sm">
                    <div class="flex flex-col gap-4 border-b border-border bg-primary-50/60 px-5 py-5 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                        <div class="min-w-0 space-y-2">
                            <p class="text-helper font-semibold tracking-wider uppercase">Chatbot status</p>
                            <div class="flex flex-wrap items-center gap-3">
                                <h2 class="text-xl font-semibold tracking-tight text-foreground">
                                    {{ $overview['chatbot_status_label'] }}
                                </h2>
                                <x-ui.badge :tone="$statusTone">{{ $overview['chatbot_status_label'] }}</x-ui.badge>
                            </div>
                            <p class="text-helper">
                                @if ($status === 'not_configured')
                                    No chatbot configuration is saved for this business yet. Activate when you are ready to operate the staff-guided chatbot.
                                @elseif ($status === 'active')
                                    Chatbot is marked active for this business. Connected platforms are not treated as operational until inbound or outbound evidence exists.
                                @else
                                    Chatbot is paused. Existing conversation history is preserved.
                                @endif
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @if ($status !== 'active')
                                <form method="post" action="{{ route('chatbot.activate') }}">
                                    @csrf
                                    <x-ui.button type="submit">
                                        <x-ui.icon name="check-circle" class="h-4 w-4" />
                                        {{ $status === 'not_configured' ? 'Activate chatbot' : 'Resume chatbot' }}
                                    </x-ui.button>
                                </form>
                            @endif
                            @if ($status === 'active')
                                <form method="post" action="{{ route('chatbot.pause') }}">
                                    @csrf
                                    <x-ui.button type="submit" variant="secondary">
                                        Pause chatbot
                                    </x-ui.button>
                                </form>
                            @endif
                            <x-ui.button variant="secondary" href="{{ route('chatbot.knowledge.edit') }}">
                                <x-ui.icon name="settings" class="h-4 w-4" />
                                Business knowledge
                            </x-ui.button>
                            <x-ui.button variant="secondary" href="{{ route('chatbot.faqs.index') }}">
                                <x-ui.icon name="message-square" class="h-4 w-4" />
                                FAQ learning
                            </x-ui.button>
                            <x-ui.button variant="secondary" href="{{ route('chatbot.analytics') }}">
                                <x-ui.icon name="bar-chart-3" class="h-4 w-4" />
                                Operations analytics
                            </x-ui.button>
                            <x-ui.button variant="secondary" href="{{ route('conversations') }}">
                                <x-ui.icon name="message-square" class="h-4 w-4" />
                                Open conversations
                            </x-ui.button>
                        </div>
                    </div>
                </div>
            </section>

            <section aria-label="Conversation summary">
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <a href="{{ route('conversations') }}" class="block">
                        <x-ui.stat-card title="Conversations" supporting-text="Open inbox">
                            <x-slot:icon>
                                <x-ui.icon name="message-square" class="h-4 w-4" />
                            </x-slot:icon>
                            {{ number_format($overview['conversation_total']) }}
                        </x-ui.stat-card>
                    </a>
                    <a href="{{ route('conversations', ['needs_human' => '1']) }}" class="block">
                        <x-ui.stat-card title="Needs human" supporting-text="Attention required">
                            <x-slot:icon>
                                <x-ui.icon name="alert-circle" class="h-4 w-4" />
                            </x-slot:icon>
                            {{ number_format($overview['conversations_needing_human']) }}
                        </x-ui.stat-card>
                    </a>
                    <a href="{{ route('conversations', ['status' => 'assigned']) }}" class="block">
                        <x-ui.stat-card title="Assigned" supporting-text="Claimed conversations">
                            {{ number_format($overview['conversations_assigned'] ?? 0) }}
                        </x-ui.stat-card>
                    </a>
                    <a href="{{ route('conversations', ['status' => 'resolved']) }}" class="block">
                        <x-ui.stat-card title="Resolved" supporting-text="Closed conversations">
                            {{ number_format($overview['conversations_resolved'] ?? 0) }}
                        </x-ui.stat-card>
                    </a>
                </div>
            </section>

            <section aria-label="Setup and reliability" class="space-y-4">
                <div>
                    <h2 class="text-lg font-semibold tracking-tight text-foreground">Setup and reliability</h2>
                    <p class="text-helper mt-1">
                        Incomplete setup and recent operational signals for the last 7 days. Connection records alone are not treated as healthy.
                    </p>
                </div>

                <div class="grid gap-4 lg:grid-cols-2">
                    <x-ui.card>
                        <x-forms.form-section
                            title="Setup checklist"
                            description="{{ !empty($health['incomplete_setup']) ? 'Some setup steps are still incomplete.' : 'Core chatbot setup items are complete.' }}"
                        >
                            <ul class="space-y-3">
                                @foreach ($health['setup_items'] as $item)
                                    <li class="flex items-start gap-3">
                                        <x-ui.badge :tone="$item['done'] ? 'success' : 'warning'">
                                            {{ $item['done'] ? 'Done' : 'Todo' }}
                                        </x-ui.badge>
                                        <div class="min-w-0">
                                            <p class="font-medium text-foreground">{{ $item['label'] }}</p>
                                            @if (! $item['done'] && ! empty($item['next_action']))
                                                <p class="text-helper mt-0.5">{{ $item['next_action'] }}</p>
                                            @endif
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </x-forms.form-section>
                    </x-ui.card>

                    <x-ui.card>
                        <x-forms.form-section
                            title="Recent signals (7 days)"
                            description="Durable evidence only. Customer message bodies and prompts are never shown."
                        >
                            <dl class="grid gap-4 sm:grid-cols-3">
                                <div>
                                    <dt class="text-helper">Webhook failures</dt>
                                    <dd class="font-medium text-foreground">{{ number_format($health['recent_webhook_failures']) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-helper">AI failures</dt>
                                    <dd class="font-medium text-foreground">{{ number_format($health['recent_ai_failures']) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-helper">AI recoveries</dt>
                                    <dd class="font-medium text-foreground">{{ number_format($health['recent_ai_recoveries']) }}</dd>
                                </div>
                            </dl>
                            @if (count($health['next_actions'] ?? []) > 0)
                                <div class="mt-4 space-y-2">
                                    <p class="text-label">Next actions</p>
                                    <ul class="list-disc space-y-1 pl-5 text-sm text-foreground">
                                        @foreach (array_slice($health['next_actions'], 0, 5) as $action)
                                            <li>{{ $action }}</li>
                                        @endforeach
                                    </ul>
                                </div>
                            @else
                                <p class="text-helper mt-4">No outstanding setup or reliability actions from current evidence.</p>
                            @endif
                            <div class="mt-4">
                                <x-ui.button href="{{ route('chatbot.analytics') }}" variant="secondary" size="sm">
                                    Open operations analytics
                                </x-ui.button>
                            </div>
                        </x-forms.form-section>
                    </x-ui.card>
                </div>
            </section>

            <section aria-label="Connected platforms" class="space-y-4">
                <div>
                    <h2 class="text-lg font-semibold tracking-tight text-foreground">Messaging platforms</h2>
                    <p class="text-helper mt-1">
                        Official integrations for WhatsApp, Messenger, and Instagram. Connected ≠ operational. Provider accepted ≠ delivered.
                    </p>
                </div>

                <div class="space-y-4">
                    @foreach ($overview['platforms'] as $platform)
                        @php
                            $platformTone = match (true) {
                                ! empty($platform['has_operational_connection']) => 'success',
                                ($platform['display_status'] ?? '') === 'Action required' => 'danger',
                                ! empty($platform['has_successful_connection']) => 'warning',
                                default => 'neutral',
                            };
                        @endphp
                        <x-ui.card>
                            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                                <div class="min-w-0 space-y-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <h3 class="text-base font-semibold text-foreground">{{ $platform['label'] }}</h3>
                                        <x-ui.badge :tone="$platformTone">{{ $platform['display_status'] }}</x-ui.badge>
                                    </div>
                                    <p class="text-helper">{{ $platform['setup_note'] }}</p>
                                </div>
                                <div class="shrink-0">
                                    <x-ui.button
                                        variant="secondary"
                                        size="sm"
                                        href="{{ route('chatbot.platforms.setup', $platform['id']) }}"
                                    >
                                        Setup
                                    </x-ui.button>
                                </div>
                            </div>

                            @if (count($platform['connections']) === 0)
                                <div class="mt-4 border-t border-border pt-4">
                                    <x-feedback.empty-state
                                        title="No accounts connected"
                                        description="No persisted platform connection exists for this provider."
                                    />
                                </div>
                            @else
                                <div class="mt-4 overflow-x-auto border-t border-border pt-4">
                                    <x-tables.table>
                                        <x-tables.table-header>
                                            <x-tables.table-row>
                                                <x-tables.table-cell header>Account</x-tables.table-cell>
                                                <x-tables.table-cell header>Health</x-tables.table-cell>
                                                <x-tables.table-cell header>Activity evidence</x-tables.table-cell>
                                                <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                                            </x-tables.table-row>
                                        </x-tables.table-header>
                                        <tbody>
                                            @foreach ($platform['connections'] as $connection)
                                                @php
                                                    $opState = $connection['operational_state'] ?? 'not_connected';
                                                    $opTone = match ($opState) {
                                                        'operational' => 'success',
                                                        'action_required' => 'danger',
                                                        'connected_unverified', 'connected_not_operational' => 'warning',
                                                        default => 'neutral',
                                                    };
                                                @endphp
                                                <x-tables.table-row>
                                                    <x-tables.table-cell>
                                                        <div class="space-y-0.5">
                                                            <p class="font-medium text-foreground">
                                                                {{ $connection['display_name'] ?: 'Unnamed account' }}
                                                            </p>
                                                            <p class="text-helper">
                                                                {{ $connection['external_account_id'] ?: 'No external account id' }}
                                                            </p>
                                                        </div>
                                                    </x-tables.table-cell>
                                                    <x-tables.table-cell>
                                                        <div class="space-y-1">
                                                            <x-ui.badge :tone="$opTone">
                                                                {{ $connection['operational_state_label'] ?? $connection['status_label'] }}
                                                            </x-ui.badge>
                                                            <p class="text-helper">
                                                                Connection {{ $connection['status_label'] }}
                                                                · Webhook {{ !empty($connection['webhook_ready']) ? 'ready' : 'not ready' }}
                                                                · Outbound {{ !empty($connection['outbound_ready']) ? 'enabled' : 'stopped' }}
                                                            </p>
                                                            @if (!empty($connection['action_required']))
                                                                <p class="text-sm text-danger">
                                                                    Action required — review credentials, webhook, or outbound failures.
                                                                </p>
                                                            @endif
                                                        </div>
                                                    </x-tables.table-cell>
                                                    <x-tables.table-cell>
                                                        <div class="space-y-1 text-sm text-muted">
                                                            <p>
                                                                Last inbound:
                                                                @if (!empty($connection['last_successful_inbound_at']))
                                                                    {{ \Illuminate\Support\Carbon::parse($connection['last_successful_inbound_at'])->timezone($business->timezone)->format('Y-m-d H:i T') }}
                                                                @else
                                                                    Unavailable
                                                                @endif
                                                            </p>
                                                            <p>
                                                                Last provider accepted:
                                                                @if (!empty($connection['last_provider_accepted_at']))
                                                                    {{ \Illuminate\Support\Carbon::parse($connection['last_provider_accepted_at'])->timezone($business->timezone)->format('Y-m-d H:i T') }}
                                                                @else
                                                                    Unavailable
                                                                @endif
                                                            </p>
                                                            <p>
                                                                Last delivered:
                                                                @if (!empty($connection['last_delivered_at']))
                                                                    {{ \Illuminate\Support\Carbon::parse($connection['last_delivered_at'])->timezone($business->timezone)->format('Y-m-d H:i T') }}
                                                                @else
                                                                    Unavailable
                                                                @endif
                                                            </p>
                                                            <p class="text-helper">
                                                                Failures (7d): webhook {{ (int) ($connection['recent_webhook_failures'] ?? 0) }}
                                                                · outbound {{ (int) ($connection['recent_outbound_failures'] ?? 0) }}
                                                            </p>
                                                        </div>
                                                    </x-tables.table-cell>
                                                    <x-tables.table-cell class="text-right">
                                                        @if ($connection['status'] !== 'disconnected')
                                                            <form
                                                                method="post"
                                                                action="{{ route('chatbot.connections.disconnect', $connection['id']) }}"
                                                                class="inline"
                                                            >
                                                                @csrf
                                                                <x-ui.button type="submit" variant="ghost" size="sm">
                                                                    Disconnect
                                                                </x-ui.button>
                                                            </form>
                                                        @else
                                                            <span class="text-helper">Disconnected</span>
                                                        @endif
                                                    </x-tables.table-cell>
                                                </x-tables.table-row>
                                            @endforeach
                                        </tbody>
                                    </x-tables.table>
                                </div>
                            @endif
                        </x-ui.card>
                    @endforeach
                </div>
            </section>

            <section aria-label="AI usage billing">
                <x-ui.card>
                    <x-forms.form-section
                        title="AI usage billing"
                        description="{{ $billing['estimate_label'] ?? 'Hybrid monthly allowance plus estimated extra-usage charges.' }} Shared AI provider credentials stay server-side and are never shown here."
                    >
                        @if (! ($billing['configured'] ?? false))
                            <x-feedback.empty-state
                                title="No billing plan assigned"
                                description="{{ $billing['message'] ?? 'Ask FeederDigital to assign a billing plan for this business.' }}"
                            />
                        @else
                            @php($summary = $billing['summary'])
                            @php($plan = $billing['plan'])
                            <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                                <div>
                                    <dt class="text-helper">Plan</dt>
                                    <dd class="font-medium text-foreground">{{ $plan['name'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Period</dt>
                                    <dd class="font-medium text-foreground">{{ $billing['period']['period_key'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Allowance remaining</dt>
                                    <dd class="font-medium text-foreground">
                                        {{ number_format($summary['remaining_allowance']) }} / {{ number_format($summary['included_allowance']) }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Usage consumed</dt>
                                    <dd class="font-medium text-foreground">{{ number_format($summary['total_eligible_units']) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Extra usage</dt>
                                    <dd class="font-medium text-foreground">{{ number_format($summary['extra_billable_units']) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Estimated extra charges</dt>
                                    <dd class="font-medium text-foreground">
                                        {{ $summary['estimated_extra_charges'] }} {{ $summary['currency'] }}
                                    </dd>
                                </div>
                            </dl>
                            <div class="mt-4">
                                <x-ui.button href="{{ route('billing.usage') }}" variant="secondary" size="sm">
                                    View usage history
                                </x-ui.button>
                            </div>
                        @endif
                    </x-forms.form-section>
                </x-ui.card>
            </section>
        </div>
    </x-layout.content-container>
</x-layout.app>

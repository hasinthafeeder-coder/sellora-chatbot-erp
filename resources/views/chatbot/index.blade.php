@php
    $status = $overview['chatbot_status'];
    $statusTone = match ($status) {
        'active' => 'success',
        'paused' => 'warning',
        default => 'neutral',
    };
    $billing = $overview['billing'];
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
                                    Chatbot is marked active for this business. Channel OAuth and automated outbound messaging remain separate from this status.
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

            <section aria-label="Connected platforms" class="space-y-4">
                <div>
                    <h2 class="text-lg font-semibold tracking-tight text-foreground">Messaging platforms</h2>
                    <p class="text-helper mt-1">
                        Official integrations for WhatsApp, Messenger, and Instagram. Unconnected providers are never shown as connected.
                    </p>
                </div>

                <div class="space-y-4">
                    @foreach ($overview['platforms'] as $platform)
                        <x-ui.card>
                            <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                                <div class="min-w-0 space-y-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <h3 class="text-base font-semibold text-foreground">{{ $platform['label'] }}</h3>
                                        @if ($platform['has_successful_connection'])
                                            <x-ui.badge tone="success">Connected</x-ui.badge>
                                        @else
                                            <x-ui.badge tone="neutral">{{ $platform['display_status'] }}</x-ui.badge>
                                        @endif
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
                                                <x-tables.table-cell header>Status</x-tables.table-cell>
                                                <x-tables.table-cell header>Last successful check</x-tables.table-cell>
                                                <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                                            </x-tables.table-row>
                                        </x-tables.table-header>
                                        <tbody>
                                            @foreach ($platform['connections'] as $connection)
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
                                                            @if ($connection['is_successfully_connected'])
                                                                <x-ui.badge tone="success">{{ $connection['status_label'] }}</x-ui.badge>
                                                            @else
                                                                <x-ui.badge tone="neutral">{{ $connection['status_label'] }}</x-ui.badge>
                                                            @endif
                                                            <p class="text-helper">
                                                                Webhook {{ !empty($connection['webhook_ready']) ? 'ready' : 'not ready' }}
                                                                · Outbound {{ !empty($connection['outbound_ready']) ? 'enabled' : 'stopped' }}
                                                            </p>
                                                            @if (!empty($connection['action_required']))
                                                                <p class="text-sm text-danger">Action required: credential expired or needs refresh.</p>
                                                            @endif
                                                        </div>
                                                    </x-tables.table-cell>
                                                    <x-tables.table-cell>
                                                        <span class="text-muted">
                                                            @if ($connection['last_checked_at'])
                                                                {{ \Illuminate\Support\Carbon::parse($connection['last_checked_at'])->timezone($business->timezone)->format('Y-m-d H:i T') }}
                                                            @else
                                                                —
                                                            @endif
                                                        </span>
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

            <section aria-label="Subscription and credits">
                <x-ui.card>
                    <x-forms.form-section
                        title="Subscription & AI credits"
                        description="Usage-based billing is planned for a later phase. Shared AI provider credentials stay server-side and are never shown here."
                    >
                        @if ($billing['available'])
                            {{-- Reserved for real package/credit records when billing tables exist. --}}
                        @else
                            <x-feedback.empty-state
                                title="Not available yet"
                                description="{{ $billing['message'] }}"
                            />
                        @endif
                    </x-forms.form-section>
                </x-ui.card>
            </section>
        </div>
    </x-layout.content-container>
</x-layout.app>

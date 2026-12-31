@php
    $statusFilter = $filters['status'] ?? 'all';
    $channelFilter = $filters['channel'] ?? 'all';
    $needsHumanFilter = $filters['needs_human'] ?? null;
    $isSearch = filled($filters['q'] ?? null);
@endphp

<x-layout.app title="Conversations">
    <x-layout.content-container>
        <x-layout.page-header
            title="Conversation inbox"
            description="Tenant-scoped conversations for {{ $business->name }}. Internal staff chat is distinct from external platform channels."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Conversations'],
            ]"
        >
            @if ($chatbotEnabled ?? true)
                <x-slot:primaryAction>
                    <x-ui.button variant="secondary" href="{{ route('conversations.proof') }}">
                        Open AI test chat
                    </x-ui.button>
                </x-slot:primaryAction>
            @endif
        </x-layout.page-header>

        <div class="mb-6 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            <a href="{{ route('conversations') }}" class="block">
                <x-ui.stat-card title="Total" supporting-text="All conversations">
                    {{ number_format($counts['total']) }}
                </x-ui.stat-card>
            </a>
            <a href="{{ route('conversations', ['needs_human' => '1']) }}" class="block">
                <x-ui.stat-card title="Needs attention" supporting-text="Handover, or missed while the bot was paused">
                    {{ number_format($counts['needs_human']) }}
                </x-ui.stat-card>
            </a>
            <a href="{{ route('conversations', ['status' => 'assigned']) }}" class="block">
                <x-ui.stat-card title="Assigned" supporting-text="Claimed by an agent">
                    {{ number_format($counts['assigned']) }}
                </x-ui.stat-card>
            </a>
            <a href="{{ route('conversations', ['status' => 'resolved']) }}" class="block">
                <x-ui.stat-card title="Resolved" supporting-text="Closed conversations">
                    {{ number_format($counts['resolved']) }}
                </x-ui.stat-card>
            </a>
        </div>

        <x-layout.list-toolbar>
            <form method="get" action="{{ route('conversations') }}" class="flex min-w-0 flex-1 flex-col gap-3 lg:flex-row lg:items-end">
                <div class="min-w-0 flex-1 sm:max-w-md">
                    <label for="conversation-search" class="sr-only">Search conversations</label>
                    <x-forms.search-input
                        id="conversation-search"
                        name="q"
                        value="{{ $filters['q'] ?? '' }}"
                        placeholder="Search name, phone, or external id"
                    />
                </div>
                <x-forms.form-field label="Status" htmlFor="status" class="sm:w-44">
                    <x-forms.select id="status" name="status">
                        <option value="all" @selected($statusFilter === 'all' || $statusFilter === null || $statusFilter === '')>All statuses</option>
                        @foreach ($statuses as $status)
                            <option value="{{ $status->value }}" @selected($statusFilter === $status->value)>{{ $status->label() }}</option>
                        @endforeach
                    </x-forms.select>
                </x-forms.form-field>
                <x-forms.form-field label="Channel" htmlFor="channel" class="sm:w-40">
                    <x-forms.select id="channel" name="channel">
                        <option value="all" @selected($channelFilter === 'all' || blank($channelFilter))>All channels</option>
                        <option value="web" @selected($channelFilter === 'web')>Internal web</option>
                        <option value="whatsapp_business" @selected($channelFilter === 'whatsapp_business')>WhatsApp</option>
                        <option value="facebook_messenger" @selected($channelFilter === 'facebook_messenger')>Messenger</option>
                        <option value="instagram" @selected($channelFilter === 'instagram')>Instagram</option>
                    </x-forms.select>
                </x-forms.form-field>
                <x-forms.form-field label="Attention" htmlFor="needs_human" class="sm:w-44">
                    <x-forms.select id="needs_human" name="needs_human">
                        <option value="" @selected($needsHumanFilter === null || $needsHumanFilter === '')>Any</option>
                        <option value="1" @selected((string) $needsHumanFilter === '1')>Needs attention</option>
                        <option value="0" @selected((string) $needsHumanFilter === '0')>No attention flag</option>
                    </x-forms.select>
                </x-forms.form-field>
                <x-ui.button type="submit" variant="secondary" size="sm">Filter</x-ui.button>
            </form>
            @if ($isSearch || ($statusFilter && $statusFilter !== 'all') || ($channelFilter && $channelFilter !== 'all') || $needsHumanFilter !== null && $needsHumanFilter !== '')
                <x-ui.button variant="ghost" size="sm" href="{{ route('conversations') }}">Clear</x-ui.button>
            @endif
        </x-layout.list-toolbar>

        <x-tables.data-table
            :empty="$conversations->total() === 0"
            :empty-title="$isSearch ? 'No conversations found' : 'No conversations yet'"
            :empty-description="$isSearch ? 'No conversations match this search or filter.' : 'Start an internal AI test chat, or wait for customer conversations once channels are connected.'"
        >
            @if (! $isSearch && ($chatbotEnabled ?? true))
                <x-slot:emptyAction>
                    <x-ui.button href="{{ route('conversations.proof') }}">Open AI test chat</x-ui.button>
                </x-slot:emptyAction>
            @endif

            <x-tables.table>
                <x-tables.table-header>
                    <x-tables.table-row>
                        <x-tables.table-cell header>Customer</x-tables.table-cell>
                        <x-tables.table-cell header>Channel</x-tables.table-cell>
                        <x-tables.table-cell header>Status</x-tables.table-cell>
                        <x-tables.table-cell header>Assignee</x-tables.table-cell>
                        <x-tables.table-cell header>Last message</x-tables.table-cell>
                        <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                    </x-tables.table-row>
                </x-tables.table-header>
                <tbody>
                    @foreach ($conversations as $conversation)
                        @php
                            $status = $conversation->status;
                            $tone = match ($status?->value) {
                                'needs_human' => 'warning',
                                'assigned' => 'info',
                                'resolved' => 'neutral',
                                default => 'success',
                            };
                        @endphp
                        <x-tables.table-row>
                            <x-tables.table-cell>
                                <a href="{{ route('conversations.show', $conversation) }}" class="font-medium text-foreground hover:text-primary-700">
                                    {{ $conversation->customer_name ?: 'Unnamed customer' }}
                                </a>
                                <p class="text-helper">
                                    {{ $conversation->customer_phone ?: ($conversation->external_id ? 'Ext: '.$conversation->external_id : 'Conversation #'.$conversation->id) }}
                                </p>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                @if ($conversation->isInternalStaffChannel())
                                    <x-ui.badge tone="neutral">Internal web chat</x-ui.badge>
                                @else
                                    <span>{{ $conversation->channel }}</span>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <x-ui.badge :tone="$tone">{{ $status?->label() ?? $conversation->getRawOriginal('status') }}</x-ui.badge>
                                @if ($conversation->needs_human)
                                    <span class="text-helper ml-1">Attention</span>
                                @endif
                                @if ($conversation->missed_while_paused_at)
                                    <x-ui.badge tone="warning">Missed while paused</x-ui.badge>
                                @endif
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="text-muted">{{ $conversation->assignedTo?->name ?: '—' }}</span>
                            </x-tables.table-cell>
                            <x-tables.table-cell>
                                <span class="text-muted">
                                    {{ $conversation->last_message_at?->timezone($business->timezone)->format('Y-m-d H:i') ?: '—' }}
                                </span>
                            </x-tables.table-cell>
                            <x-tables.table-cell class="text-right">
                                <x-tables.table-actions>
                                    <x-ui.button variant="ghost" size="sm" href="{{ route('conversations.show', $conversation) }}">
                                        Open
                                    </x-ui.button>
                                </x-tables.table-actions>
                            </x-tables.table-cell>
                        </x-tables.table-row>
                    @endforeach
                </tbody>
            </x-tables.table>

            <x-slot:footer>
                {{ $conversations->links() }}
            </x-slot:footer>
        </x-tables.data-table>
    </x-layout.content-container>
</x-layout.app>

@php
    $range = $dashboard['range'];
    $period = $dashboard['period'];
    $current = $dashboard['current'];
    $billing = $dashboard['billing'];
    $chatbotStatus = $dashboard['chatbot']['status'];
    $statusTone = match ($chatbotStatus) {
        'active' => 'success',
        'paused' => 'warning',
        default => 'neutral',
    };
@endphp

<x-layout.app title="Chatbot analytics">
    <x-layout.content-container>
        <x-layout.page-header
            title="Chatbot operations analytics"
            description="Operational metrics for {{ $business->name }}. Period events use {{ $business->timezone }}; current-state cards describe the present moment."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Chatbot', 'href' => route('chatbot.index')],
                ['label' => 'Analytics'],
            ]"
        >
            <x-slot:secondaryActions>
                <x-ui.button variant="secondary" href="{{ route('chatbot.index') }}">
                    Control Center
                </x-ui.button>
                <x-ui.button variant="secondary" href="{{ route('conversations') }}">
                    Conversations
                </x-ui.button>
            </x-slot:secondaryActions>
        </x-layout.page-header>

        <div class="space-y-8">
            <x-ui.card>
                <x-analytics.date-filter
                    :action="route('chatbot.analytics')"
                    :filters="$filters"
                    :range="$range"
                />
            </x-ui.card>

            <section aria-label="Chatbot status snapshot">
                <div class="overflow-hidden rounded-xl border border-border bg-surface shadow-sm">
                    <div class="flex flex-col gap-3 border-b border-border bg-primary-50/60 px-5 py-4 sm:flex-row sm:items-center sm:justify-between sm:px-6">
                        <div class="space-y-1">
                            <p class="text-helper font-semibold tracking-wider uppercase">Chatbot status</p>
                            <div class="flex flex-wrap items-center gap-2">
                                <h2 class="text-lg font-semibold text-foreground">{{ $dashboard['chatbot']['status_label'] }}</h2>
                                <x-ui.badge :tone="$statusTone">{{ $dashboard['chatbot']['status_label'] }}</x-ui.badge>
                            </div>
                        </div>
                        <p class="text-helper">Current-state configuration — independent of the selected analytics period.</p>
                    </div>
                </div>
            </section>

            <section aria-label="Current conversation state">
                <div class="mb-3">
                    <h2 class="text-lg font-semibold tracking-tight text-foreground">Current state</h2>
                    <p class="text-helper mt-1">Snapshot right now — not limited to conversations created in the selected period.</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <x-ui.stat-card title="Awaiting human" supporting-text="Handover, or missed while the bot was paused">
                        {{ number_format($current['awaiting_human']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Active conversations" supporting-text="Not resolved">
                        {{ number_format($current['active_conversations']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="AI handling" supporting-text="Current status">
                        {{ number_format($current['ai_handling']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Resolved" supporting-text="Current status">
                        {{ number_format($current['resolved_conversations']) }}
                    </x-ui.stat-card>
                </div>
            </section>

            <section aria-label="Period conversation metrics">
                <div class="mb-3">
                    <h2 class="text-lg font-semibold tracking-tight text-foreground">Conversation activity in period</h2>
                    <p class="text-helper mt-1">Events that occurred during {{ $range['from_date'] }} → {{ $range['to_date'] }}.</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    <x-ui.stat-card title="Conversations created" supporting-text="Period event">
                        {{ number_format($period['conversations_created']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Human handovers" supporting-text="handover_requested events">
                        {{ number_format($period['human_handovers']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Successful AI replies" supporting-text="Persisted assistant success">
                        {{ number_format($period['successful_ai_replies']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="AI-handled conversations" supporting-text="Distinct conversations with a successful reply">
                        {{ number_format($period['ai_handled_conversations']) }}
                    </x-ui.stat-card>
                </div>
            </section>

            <section aria-label="Message and AI activity">
                <div class="mb-3">
                    <h2 class="text-lg font-semibold tracking-tight text-foreground">Message and AI activity</h2>
                    <p class="text-helper mt-1">Persisted message metadata only. Delivery-status webhooks and internal notes are excluded from reply counts.</p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    <x-ui.stat-card title="Customer inbound" supporting-text="role=customer, visibility=customer">
                        {{ number_format($period['customer_inbound_messages']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Human agent replies" supporting-text="role=human, visibility=customer">
                        {{ number_format($period['human_agent_replies']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Unsupported inbound" supporting-text="Recorded pending media/types">
                        {{ number_format($period['unsupported_inbound']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="AI processing failures" supporting-text="Customer messages with ai_error">
                        {{ number_format($period['ai_processing_failures']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Webhook failures" supporting-text="platform_webhook_events status=failed">
                        {{ number_format($period['webhook_processing_failures']) }}
                    </x-ui.stat-card>
                </div>
            </section>

            @php
                $ai = $dashboard['ai_reliability'];
                $tokens = $ai['provider_token_usage'];
                $recovery = $ai['recovery'];
            @endphp
            <section aria-label="AI gateway reliability">
                <div class="mb-3">
                    <h2 class="text-lg font-semibold tracking-tight text-foreground">AI gateway reliability</h2>
                    <p class="text-helper mt-1">
                        Finalized AI gateway requests in {{ $range['from_date'] }} → {{ $range['to_date'] }}.
                        Separate from billable successful_ai_reply units and from WhatsApp outbound delivery.
                    </p>
                </div>
                <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <x-ui.stat-card title="AI request attempts" supporting-text="ai_request_events rows">
                        {{ number_format($ai['attempts']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Successful AI requests" supporting-text="Gateway outcome = success">
                        {{ number_format($ai['successful_requests']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Failed AI requests" supporting-text="Gateway outcome != success">
                        {{ number_format($ai['failed_requests']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Success rate" supporting-text="successful / attempts">
                        @if ($ai['success_rate_percent'] === null)
                            <span class="text-muted">n/a</span>
                        @else
                            {{ number_format($ai['success_rate_percent'], 2) }}%
                        @endif
                    </x-ui.stat-card>
                </div>

                <div class="mt-4 grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                    <x-ui.stat-card title="Timeouts" supporting-text="outcome = timeout">
                        {{ number_format($ai['timeout_count']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Rate limited" supporting-text="outcome = rate_limited">
                        {{ number_format($ai['rate_limited_count']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Retry extra attempts" supporting-text="sum of max(attempt_count - 1, 0)">
                        {{ number_format($ai['retry_extra_attempts']) }}
                    </x-ui.stat-card>
                    <x-ui.stat-card title="Requests with retries" supporting-text="attempt_count > 1">
                        {{ number_format($ai['requests_with_retries']) }}
                    </x-ui.stat-card>
                </div>

                <div class="mt-4 grid gap-4 lg:grid-cols-2">
                    <x-ui.card>
                        <x-forms.form-section
                            title="Failures by category"
                            description="Normalized AiRequestOutcome values. Outbound WhatsApp delivery failures are not included."
                        >
                            @if ($ai['attempts'] === 0)
                                <x-feedback.empty-state
                                    title="No AI requests in this period"
                                    description="Failure categories appear once gateway telemetry rows exist for the selected range."
                                />
                            @else
                                <dl class="grid gap-3 sm:grid-cols-2">
                                    @foreach ($ai['failures_by_category'] as $category => $count)
                                        <div class="flex items-center justify-between gap-3 border-b border-border pb-2">
                                            <dt class="text-helper">{{ str_replace('_', ' ', $category) }}</dt>
                                            <dd class="font-medium text-foreground">{{ number_format($count) }}</dd>
                                        </div>
                                    @endforeach
                                </dl>
                            @endif
                        </x-forms.form-section>
                    </x-ui.card>

                    <x-ui.card>
                        <x-forms.form-section
                            title="Provider token usage"
                            description="{{ $tokens['billing_note'] }}"
                        >
                            <dl class="grid gap-3 sm:grid-cols-2">
                                <div>
                                    <dt class="text-helper">Requests with provider-reported usage</dt>
                                    <dd class="font-medium text-foreground">{{ number_format($tokens['requests_with_provider_reported_usage']) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Requests with unavailable usage</dt>
                                    <dd class="font-medium text-foreground">{{ number_format($tokens['requests_with_unavailable_usage']) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Input tokens (provider-reported)</dt>
                                    <dd class="font-medium text-foreground">
                                        {{ $tokens['input_tokens'] === null ? 'Unavailable' : number_format($tokens['input_tokens']) }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Output tokens (provider-reported)</dt>
                                    <dd class="font-medium text-foreground">
                                        {{ $tokens['output_tokens'] === null ? 'Unavailable' : number_format($tokens['output_tokens']) }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Total tokens (provider-reported)</dt>
                                    <dd class="font-medium text-foreground">
                                        {{ $tokens['total_tokens'] === null ? 'Unavailable' : number_format($tokens['total_tokens']) }}
                                    </dd>
                                </div>
                            </dl>
                        </x-forms.form-section>
                    </x-ui.card>
                </div>

                <div class="mt-4">
                    <x-ui.card>
                        <x-forms.form-section
                            title="WhatsApp AI recovery outcomes"
                            description="{{ $recovery['note'] }}"
                        >
                            <div class="grid gap-4 sm:grid-cols-3">
                                <x-ui.stat-card title="Recovered turns" supporting-text="metadata.ai_recovered">
                                    {{ number_format($recovery['recovered_turns']) }}
                                </x-ui.stat-card>
                                <x-ui.stat-card title="Recovery attempt increments" supporting-text="Σ ai_recovery_attempts">
                                    {{ number_format($recovery['recovery_attempt_increments']) }}
                                </x-ui.stat-card>
                                <x-ui.stat-card title="Still failed (ai_error)" supporting-text="Current ai_error on inbound">
                                    {{ number_format($recovery['still_failed_ai_error']) }}
                                </x-ui.stat-card>
                            </div>
                        </x-forms.form-section>
                    </x-ui.card>
                </div>
            </section>

            <section aria-label="Platform connection health" class="space-y-4">
                <div>
                    <h2 class="text-lg font-semibold tracking-tight text-foreground">Platform connection health</h2>
                    <p class="text-helper mt-1">
                        Credentials alone are never healthy. Connected means OAuth binding succeeded. Operational requires inbound or provider-accepted outbound evidence. Provider accepted ≠ delivered.
                    </p>
                </div>

                <div class="space-y-4">
                    @forelse ($dashboard['platforms'] as $platform)
                        @php
                            $platformTone = match (true) {
                                ! empty($platform['has_operational_connection']) => 'success',
                                ($platform['display_status'] ?? '') === 'Action required' => 'danger',
                                ! empty($platform['has_successful_connection']) => 'warning',
                                default => 'neutral',
                            };
                        @endphp
                        <x-ui.card>
                            <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                                <div class="space-y-2">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <h3 class="text-base font-semibold text-foreground">{{ $platform['label'] }}</h3>
                                        <x-ui.badge :tone="$platformTone">{{ $platform['display_status'] }}</x-ui.badge>
                                    </div>
                                    <p class="text-helper">{{ $platform['setup_note'] }}</p>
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
                                                <x-tables.table-cell header>Operational health</x-tables.table-cell>
                                                <x-tables.table-cell header>Evidence</x-tables.table-cell>
                                                <x-tables.table-cell header>Outbound</x-tables.table-cell>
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
                                                        <p class="font-medium text-foreground">
                                                            {{ $connection['display_name'] ?: 'Unnamed account' }}
                                                        </p>
                                                        <p class="text-helper">{{ $connection['external_account_id'] ?: 'No external account id' }}</p>
                                                    </x-tables.table-cell>
                                                    <x-tables.table-cell>
                                                        <x-ui.badge :tone="$opTone">
                                                            {{ $connection['operational_state_label'] ?? $connection['status_label'] }}
                                                        </x-ui.badge>
                                                        <p class="text-helper mt-1">
                                                            Connection {{ $connection['status_label'] }}
                                                            · Webhook {{ !empty($connection['webhook_ready']) ? 'ready' : 'not ready' }}
                                                        </p>
                                                    </x-tables.table-cell>
                                                    <x-tables.table-cell>
                                                        <div class="space-y-1 text-sm text-muted">
                                                            <p>
                                                                Inbound:
                                                                {{ !empty($connection['last_successful_inbound_at'])
                                                                    ? \Illuminate\Support\Carbon::parse($connection['last_successful_inbound_at'])->timezone($business->timezone)->format('Y-m-d H:i T')
                                                                    : 'Unavailable' }}
                                                            </p>
                                                            <p>
                                                                Provider accepted:
                                                                {{ !empty($connection['last_provider_accepted_at'])
                                                                    ? \Illuminate\Support\Carbon::parse($connection['last_provider_accepted_at'])->timezone($business->timezone)->format('Y-m-d H:i T')
                                                                    : 'Unavailable' }}
                                                            </p>
                                                            <p>
                                                                Delivered:
                                                                {{ !empty($connection['last_delivered_at'])
                                                                    ? \Illuminate\Support\Carbon::parse($connection['last_delivered_at'])->timezone($business->timezone)->format('Y-m-d H:i T')
                                                                    : 'Unavailable' }}
                                                            </p>
                                                        </div>
                                                    </x-tables.table-cell>
                                                    <x-tables.table-cell>
                                                        {{ !empty($connection['outbound_ready']) ? 'Enabled' : 'Stopped / disabled' }}
                                                    </x-tables.table-cell>
                                                </x-tables.table-row>
                                            @endforeach
                                        </tbody>
                                    </x-tables.table>
                                </div>
                            @endif
                        </x-ui.card>
                    @empty
                        <x-feedback.empty-state
                            title="No platforms listed"
                            description="Integration registry returned no platforms."
                        />
                    @endforelse
                </div>
            </section>

            <section aria-label="Recent webhook failures">
                <x-ui.card>
                    <x-forms.form-section
                        title="Webhook processing failures in period"
                        description="Operational errors only. Payload contents and customer data are not shown."
                    >
                        @if (count($dashboard['webhook_failures']) === 0)
                            <x-feedback.empty-state
                                title="No webhook failures in this period"
                                description="Failed platform_webhook_events for this business will appear here."
                            />
                        @else
                            <x-tables.table>
                                <x-tables.table-header>
                                    <x-tables.table-row>
                                        <x-tables.table-cell header>Platform</x-tables.table-cell>
                                        <x-tables.table-cell header>Received</x-tables.table-cell>
                                        <x-tables.table-cell header>Error</x-tables.table-cell>
                                    </x-tables.table-row>
                                </x-tables.table-header>
                                <tbody>
                                    @foreach ($dashboard['webhook_failures'] as $failure)
                                        <x-tables.table-row>
                                            <x-tables.table-cell>{{ $failure['platform'] }}</x-tables.table-cell>
                                            <x-tables.table-cell>
                                                {{ $failure['received_at']
                                                    ? \Illuminate\Support\Carbon::parse($failure['received_at'])->timezone($business->timezone)->format('Y-m-d H:i T')
                                                    : '—' }}
                                            </x-tables.table-cell>
                                            <x-tables.table-cell>
                                                <span class="text-sm text-muted">{{ $failure['error_message'] ?: 'Processing failed' }}</span>
                                            </x-tables.table-cell>
                                        </x-tables.table-row>
                                    @endforeach
                                </tbody>
                            </x-tables.table>
                        @endif
                    </x-forms.form-section>
                </x-ui.card>
            </section>

            @can('billing.manage')
            <section aria-label="Billing usage summary">
                <x-ui.card>
                    <x-forms.form-section
                        title="Billing usage summary (calendar month)"
                        description="Separate from the analytics date filter above. {{ $billing['estimate_label'] ?? 'Estimated charges only.' }} Billable unit successful_ai_reply remains pending business approval."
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
                                    <dt class="text-helper">Billing period</dt>
                                    <dd class="font-medium text-foreground">{{ $billing['period']['period_key'] }}</dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Usage units recorded</dt>
                                    <dd class="font-medium text-foreground">{{ number_format($summary['total_eligible_units']) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Included allowance</dt>
                                    <dd class="font-medium text-foreground">{{ number_format($summary['included_allowance']) }}</dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Remaining allowance</dt>
                                    <dd class="font-medium text-foreground">{{ number_format($summary['remaining_allowance']) }}</dd>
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
            @endcan
        </div>
    </x-layout.content-container>
</x-layout.app>

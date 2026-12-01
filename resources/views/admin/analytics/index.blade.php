@php
    $range = $dashboard['range'];
    $totals = $dashboard['totals'];
    $tenants = $dashboard['tenants'];
@endphp

<x-layout.admin title="Platform analytics">
    <x-layout.page-header
        title="Chatbot platform analytics"
        description="Platform-wide operational aggregates. No tenant BusinessContext. Message bodies and customer personal data are never shown."
        :breadcrumbs="[
            ['label' => 'Admin', 'href' => route('admin.landing')],
            ['label' => 'Analytics'],
        ]"
    />

    <div class="space-y-8">
        <x-ui.card>
            <x-analytics.date-filter
                :action="route('admin.analytics.index')"
                :filters="$filters"
                :range="$range"
                :show-per-page="true"
            />
            <p class="text-helper mt-3">
                Platform date boundaries use {{ \App\Domain\Analytics\Services\PlatformChatbotAnalyticsService::PLATFORM_TIMEZONE }}.
            </p>
        </x-ui.card>

        <section aria-label="Platform totals">
            <div class="mb-3">
                <h2 class="text-lg font-semibold tracking-tight text-foreground">Platform overview</h2>
                <p class="text-helper mt-1">Active chatbot status does not imply a connected messaging platform.</p>
            </div>
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <x-ui.stat-card title="Tenant businesses" supporting-text="All businesses">
                    {{ number_format($totals['total_businesses']) }}
                </x-ui.stat-card>
                <x-ui.stat-card title="Chatbots active" supporting-text="chatbot_settings.status = active">
                    {{ number_format($totals['chatbots_active']) }}
                </x-ui.stat-card>
                <x-ui.stat-card title="Chatbots paused" supporting-text="chatbot_settings.status = paused">
                    {{ number_format($totals['chatbots_paused']) }}
                </x-ui.stat-card>
                <x-ui.stat-card title="Chatbots unconfigured" supporting-text="No chatbot_settings row">
                    {{ number_format($totals['chatbots_unconfigured']) }}
                </x-ui.stat-card>
            </div>
        </section>

        <section aria-label="Period activity">
            <div class="mb-3">
                <h2 class="text-lg font-semibold tracking-tight text-foreground">Activity in selected period</h2>
            </div>
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <x-ui.stat-card title="Conversations created" supporting-text="Period event">
                    {{ number_format($totals['conversations_created']) }}
                </x-ui.stat-card>
                <x-ui.stat-card title="Successful AI replies" supporting-text="Persisted assistant success">
                    {{ number_format($totals['successful_ai_replies']) }}
                </x-ui.stat-card>
                <x-ui.stat-card title="Human handovers" supporting-text="handover_requested events">
                    {{ number_format($totals['human_handovers']) }}
                </x-ui.stat-card>
                <x-ui.stat-card title="Webhook failures" supporting-text="status = failed">
                    {{ number_format($totals['webhook_processing_failures']) }}
                </x-ui.stat-card>
            </div>
        </section>

        @php
            $ai = $dashboard['ai_reliability'];
            $tokens = $ai['provider_token_usage'];
        @endphp
        <section aria-label="AI gateway reliability">
            <div class="mb-3">
                <h2 class="text-lg font-semibold tracking-tight text-foreground">AI gateway reliability</h2>
                <p class="text-helper mt-1">
                    Platform totals from ai_request_events. Not billable successful_ai_reply units. No message bodies or secrets.
                </p>
            </div>
            <div class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
                <x-ui.stat-card title="AI request attempts" supporting-text="Finalized gateway calls">
                    {{ number_format($ai['attempts']) }}
                </x-ui.stat-card>
                <x-ui.stat-card title="Successful AI requests" supporting-text="outcome = success">
                    {{ number_format($ai['successful_requests']) }}
                </x-ui.stat-card>
                <x-ui.stat-card title="Failed AI requests" supporting-text="outcome != success">
                    {{ number_format($ai['failed_requests']) }}
                </x-ui.stat-card>
                <x-ui.stat-card title="Retry extra attempts" supporting-text="sum of max(attempt_count - 1, 0)">
                    {{ number_format($ai['retry_extra_attempts']) }}
                </x-ui.stat-card>
            </div>
            <div class="mt-4 grid gap-4 lg:grid-cols-2">
                <x-ui.card>
                    <x-forms.form-section title="Failures by category" description="Normalized gateway outcomes across all tenants.">
                        @if ($ai['attempts'] === 0)
                            <x-feedback.empty-state
                                title="No AI requests in this period"
                                description="Category counts appear when durable gateway telemetry exists for the range."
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
                    <x-forms.form-section title="Provider-reported token usage" description="{{ $tokens['billing_note'] }}">
                        <dl class="grid gap-3 sm:grid-cols-2">
                            <div>
                                <dt class="text-helper">Provider-reported requests</dt>
                                <dd class="font-medium text-foreground">{{ number_format($tokens['requests_with_provider_reported_usage']) }}</dd>
                            </div>
                            <div>
                                <dt class="text-helper">Unavailable usage requests</dt>
                                <dd class="font-medium text-foreground">{{ number_format($tokens['requests_with_unavailable_usage']) }}</dd>
                            </div>
                            <div>
                                <dt class="text-helper">Total tokens (provider-reported)</dt>
                                <dd class="font-medium text-foreground">
                                    {{ $tokens['total_tokens'] === null ? 'Unavailable' : number_format($tokens['total_tokens']) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-helper">Success rate</dt>
                                <dd class="font-medium text-foreground">
                                    {{ $ai['success_rate_percent'] === null ? 'n/a' : number_format($ai['success_rate_percent'], 2).'%' }}
                                </dd>
                            </div>
                        </dl>
                    </x-forms.form-section>
                </x-ui.card>
            </div>
        </section>

        <section aria-label="Connected platforms">
            <x-ui.card>
                <x-forms.form-section
                    title="Connected platform accounts"
                    description="Counts of platform_connections with successful connected status."
                >
                    <div class="grid gap-3 sm:grid-cols-3">
                        @foreach ($totals['connected_accounts_by_platform'] as $row)
                            <div class="rounded-lg border border-border px-4 py-3">
                                <p class="text-helper">{{ $row['label'] }}</p>
                                <p class="font-financial mt-1 text-xl text-foreground">
                                    {{ number_format($row['connected_accounts']) }}
                                </p>
                            </div>
                        @endforeach
                    </div>
                </x-forms.form-section>
            </x-ui.card>
        </section>

        <section aria-label="Tenant operational table">
            <x-ui.card>
                <x-forms.form-section
                    title="Tenant operational summary"
                    description="Server-side aggregates and pagination. Business reference is the authorized business id + slug — not a workspace switch."
                >
                    <x-tables.data-table
                        :empty="$tenants->total() === 0"
                        empty-title="No tenant businesses"
                        empty-description="Businesses will appear here once created."
                    >
                        <x-tables.table>
                            <x-tables.table-header>
                                <x-tables.table-row>
                                    <x-tables.table-cell header>Business</x-tables.table-cell>
                                    <x-tables.table-cell header>Chatbot</x-tables.table-cell>
                                    <x-tables.table-cell header>Connected</x-tables.table-cell>
                                    <x-tables.table-cell header>Conversations</x-tables.table-cell>
                                    <x-tables.table-cell header>AI replies</x-tables.table-cell>
                                    <x-tables.table-cell header>AI attempts</x-tables.table-cell>
                                    <x-tables.table-cell header>AI fails</x-tables.table-cell>
                                    <x-tables.table-cell header>Retries</x-tables.table-cell>
                                    <x-tables.table-cell header>Prov. tokens</x-tables.table-cell>
                                    <x-tables.table-cell header>Handovers</x-tables.table-cell>
                                    <x-tables.table-cell header>Warnings</x-tables.table-cell>
                                </x-tables.table-row>
                            </x-tables.table-header>
                            <tbody>
                                @foreach ($tenants as $tenant)
                                    <x-tables.table-row>
                                        <x-tables.table-cell>
                                            <p class="font-medium text-foreground">{{ $tenant['name'] }}</p>
                                            <p class="text-helper">#{{ $tenant['id'] }} · {{ $tenant['slug'] }}</p>
                                        </x-tables.table-cell>
                                        <x-tables.table-cell>
                                            @php
                                                $tone = match ($tenant['chatbot_status']) {
                                                    'active' => 'success',
                                                    'paused' => 'warning',
                                                    default => 'neutral',
                                                };
                                            @endphp
                                            <x-ui.badge :tone="$tone">{{ $tenant['chatbot_status_label'] }}</x-ui.badge>
                                        </x-tables.table-cell>
                                        <x-tables.table-cell>{{ number_format($tenant['connected_platform_count']) }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ number_format($tenant['conversations_in_period']) }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ number_format($tenant['successful_ai_replies']) }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ number_format($tenant['ai_attempts']) }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ number_format($tenant['ai_failed_requests']) }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ number_format($tenant['ai_retry_extra_attempts']) }}</x-tables.table-cell>
                                        <x-tables.table-cell>
                                            {{ $tenant['provider_reported_total_tokens'] === null
                                                ? '—'
                                                : number_format($tenant['provider_reported_total_tokens']) }}
                                        </x-tables.table-cell>
                                        <x-tables.table-cell>{{ number_format($tenant['handovers_in_period']) }}</x-tables.table-cell>
                                        <x-tables.table-cell>
                                            @if ($tenant['recent_processing_warnings'] > 0)
                                                <x-ui.badge tone="warning">{{ number_format($tenant['recent_processing_warnings']) }}</x-ui.badge>
                                            @else
                                                <span class="text-muted">0</span>
                                            @endif
                                        </x-tables.table-cell>
                                    </x-tables.table-row>
                                @endforeach
                            </tbody>
                        </x-tables.table>

                        @if ($tenants->hasPages())
                            <div class="mt-4">
                                {{ $tenants->links() }}
                            </div>
                        @endif
                    </x-tables.data-table>
                </x-forms.form-section>
            </x-ui.card>
        </section>

        <section aria-label="Recent webhook failures">
            <x-ui.card>
                <x-forms.form-section
                    title="Recent webhook / processing failures"
                    description="Operational error text only. Payload and customer content are omitted."
                >
                    @if (count($dashboard['recent_webhook_failures']) === 0)
                        <x-feedback.empty-state
                            title="No failures in this period"
                            description="Failed webhook processing rows will appear here."
                        />
                    @else
                        <x-tables.table>
                            <x-tables.table-header>
                                <x-tables.table-row>
                                    <x-tables.table-cell header>Business id</x-tables.table-cell>
                                    <x-tables.table-cell header>Platform</x-tables.table-cell>
                                    <x-tables.table-cell header>Received</x-tables.table-cell>
                                    <x-tables.table-cell header>Error</x-tables.table-cell>
                                </x-tables.table-row>
                            </x-tables.table-header>
                            <tbody>
                                @foreach ($dashboard['recent_webhook_failures'] as $failure)
                                    <x-tables.table-row>
                                        <x-tables.table-cell>{{ $failure['business_id'] ?? '—' }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ $failure['platform'] }}</x-tables.table-cell>
                                        <x-tables.table-cell>
                                            {{ $failure['received_at']
                                                ? \Illuminate\Support\Carbon::parse($failure['received_at'])->timezone(\App\Domain\Analytics\Services\PlatformChatbotAnalyticsService::PLATFORM_TIMEZONE)->format('Y-m-d H:i T')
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
    </div>
</x-layout.admin>

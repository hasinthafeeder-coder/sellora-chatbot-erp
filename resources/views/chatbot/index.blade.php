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
    $knowledgeGate = $overview['knowledge_gate'] ?? null;
    $gateStatus = is_array($knowledgeGate) ? ($knowledgeGate['status'] ?? 'incomplete') : 'incomplete';
    $gateTone = match ($gateStatus) {
        'approved' => 'success',
        'awaiting_approval' => 'warning',
        'stale' => 'warning',
        default => 'danger',
    };

    $platforms = $overview['platforms'];
    $nextAction = $overview['next_action'] ?? null;
    $anyOperational = collect($platforms)->contains(fn ($p) => ! empty($p['has_operational_connection']));
    $canActivate = ! is_array($knowledgeGate) || ! empty($knowledgeGate['can_activate']);

    $setupItems = $health['setup_items'] ?? [];
    $setupTotal = count($setupItems);
    $setupDone = collect($setupItems)->where('done', true)->count();
    $setupPercent = $setupTotal > 0 ? (int) round(($setupDone / $setupTotal) * 100) : 0;

    $needsHuman = (int) $overview['conversations_needing_human'];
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

            {{-- 1. Chatbot status + prominent next action --}}
            <section aria-label="Chatbot status">
                <div class="overflow-hidden rounded-xl border border-border bg-surface shadow-sm">
                    <div class="grid gap-0 lg:grid-cols-5">
                        <div class="space-y-3 border-b border-border bg-primary-50/60 px-5 py-5 sm:px-6 lg:col-span-3 lg:border-b-0 lg:border-r">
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

                            @if ($status === 'active' && ! $anyOperational)
                                <p class="flex items-start gap-2 rounded-lg border border-warning-border bg-warning-bg p-3 text-sm text-warning">
                                    <x-ui.icon name="alert-triangle" class="mt-0.5 h-4 w-4 shrink-0" />
                                    <span>No platform has verified messaging evidence yet, so customers may not be reaching the chatbot.</span>
                                </p>
                            @endif
                            @if ($status === 'active' && is_array($knowledgeGate) && $gateStatus !== 'approved')
                                <p class="flex items-start gap-2 rounded-lg border border-warning-border bg-warning-bg p-3 text-sm text-warning">
                                    <x-ui.icon name="alert-triangle" class="mt-0.5 h-4 w-4 shrink-0" />
                                    <span>Business knowledge is not currently approved. Re-approval is required before the next activation or resume.</span>
                                </p>
                            @endif

                            <div class="flex flex-wrap gap-2 pt-1">
                                @if ($status === 'active')
                                    <form method="post" action="{{ route('chatbot.pause') }}">
                                        @csrf
                                        <x-ui.button type="submit" variant="secondary" size="sm">Pause chatbot</x-ui.button>
                                    </form>
                                @elseif (! $canActivate)
                                    <x-ui.button
                                        type="button"
                                        size="sm"
                                        disabled
                                        title="{{ $knowledgeGate['blocked_reason'] ?? 'Complete and approve business knowledge first.' }}"
                                    >
                                        <x-ui.icon name="check-circle" class="h-4 w-4" />
                                        {{ $status === 'not_configured' ? 'Activate chatbot' : 'Resume chatbot' }}
                                    </x-ui.button>
                                @elseif (($nextAction['kind'] ?? null) !== 'activate')
                                    <form method="post" action="{{ route('chatbot.activate') }}">
                                        @csrf
                                        <x-ui.button type="submit" size="sm">
                                            <x-ui.icon name="check-circle" class="h-4 w-4" />
                                            {{ $status === 'not_configured' ? 'Activate chatbot' : 'Resume chatbot' }}
                                        </x-ui.button>
                                    </form>
                                @endif
                                <x-ui.button variant="ghost" size="sm" href="{{ route('chatbot.knowledge.edit') }}">
                                    <x-ui.icon name="settings" class="h-4 w-4" />
                                    Business knowledge
                                </x-ui.button>
                                <x-ui.button variant="ghost" size="sm" href="{{ route('chatbot.faqs.index') }}">
                                    <x-ui.icon name="message-square" class="h-4 w-4" />
                                    FAQ learning
                                </x-ui.button>
                                <x-ui.button variant="ghost" size="sm" href="{{ route('chatbot.analytics') }}">
                                    <x-ui.icon name="bar-chart-3" class="h-4 w-4" />
                                    Operations analytics
                                </x-ui.button>
                            </div>
                        </div>

                        <div class="flex flex-col justify-center gap-3 px-5 py-5 sm:px-6 lg:col-span-2" aria-label="Next action">
                            @if ($nextAction)
                                <p class="text-helper font-semibold tracking-wider uppercase">Next action</p>
                                <h3 class="text-base font-semibold text-foreground">{{ $nextAction['title'] }}</h3>
                                <p class="text-helper">{{ $nextAction['description'] }}</p>
                                <div>
                                    @if ($nextAction['kind'] === 'activate')
                                        <form method="post" action="{{ route($nextAction['route'], $nextAction['params']) }}">
                                            @csrf
                                            <x-ui.button type="submit">
                                                <x-ui.icon name="check-circle" class="h-4 w-4" />
                                                {{ $nextAction['label'] }}
                                            </x-ui.button>
                                        </form>
                                    @else
                                        <x-ui.button href="{{ route($nextAction['route'], $nextAction['params']) }}">
                                            {{ $nextAction['label'] }}
                                            <x-ui.icon name="chevron-right" class="h-4 w-4" />
                                        </x-ui.button>
                                    @endif
                                </div>
                            @endif
                        </div>
                    </div>
                </div>
            </section>

            {{-- 2. Concise setup progress --}}
            <section aria-label="Setup progress">
                <x-ui.card>
                    <div class="flex flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
                        <div class="min-w-0 space-y-1">
                            <h2 class="text-lg font-semibold tracking-tight text-foreground">Setup progress</h2>
                            <p class="text-helper">
                                {{ ! empty($health['incomplete_setup']) ? 'Some setup steps are still incomplete.' : 'Core chatbot setup items are complete.' }}
                                Connection records alone are not treated as healthy.
                            </p>
                        </div>
                        <x-chatbot.progress-bar
                            class="w-full sm:max-w-xs"
                            :percent="$setupPercent"
                            :done="$setupDone"
                            :total="$setupTotal"
                            label="Chatbot setup progress"
                            unit="items"
                        />
                    </div>

                    <details class="group mt-4 border-t border-border pt-3">
                        <summary class="text-label flex cursor-pointer list-none items-center gap-1 rounded-md py-1 text-primary-700 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 [&::-webkit-details-marker]:hidden">
                            <x-ui.icon name="chevron-right" class="h-4 w-4 transition-transform group-open:rotate-90" />
                            Setup checklist
                        </summary>
                        <ul class="mt-3 space-y-3">
                            @foreach ($setupItems as $item)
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
                    </details>
                </x-ui.card>
            </section>

            {{-- 3. Business knowledge readiness + conversation / handover summary --}}
            <div class="grid gap-4 lg:grid-cols-2">
                @if (is_array($knowledgeGate))
                    <section aria-label="Business knowledge gate">
                        <x-ui.card class="h-full">
                            <x-forms.form-section
                                title="Business knowledge gate"
                                description="Activation requires complete knowledge and explicit approval by an authorized business member."
                            >
                                <div class="flex flex-wrap items-center gap-3">
                                    <x-ui.badge :tone="$gateTone">{{ $knowledgeGate['status_label'] }}</x-ui.badge>
                                    @if (! empty($knowledgeGate['blocked_reason']) && $status !== 'active')
                                        <p class="text-helper">{{ $knowledgeGate['blocked_reason'] }}</p>
                                    @elseif (($knowledgeGate['status'] ?? null) === 'approved')
                                        <p class="text-helper">Knowledge is complete and approved for activation.</p>
                                    @elseif ($status === 'active' && ($knowledgeGate['status'] ?? null) !== 'approved')
                                        <p class="text-helper">
                                            Chatbot is already active. Re-approval is required before the next activation or resume.
                                        </p>
                                    @endif
                                </div>

                                @if (! empty($knowledgeGate['stale_reasons']))
                                    <div class="mt-4 space-y-2">
                                        <p class="text-label">What changed since approval</p>
                                        <ul class="list-disc space-y-1 pl-5 text-sm text-foreground">
                                            @foreach ($knowledgeGate['stale_reasons'] as $reason)
                                                <li>{{ $reason['label'] }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif

                                @if (! empty($knowledgeGate['missing']))
                                    <div class="mt-4 space-y-2">
                                        <p class="text-label">Missing requirements</p>
                                        <ul class="list-disc space-y-1 pl-5 text-sm text-foreground">
                                            @foreach ($knowledgeGate['missing'] as $item)
                                                <li>{{ $item['label'] }}</li>
                                            @endforeach
                                        </ul>
                                    </div>
                                @endif

                                <div class="mt-4 flex flex-wrap gap-2">
                                    <x-ui.button href="{{ route('chatbot.knowledge.edit') }}" variant="secondary" size="sm">
                                        Review business knowledge
                                    </x-ui.button>
                                    @if (! empty($knowledgeGate['can_approve']) && auth()->user()->can('knowledge.manage'))
                                        <form method="post" action="{{ route('chatbot.knowledge.approve') }}">
                                            @csrf
                                            <x-ui.button type="submit" size="sm">
                                                Approve knowledge
                                            </x-ui.button>
                                        </form>
                                    @endif
                                </div>
                            </x-forms.form-section>
                        </x-ui.card>
                    </section>
                @endif

                <section aria-label="Conversation summary">
                    <x-ui.card class="h-full">
                        <x-forms.form-section
                            title="Conversations and handover"
                            description="Conversation counts for this business. Handover means a customer is waiting for a person."
                        >
                            @if ($needsHuman > 0)
                                <a
                                    href="{{ route('conversations', ['needs_human' => '1']) }}"
                                    class="mb-4 flex items-center justify-between gap-3 rounded-lg border border-warning-border bg-warning-bg p-3 text-warning hover:bg-warning-bg/70 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600"
                                >
                                    <span class="flex items-center gap-2 text-sm font-medium">
                                        <x-ui.icon name="alert-circle" class="h-4 w-4" />
                                        {{ number_format($needsHuman) }} {{ $needsHuman === 1 ? 'conversation needs' : 'conversations need' }} attention
                                    </span>
                                    <span class="flex items-center gap-1 text-sm">
                                        Open queue
                                        <x-ui.icon name="chevron-right" class="h-4 w-4" />
                                    </span>
                                </a>
                            @endif

                            <div class="grid gap-3 sm:grid-cols-2">
                                <a href="{{ route('conversations') }}" class="block">
                                    <x-ui.stat-card title="Conversations" supporting-text="Open inbox">
                                        <x-slot:icon>
                                            <x-ui.icon name="message-square" class="h-4 w-4" />
                                        </x-slot:icon>
                                        {{ number_format($overview['conversation_total']) }}
                                    </x-ui.stat-card>
                                </a>
                                <a href="{{ route('conversations', ['needs_human' => '1']) }}" class="block">
                                    <x-ui.stat-card title="Needs attention" supporting-text="Handover, or missed while paused">
                                        <x-slot:icon>
                                            <x-ui.icon name="alert-circle" class="h-4 w-4" />
                                        </x-slot:icon>
                                        {{ number_format($needsHuman) }}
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
                        </x-forms.form-section>
                    </x-ui.card>
                </section>
            </div>

            {{-- 4. Integration cards --}}
            <section aria-label="Connected platforms" class="space-y-4">
                <div>
                    <h2 class="text-lg font-semibold tracking-tight text-foreground">Messaging platforms</h2>
                    <p class="text-helper mt-1">
                        Status comes from saved connections and message evidence only. Connected ≠ operational. Provider accepted ≠ delivered.
                    </p>
                </div>

                <div class="grid gap-4 xl:grid-cols-3">
                    @foreach ($platforms as $platform)
                        <x-chatbot.integration-card :platform="$platform" :timezone="$business->timezone" />
                    @endforeach
                </div>
            </section>

            {{-- 5. Reliability signals --}}
            <section aria-label="Setup and reliability" class="space-y-4">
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
            </section>

            @can('billing.manage')
            <section aria-label="AI usage billing">
                <x-ui.card>
                    <x-forms.form-section
                        title="AI usage billing"
                        description="{{ $billing['estimate_label'] ?? 'Hybrid monthly allowance plus estimated extra-usage charges.' }} Shared AI provider credentials stay server-side and are never shown here."
                    >
                        @php
                            $eligibility = $billing['eligibility'] ?? null;
                        @endphp
                        @if (is_array($eligibility) && ! in_array($eligibility['code'] ?? 'ok', ['ok', 'ok_credit_metering'], true))
                            <div class="mb-4">
                                <x-feedback.alert
                                    :tone="($eligibility['enforcement_enabled'] ?? false) ? 'warning' : 'neutral'"
                                    title="{{ ($eligibility['enforcement_enabled'] ?? false) ? 'AI replies paused for eligibility' : 'AI eligibility gap (enforcement off)' }}"
                                >
                                    {{ $eligibility['reason'] ?? 'Plan or allowance needs attention.' }}
                                </x-feedback.alert>
                            </div>
                        @endif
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
            @endcan
        </div>
    </x-layout.content-container>
</x-layout.app>

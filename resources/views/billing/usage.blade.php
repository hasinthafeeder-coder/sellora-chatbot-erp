@php
    $summary = $overview['summary'] ?? null;
    $plan = $overview['plan'] ?? null;
    $credit = $creditOverview ?? null;
    $balance = $credit['balance'] ?? null;
    $states = $credit['states'] ?? [];
    $topUp = $credit['top_up'] ?? null;
    $canManageBilling = $canManageBilling ?? false;
    $sharedPool = $credit['shared_pool'] ?? null;
    $perBusinessUsage = $credit['per_business_usage'] ?? [];
@endphp

<x-layout.app title="AI usage">
    <x-layout.content-container>
        <x-layout.page-header
            title="AI credits & usage"
            description="{{ $credit['labels']['estimate_note'] ?? $overview['estimate_label'] }}"
            :breadcrumbs="[
                ['label' => 'Chatbot', 'href' => \App\Support\Workspace\Navigation::routeAvailable('chatbot.index') ? route('chatbot.index') : null],
                ['label' => 'AI usage'],
            ]"
        />

        <div
            class="space-y-6"
            x-data="{ timer: null }"
            x-init="timer = setInterval(() => { if (!document.hidden) window.location.reload() }, {{ (int) ($refreshSeconds ?? 30) * 1000 }})"
            @page-hide.window="clearInterval(timer)"
        >
            @if ($subscriptionStatus['renewal_due'] ?? false)
                <x-feedback.alert tone="warning" title="Renew soon" data-testid="renewal-due">
                    Your paid period ends on {{ $subscriptionStatus['paid_through']->timezone('Asia/Colombo')->format('Y-m-d H:i') }} (Asia/Colombo). Automatic AI replies stop then.
                </x-feedback.alert>
            @endif

            @if (($states['low_credit_warning'] ?? false) && ! ($states['exhausted'] ?? false))
                <x-feedback.alert tone="warning" title="Low AI credits">
                    LKR {{ $balance['total_available'] ?? '0.00' }} of your AI credits are left. Automatic replies pause when they run out.
                </x-feedback.alert>
            @endif

            @if ($states['ai_paused'] ?? false)
                <x-feedback.alert tone="danger" title="Automated AI paused">
                    {{ $states['pause_reason'] ?? 'Automated AI replies are paused.' }}
                    Incoming messages and conversation history are preserved where the channel allows.
                    AI resumes only after this business is eligible and sufficient spendable credits are available.
                </x-feedback.alert>
            @endif

            <x-ui.card>
                <x-forms.form-section
                    title="Current credit balance"
                    description="{{ $credit['labels']['shared_pool_note'] ?? 'Authoritative ledger balances (LKR) shared across your billing owner account. Reservations are held, not used.' }}"
                >
                    @if ($balance === null || (($balance['total_allocated'] ?? '0.00') === '0.00' && ($balance['used'] ?? '0.00') === '0.00' && ($balance['expired'] ?? '0.00') === '0.00'))
                        <x-feedback.empty-state
                            title="No AI credits allocated"
                            description="This business has no credit allocations yet. Welcome, renewal or purchased credits will appear here after allocation."
                        />
                    @endif

                    <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" data-testid="credit-balance-summary">
                        <div>
                            <dt class="text-helper">Total allocated credits</dt>
                            <dd class="font-medium text-foreground" data-testid="credit-total-allocated">{{ $balance['total_allocated'] ?? '0.00' }} LKR</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Used credits</dt>
                            <dd class="font-medium text-foreground" data-testid="credit-used">{{ $balance['used'] ?? '0.00' }} LKR</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Remaining / spendable credits</dt>
                            <dd class="font-medium text-foreground" data-testid="credit-remaining">{{ $balance['remaining'] ?? ($balance['spendable'] ?? '0.00') }} LKR</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Pending reservations</dt>
                            <dd class="font-medium text-foreground" data-testid="credit-reserved">{{ $balance['reserved'] ?? '0.00' }} LKR</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Expired credits (unused)</dt>
                            <dd class="font-medium text-foreground" data-testid="credit-expired">{{ $balance['expired'] ?? '0.00' }} LKR</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Subscription</dt>
                            <dd class="font-medium text-foreground">{{ $credit['subscription']['code'] ?? 'unknown' }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Welcome credits remaining</dt>
                            <dd class="font-medium text-foreground">{{ $balance['welcome_remaining'] ?? '0.00' }} LKR</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Renewal credits remaining</dt>
                            <dd class="font-medium text-foreground" data-testid="credit-renewal-remaining">{{ $balance['renewal_remaining'] ?? '0.00' }} LKR</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Purchased credits remaining</dt>
                            <dd class="font-medium text-foreground">{{ $balance['purchased_remaining'] ?? '0.00' }} LKR</dd>
                        </div>
                    </dl>

                    @if (! empty($balance['expiring']))
                        <div class="mt-4">
                            <h3 class="text-sm font-medium text-foreground">Expiring allocations</h3>
                            <ul class="mt-2 space-y-1 text-sm text-muted-foreground">
                                @foreach ($balance['expiring'] as $row)
                                    <li>
                                        {{ $row['remaining'] }} LKR ({{ $row['source'] }}) — expires {{ $row['expires_at'] }}
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    @if (! empty($perBusinessUsage) && count($perBusinessUsage) > 1)
                        <div class="mt-4">
                            <h3 class="text-sm font-medium text-foreground">Usage by business (this month)</h3>
                            <ul class="mt-2 space-y-1 text-sm text-muted-foreground">
                                @foreach ($perBusinessUsage as $row)
                                    <li>
                                        {{ $row['business_name'] }}
                                        — {{ $row['month_credit_debit'] }} LKR charged,
                                        {{ number_format($row['month_request_count']) }} requests
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <div class="mt-4 space-y-3">
                        <p class="text-helper">{{ $topUp['message'] ?? '' }}</p>
                        @if (! $canManageBilling)
                            <p class="text-helper">Only the billing owner can start subscription or top-up checkout. You can view shared balance and usage here.</p>
                        @endif
                        <div class="flex flex-wrap gap-2">
                            @if ($canManageBilling && ($topUp['available'] ?? false))
                                <x-ui.button :href="route('billing.top-up')" size="sm">Top up credits</x-ui.button>
                            @elseif (! ($topUp['available'] ?? false))
                                <x-ui.button type="button" size="sm" disabled>
                                    Top up unavailable
                                </x-ui.button>
                            @endif

                            @php
                                $subState = $subscriptionStatus['state'] ?? 'none';
                                $needsSubscription = in_array($subState, ['none', 'expired', 'cancelled'], true)
                                    && ! ($subscriptionStatus['auto_renews'] ?? false);
                            @endphp
                            @if ($canManageBilling && ($credit['subscription']['checkout_available'] ?? false))
                                <form method="POST" action="{{ route('billing.checkout.subscription') }}">
                                    @csrf
                                    <x-ui.button type="submit" size="sm" variant="secondary">
                                        Subscribe with Stripe
                                    </x-ui.button>
                                </form>
                            @else
                                @if ($canManageBilling && ($credit['subscription']['payhere_available'] ?? false) && $needsSubscription)
                                    <x-ui.button :href="route('billing.payhere.create')" size="sm" data-testid="payhere-subscribe-cta">
                                        Subscribe with card (PayHere, renews monthly)
                                    </x-ui.button>
                                @endif
                                @if (($credit['subscription']['enquiry_available'] ?? false) && ! ($subscriptionStatus['auto_renews'] ?? false) && $subState !== 'pending')
                                    <x-ui.button
                                        :href="$canManageBilling ? route('billing.bank-transfer') : route('subscription-enquiries.create', ['plan' => $credit['subscription']['plan']['plan_code'] ?? null])"
                                        size="sm"
                                        variant="secondary"
                                        data-testid="subscription-enquiry-cta"
                                    >
                                        {{ ($credit['subscription']['eligible'] ?? false) ? 'Renew by bank transfer' : 'Pay by bank transfer' }}
                                    </x-ui.button>
                                @endif
                            @endif
                        </div>
                    </div>

                    @if (! empty($subscriptionStatus))
                        <div class="mt-4 space-y-3" data-testid="subscription-status" data-state="{{ $subscriptionStatus['state'] }}">
                            <h3 class="text-sm font-medium text-foreground">Subscription status</h3>
                            <x-feedback.alert :tone="$subscriptionStatus['tone'] === 'neutral' ? 'neutral' : $subscriptionStatus['tone']" :title="$subscriptionStatus['label']">
                                {{ $subscriptionStatus['description'] }}
                            </x-feedback.alert>
                            <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 text-sm">
                                <div>
                                    <dt class="text-helper">Payment method</dt>
                                    <dd class="font-medium text-foreground" data-testid="subscription-method">
                                        @if ($subscriptionStatus['agreement'] && $subscriptionStatus['auto_renews'])
                                            Card via PayHere (automatic monthly renewal)
                                        @elseif (($subscriptionStatus['method'] ?? null) === 'payhere_recurring')
                                            Card via PayHere
                                        @elseif (($subscriptionStatus['method'] ?? null) === 'manual_bank_transfer')
                                            Bank transfer (manual renewal)
                                        @elseif ($subscriptionStatus['method'] ?? null)
                                            {{ str_replace('_', ' ', $subscriptionStatus['method']) }}
                                        @else
                                            —
                                        @endif
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-helper">Paid through</dt>
                                    <dd class="font-medium text-foreground" data-testid="subscription-paid-through">
                                        {{ $subscriptionStatus['paid_through']?->timezone('Asia/Colombo')->format('Y-m-d H:i') ?? '—' }}
                                    </dd>
                                </div>
                                @if ($subscriptionStatus['auto_renews'] && $subscriptionStatus['next_charge_date'])
                                    <div>
                                        <dt class="text-helper">Next PayHere charge (reported)</dt>
                                        <dd class="font-medium text-foreground">{{ $subscriptionStatus['next_charge_date'] }}</dd>
                                    </div>
                                @endif
                            </dl>
                            @if ($canManageBilling && $subscriptionStatus['can_cancel_auto_renewal'])
                                <form method="POST" action="{{ route('billing.payhere.cancel-auto-renewal') }}" class="flex flex-wrap items-center gap-3" data-testid="payhere-cancel-form">
                                    @csrf
                                    <x-forms.checkbox
                                        id="confirm_cancel_auto_renewal"
                                        name="confirm_cancel_auto_renewal"
                                        value="1"
                                        label="Stop automatic renewal (access continues until the paid period ends; no refund is issued automatically)"
                                    />
                                    <x-ui.button type="submit" size="sm" variant="secondary">Cancel automatic renewal</x-ui.button>
                                </form>
                            @endif
                        </div>
                    @endif

                    @if (! empty($subscriptionEnquiries) && count($subscriptionEnquiries) > 0)
                        <div class="mt-4" data-testid="subscription-enquiry-status">
                            <h3 class="text-sm font-medium text-foreground">Subscription enquiries</h3>
                            <ul class="mt-2 space-y-1 text-sm text-muted-foreground">
                                @foreach ($subscriptionEnquiries as $enquiry)
                                    <li>
                                        {{ $enquiry->reference }} — {{ $enquiry->plan_name }}:
                                        {{ $enquiry->status->customerLabel() }}
                                        ({{ $enquiry->created_at?->timezone('Asia/Colombo')->format('Y-m-d') }})
                                    </li>
                                @endforeach
                            </ul>
                            <p class="text-helper mt-2">Subscriptions activate only after our team manually verifies your bank transfer.</p>
                        </div>
                    @endif
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section
                    title="Usage summary"
                    description="{{ $credit['labels']['provider_cost_note'] ?? '' }}"
                >
                    <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                        <div>
                            <dt class="text-helper">Credits used today</dt>
                            <dd class="font-medium text-foreground">{{ $credit['usage']['today_credit_debit'] ?? '0.00' }} LKR</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Credits used this month</dt>
                            <dd class="font-medium text-foreground">{{ $credit['usage']['month_credit_debit'] ?? '0.00' }} LKR</dd>
                        </div>
                        <div>
                            <dt class="text-helper">AI requests (month)</dt>
                            <dd class="font-medium text-foreground">{{ number_format($credit['usage']['month_request_count'] ?? 0) }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Latest processing</dt>
                            <dd class="font-medium text-foreground">{{ $credit['usage']['latest_at'] ?? '—' }}</dd>
                        </div>
                        @foreach (($credit['usage']['by_modality'] ?? []) as $modality => $count)
                            <div>
                                <dt class="text-helper">{{ ucfirst($modality) }} requests</dt>
                                <dd class="font-medium text-foreground">{{ number_format($count) }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section
                    title="Recent metered AI attempts"
                    description="Customer credit debit is distinct from FeederGlobal provider cost."
                >
                    <x-tables.data-table
                        :empty="$creditUsage->total() === 0"
                        empty-title="No metered AI usage yet"
                        empty-description="Provider attempts appear here when credit metering is enabled."
                    >
                        <x-tables.table>
                            <x-tables.table-header>
                                <x-tables.table-row>
                                    <x-tables.table-cell header>When</x-tables.table-cell>
                                    <x-tables.table-cell header>Modality</x-tables.table-cell>
                                    <x-tables.table-cell header>Model</x-tables.table-cell>
                                    <x-tables.table-cell header>Credits charged</x-tables.table-cell>
                                    <x-tables.table-cell header>Est. provider cost</x-tables.table-cell>
                                    <x-tables.table-cell header>Connection</x-tables.table-cell>
                                    <x-tables.table-cell header>Status</x-tables.table-cell>
                                </x-tables.table-row>
                            </x-tables.table-header>
                            <tbody>
                                @foreach ($creditUsage as $attempt)
                                    <x-tables.table-row>
                                        <x-tables.table-cell>
                                            {{ $attempt->occurred_at?->timezone($business->timezone)->format('Y-m-d H:i') }}
                                        </x-tables.table-cell>
                                        <x-tables.table-cell>{{ $attempt->modality?->value }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ $attempt->model }}</x-tables.table-cell>
                                        <x-tables.table-cell>
                                            {{ $attempt->customer_credit_debit_lkr ?? '—' }} LKR
                                        </x-tables.table-cell>
                                        <x-tables.table-cell>
                                            @if ($attempt->estimated_provider_cost_lkr !== null)
                                                {{ $attempt->estimated_provider_cost_lkr }} LKR
                                                <span class="text-helper">({{ $attempt->provider_cost_status?->value }})</span>
                                            @else
                                                incomplete
                                            @endif
                                        </x-tables.table-cell>
                                        <x-tables.table-cell>
                                            @if ($attempt->platform_connection_id)
                                                {{ $attempt->platformConnection?->display_name ?? ('#'.$attempt->platform_connection_id) }}
                                            @else
                                                —
                                            @endif
                                        </x-tables.table-cell>
                                        <x-tables.table-cell>{{ $attempt->outcome }}</x-tables.table-cell>
                                    </x-tables.table-row>
                                @endforeach
                            </tbody>
                        </x-tables.table>
                    </x-tables.data-table>
                    <div class="mt-4">{{ $creditUsage->links() }}</div>
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section
                    title="WhatsApp message charges"
                    description="Counts from Meta delivery status webhooks for this business only. Meta reports whether a delivered message is billable and its category. A money amount is not included in those webhooks."
                >
                    <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-testid="whatsapp-message-cost-summary">
                        <div>
                            <dt class="text-helper">Recorded deliveries</dt>
                            <dd class="font-medium text-foreground" data-testid="whatsapp-cost-recorded">{{ (int) ($whatsAppMessageCosts['recorded'] ?? 0) }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Billable</dt>
                            <dd class="font-medium text-foreground" data-testid="whatsapp-cost-billable">{{ (int) ($whatsAppMessageCosts['billable'] ?? 0) }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Free</dt>
                            <dd class="font-medium text-foreground" data-testid="whatsapp-cost-free">{{ (int) ($whatsAppMessageCosts['free'] ?? 0) }}</dd>
                        </div>
                        <div>
                            <dt class="text-helper">Unclassified</dt>
                            <dd class="font-medium text-foreground" data-testid="whatsapp-cost-unknown">{{ (int) ($whatsAppMessageCosts['unknown'] ?? 0) }}</dd>
                        </div>
                    </dl>
                    @if (! empty($whatsAppMessageCosts['by_category']))
                        <ul class="mt-4 space-y-1 text-sm text-muted-foreground" data-testid="whatsapp-cost-categories">
                            @foreach ($whatsAppMessageCosts['by_category'] as $category => $count)
                                <li>{{ $category }} — {{ (int) $count }}</li>
                            @endforeach
                        </ul>
                    @endif
                </x-forms.form-section>
            </x-ui.card>

            @if (! $overview['configured'])
                <x-ui.card>
                    <x-feedback.empty-state
                        title="Hybrid unit plan not assigned"
                        description="{{ $overview['message'] }}"
                    />
                </x-ui.card>
            @else
                <x-ui.card>
                    <x-forms.form-section
                        title="Hybrid unit allowance (legacy foundation)"
                        description="{{ $overview['estimate_label'] }}"
                    >
                        <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                            <div>
                                <dt class="text-helper">Plan</dt>
                                <dd class="font-medium text-foreground">{{ $plan['name'] }}</dd>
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
                    </x-forms.form-section>
                </x-ui.card>
            @endif
        </div>
    </x-layout.content-container>
</x-layout.app>

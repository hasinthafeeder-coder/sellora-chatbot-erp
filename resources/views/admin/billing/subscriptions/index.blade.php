@php
    $tz = 'Asia/Colombo';
    $fmt = fn ($dt) => $dt ? $dt->timezone($tz)->format('Y-m-d H:i') : '—';
@endphp

<x-layout.admin title="Subscriptions & renewals">
    <x-layout.page-header
        title="Subscriptions & renewals"
        description="PayHere recurring agreements, payments held for review, upcoming expiries and billing notification delivery. Only verified PayHere notifications or an admin-approved held payment extend a subscription."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Subscriptions & renewals'],
        ]"
    />

    <div class="space-y-6">
        @if (session('success'))
            <x-feedback.alert tone="success">{{ session('success') }}</x-feedback.alert>
        @endif
        @error('billing')
            <x-feedback.alert tone="danger">{{ $message }}</x-feedback.alert>
        @enderror

        <x-ui.card>
            <x-forms.form-section title="Configuration" description="Read-only. Secrets are never displayed.">
                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4" data-testid="subscription-config">
                    <div><dt class="text-helper">Acquisition mode</dt><dd class="font-medium">{{ $configuration['acquisition_mode'] }}</dd></div>
                    <div><dt class="text-helper">PayHere environment</dt><dd class="font-medium">{{ $configuration['payhere_environment'] }}</dd></div>
                    <div><dt class="text-helper">PayHere offered to customers</dt><dd class="font-medium">{{ $configuration['payhere_offered'] ? 'Yes' : 'No' }}</dd></div>
                    <div><dt class="text-helper">Subscription Manager API</dt><dd class="font-medium">{{ $configuration['payhere_api_configured'] ? 'Configured' : 'Not configured (renewals use window check / manual cancel)' }}</dd></div>
                    <div><dt class="text-helper">Billing email</dt><dd class="font-medium">{{ $configuration['email_enabled'] ? 'Enabled' : 'Disabled — follow up manually' }}</dd></div>
                </dl>
                @if ($configuration['pricing_error'])
                    <x-feedback.alert tone="danger" class="mt-4">{{ $configuration['pricing_error'] }}</x-feedback.alert>
                @endif
                @if ($configuration['payhere_enabled'] && $configuration['payhere_blocker'])
                    <x-feedback.alert tone="warning" class="mt-4">PayHere is enabled but cannot start authorizations: {{ $configuration['payhere_blocker'] }}</x-feedback.alert>
                @endif
            </x-forms.form-section>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section title="Action required" description="Agreements flagged for admin review (rejected or held notifications, chargebacks, duplicate authorizations, cancellation requests).">
                <ul class="space-y-2" data-testid="agreements-action-required">
                    @forelse ($actionRequired as $agreement)
                        <li class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-4 py-3">
                            <span>
                                <span class="font-medium">{{ $agreement->business?->name ?? 'Business #'.$agreement->business_id }}</span>
                                <span class="text-helper block">{{ $agreement->order_id }} · {{ $agreement->status->label() }} · {{ $agreement->admin_action_reason }}</span>
                            </span>
                            <x-ui.button href="{{ route('admin.billing.subscriptions.agreements.show', $agreement) }}" variant="secondary" size="sm">Review</x-ui.button>
                        </li>
                    @empty
                        <li class="text-helper">Nothing needs attention.</li>
                    @endforelse
                </ul>
            </x-forms.form-section>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section title="PayHere notifications needing review" description="Held, deferred or rejected notifications from the last 90 days.">
                <ul class="space-y-2" data-testid="held-notifications">
                    @forelse ($heldNotifications as $n)
                        <li class="rounded-lg border border-border px-4 py-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-medium">
                                    <x-ui.badge :tone="$n->outcome === 'rejected' ? 'danger' : 'warning'">{{ str_replace('_', ' ', $n->outcome) }}</x-ui.badge>
                                    {{ $n->message_type ?? 'no message type' }} · {{ $n->statusLabel() }} · {{ $n->confirmed_amount }} {{ $n->confirmed_currency }}
                                </span>
                                <span class="text-helper">{{ $fmt($n->received_at) }}</span>
                            </div>
                            <p class="text-helper mt-1">Order {{ $n->order_id }} · payment {{ $n->payhere_payment_id ?? '—' }} · {{ $n->business?->name ?? 'unknown business' }}</p>
                            <p class="mt-1 text-sm">{{ $n->outcome_reason }}</p>
                            @if ($n->agreement_id)
                                <x-ui.button href="{{ route('admin.billing.subscriptions.agreements.show', $n->agreement_id) }}" variant="secondary" size="sm" class="mt-2">Open agreement</x-ui.button>
                            @endif
                        </li>
                    @empty
                        <li class="text-helper">No notifications need review.</li>
                    @endforelse
                </ul>
            </x-forms.form-section>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section title="Expiring soon" description="Paid periods ending in the next 14 days or ended in the last 7 days (latest period per billing owner).">
                <ul class="space-y-2" data-testid="expiring-subscriptions">
                    @forelse ($expiring as $period)
                        <li class="flex flex-wrap justify-between gap-2 rounded-lg border border-border px-4 py-2 text-sm">
                            <span>
                                <span class="font-medium">{{ $period->business?->name ?? 'Business #'.$period->business_id }}</span>
                                · {{ str_replace('_', ' ', $period->metadata['payment_method'] ?? 'unknown method') }}
                            </span>
                            <span>ends {{ $fmt($period->current_period_ends_at) }}</span>
                        </li>
                    @empty
                        <li class="text-helper">No paid periods end soon.</li>
                    @endforelse
                </ul>
            </x-forms.form-section>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section title="Recent PayHere agreements" description="Latest 50 recurring authorizations.">
                <ul class="space-y-2" data-testid="payhere-agreements">
                    @forelse ($agreements as $agreement)
                        <li class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-4 py-2 text-sm">
                            <span>
                                <span class="font-medium">{{ $agreement->business?->name ?? 'Business #'.$agreement->business_id }}</span>
                                · {{ $agreement->status->label() }} · {{ $agreement->amount }} {{ $agreement->currency }} · {{ $agreement->environment }}
                                <span class="text-helper block">{{ $agreement->order_id }} · created {{ $fmt($agreement->created_at) }}</span>
                            </span>
                            <x-ui.button href="{{ route('admin.billing.subscriptions.agreements.show', $agreement) }}" variant="secondary" size="sm">Open</x-ui.button>
                        </li>
                    @empty
                        <li class="text-helper">No PayHere agreements yet.</li>
                    @endforelse
                </ul>
            </x-forms.form-section>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section title="Notification delivery issues" description="Failed or unsent billing notifications. 'Accepted by mail transport' means the mailer accepted the message, not that it was delivered.">
                <ul class="space-y-2" data-testid="notification-failures">
                    @forelse ($notificationFailures as $bn)
                        <li class="flex flex-wrap items-center justify-between gap-2 rounded-lg border border-border px-4 py-2 text-sm">
                            <span>
                                <span class="font-medium">{{ $bn->subject }}</span>
                                <span class="text-helper block">{{ $bn->type }} · {{ $bn->audience }} · {{ $bn->recipient_email }} · {{ $bn->statusLabel() }} · attempts {{ $bn->attempts }}</span>
                                @if ($bn->last_error)<span class="text-helper block">{{ $bn->last_error }}</span>@endif
                            </span>
                            @if ($configuration['email_enabled'])
                                <form method="post" action="{{ route('admin.billing.subscriptions.billing-notifications.resend', $bn) }}">
                                    @csrf
                                    <x-ui.button type="submit" variant="secondary" size="sm">Retry</x-ui.button>
                                </form>
                            @endif
                        </li>
                    @empty
                        <li class="text-helper">No delivery issues.</li>
                    @endforelse
                </ul>
            </x-forms.form-section>
        </x-ui.card>
    </div>
</x-layout.admin>

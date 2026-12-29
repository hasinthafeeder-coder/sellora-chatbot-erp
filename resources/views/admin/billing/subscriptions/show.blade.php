@use('App\Domain\Billing\Enums\PayHereAgreementStatus')
@use('App\Domain\Billing\Models\PayHereNotification')

@php
    $tz = 'Asia/Colombo';
    $fmt = fn ($dt) => $dt ? $dt->timezone($tz)->format('Y-m-d H:i') : '—';
    $outcomeTone = fn (?string $outcome) => match ($outcome) {
        'applied', 'resolved_by_admin' => 'success',
        'rejected' => 'danger',
        'held_for_review', 'deferred' => 'warning',
        default => 'neutral',
    };
    $cancellable = $agreement->status->isChargeable() || $agreement->status === PayHereAgreementStatus::Stopped;
@endphp

<x-layout.admin title="PayHere agreement {{ $agreement->order_id }}">
    <x-layout.page-header
        title="PayHere agreement {{ $agreement->order_id }}"
        description="{{ $agreement->status->label() }}"
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Subscriptions & renewals', 'href' => route('admin.billing.subscriptions.index')],
            ['label' => $agreement->order_id],
        ]"
    />

    <div class="space-y-6">
        @if (session('success'))
            <x-feedback.alert tone="success">{{ session('success') }}</x-feedback.alert>
        @endif
        @error('agreement')
            <x-feedback.alert tone="danger">{{ $message }}</x-feedback.alert>
        @enderror
        @if ($agreement->requires_admin_action)
            <x-feedback.alert tone="warning" title="Admin action required">{{ $agreement->admin_action_reason }}</x-feedback.alert>
        @endif

        <x-ui.card>
            <x-forms.form-section title="Agreement" description="Amount is fixed at authorization. Card details are never stored by Sellora.">
                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" data-testid="agreement-details">
                    <div><dt class="text-helper">Business</dt><dd class="font-medium">{{ $agreement->business?->name ?? '—' }} @if ($agreement->business && ! $agreement->business->is_active)(inactive)@endif</dd></div>
                    <div><dt class="text-helper">Initiated by</dt><dd class="font-medium break-all">{{ $agreement->initiatedBy?->name ?? '—' }} {{ $agreement->initiatedBy ? '<'.$agreement->initiatedBy->email.'>' : '' }}</dd></div>
                    <div><dt class="text-helper">Payment method</dt><dd class="font-medium">PayHere recurring{{ $agreement->payment_method ? ' ('.$agreement->payment_method.')' : '' }}</dd></div>
                    <div><dt class="text-helper">Expected amount</dt><dd class="font-medium">{{ $agreement->amount }} {{ $agreement->currency }} / {{ $agreement->recurrence }}</dd></div>
                    <div><dt class="text-helper">Environment</dt><dd class="font-medium">{{ $agreement->environment }}</dd></div>
                    <div><dt class="text-helper">PayHere subscription id</dt><dd class="font-medium break-all">{{ $agreement->payhere_subscription_id ?? '—' }}</dd></div>
                    <div><dt class="text-helper">Authorized</dt><dd class="font-medium">{{ $fmt($agreement->authorized_at) }}</dd></div>
                    <div><dt class="text-helper">Installments paid</dt><dd class="font-medium">{{ $agreement->installments_paid }}</dd></div>
                    <div><dt class="text-helper">Next charge (reported by PayHere)</dt><dd class="font-medium">{{ $agreement->next_charge_date?->format('Y-m-d') ?? '—' }}</dd></div>
                    <div><dt class="text-helper">Last payment</dt><dd class="font-medium">{{ $fmt($agreement->last_payment_at) }}</dd></div>
                    <div><dt class="text-helper">Last failure</dt><dd class="font-medium">{{ $fmt($agreement->last_failure_at) }} {{ $agreement->last_failure_reason }}</dd></div>
                    <div><dt class="text-helper">Paid through</dt><dd class="font-medium" data-testid="agreement-paid-through">{{ $fmt($periods->first()?->current_period_ends_at) }}</dd></div>
                    <div><dt class="text-helper">Cancellation requested</dt><dd class="font-medium">{{ $fmt($agreement->cancellation_requested_at) }}</dd></div>
                    <div><dt class="text-helper">Cancelled / stopped</dt><dd class="font-medium">{{ $fmt($agreement->cancelled_at ?? $agreement->stopped_at) }}</dd></div>
                </dl>
            </x-forms.form-section>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section title="Recovery actions" description="All actions are audited. Cancelling never refunds or revokes paid time.">
                <div class="space-y-4">
                    @if ($cancellable && $apiConfigured && $agreement->payhere_subscription_id)
                        <form method="post" action="{{ route('admin.billing.subscriptions.agreements.cancel-api', $agreement) }}">
                            @csrf
                            <x-ui.button type="submit" variant="secondary" size="sm">Cancel via PayHere API</x-ui.button>
                        </form>
                    @endif

                    @if ($cancellable)
                        <form method="post" action="{{ route('admin.billing.subscriptions.agreements.mark-cancelled', $agreement) }}" class="space-y-2">
                            @csrf
                            <x-forms.form-field label="Mark cancelled (after cancelling in the PayHere portal)" htmlFor="cancel_note" :error="$errors->first('note')">
                                <x-forms.textarea id="cancel_note" name="note" rows="2" maxlength="500" required />
                            </x-forms.form-field>
                            <x-forms.checkbox id="confirm_cancelled_in_payhere" name="confirm_cancelled_in_payhere" value="1" label="I cancelled this subscription in the PayHere merchant portal" />
                            <x-ui.button type="submit" variant="secondary" size="sm">Mark cancelled</x-ui.button>
                        </form>
                    @endif

                    @if ($agreement->status === PayHereAgreementStatus::PaymentFailed && $apiConfigured && $agreement->payhere_subscription_id)
                        <form method="post" action="{{ route('admin.billing.subscriptions.agreements.retry', $agreement) }}">
                            @csrf
                            <x-ui.button type="submit" variant="secondary" size="sm">Ask PayHere to retry the charge</x-ui.button>
                        </form>
                    @endif

                    @if ($agreement->requires_admin_action)
                        <form method="post" action="{{ route('admin.billing.subscriptions.agreements.clear-flag', $agreement) }}" class="space-y-2">
                            @csrf
                            <x-forms.form-field label="Resolve flag" htmlFor="flag_note">
                                <x-forms.textarea id="flag_note" name="note" rows="2" maxlength="500" required />
                            </x-forms.form-field>
                            <x-ui.button type="submit" variant="secondary" size="sm">Clear admin flag</x-ui.button>
                        </form>
                    @endif
                </div>
            </x-forms.form-section>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section title="PayHere notifications" description="Signature-verified notifications only. Unsigned or forged requests are rejected before storage.">
                <ol class="space-y-3" data-testid="agreement-notifications">
                    @forelse ($notifications as $n)
                        <li class="rounded-lg border border-border px-4 py-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-medium">
                                    <x-ui.badge :tone="$outcomeTone($n->outcome)">{{ str_replace('_', ' ', $n->outcome) }}</x-ui.badge>
                                    {{ $n->message_type ?? '—' }} · {{ $n->statusLabel() }} · {{ $n->kind }}
                                </span>
                                <span class="text-helper">{{ $fmt($n->received_at) }}</span>
                            </div>
                            <p class="text-helper mt-1">
                                Payment {{ $n->payhere_payment_id ?? '—' }} · expected {{ $n->expected_amount }} {{ $n->expected_currency }} · confirmed {{ $n->confirmed_amount }} {{ $n->confirmed_currency }}
                                @if ($n->reversed_at) · <span class="text-danger">reversed {{ $fmt($n->reversed_at) }}</span>@endif
                            </p>
                            @if ($n->outcome_reason)<p class="mt-1 text-sm">{{ $n->outcome_reason }}</p>@endif

                            @if ($n->outcome === PayHereNotification::OUTCOME_HELD && $n->status_code === 2)
                                <form method="post" action="{{ route('admin.billing.subscriptions.notifications.approve', $n) }}" class="mt-3 space-y-2">
                                    @csrf
                                    <x-forms.textarea name="note" rows="2" maxlength="500" required placeholder="How the payment was confirmed in the PayHere portal" />
                                    <x-forms.checkbox id="confirm_payment_{{ $n->id }}" name="confirm_payment_in_payhere" value="1" label="I confirmed this payment in the PayHere merchant portal" />
                                    <x-ui.button type="submit" size="sm">Approve and extend one month</x-ui.button>
                                </form>
                            @endif
                            @if (in_array($n->outcome, [PayHereNotification::OUTCOME_HELD, PayHereNotification::OUTCOME_DEFERRED], true))
                                <form method="post" action="{{ route('admin.billing.subscriptions.notifications.dismiss', $n) }}" class="mt-2 space-y-2">
                                    @csrf
                                    <x-forms.textarea name="note" rows="1" maxlength="500" required placeholder="Reason for dismissing" />
                                    <x-ui.button type="submit" variant="secondary" size="sm">Dismiss</x-ui.button>
                                </form>
                            @endif
                        </li>
                    @empty
                        <li class="text-helper">No notifications received yet.</li>
                    @endforelse
                </ol>
            </x-forms.form-section>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section title="Paid periods (billing owner)" description="Each verified payment creates exactly one period.">
                <ul class="space-y-2 text-sm">
                    @forelse ($periods as $period)
                        <li class="rounded-lg border border-border px-4 py-2">
                            {{ $fmt($period->current_period_starts_at) }} → {{ $fmt($period->current_period_ends_at) }}
                            · {{ $period->price_amount }} {{ $period->currency }}
                            · {{ str_replace('_', ' ', $period->metadata['payment_method'] ?? 'unknown') }}
                            · {{ str_replace('_', ' ', $period->metadata['period_rule'] ?? '—') }}
                            · {{ $period->status->value }}
                        </li>
                    @empty
                        <li class="text-helper">No paid periods.</li>
                    @endforelse
                </ul>
            </x-forms.form-section>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section title="Billing notifications" description="Outbox for this billing owner.">
                <ul class="space-y-2 text-sm">
                    @forelse ($billingNotifications as $bn)
                        <li class="rounded-lg border border-border px-4 py-2">
                            {{ $bn->subject }} · {{ $bn->audience }} · {{ $bn->statusLabel() }}
                            @if ($bn->last_error)<span class="text-helper block">{{ $bn->last_error }}</span>@endif
                        </li>
                    @empty
                        <li class="text-helper">No notifications.</li>
                    @endforelse
                </ul>
            </x-forms.form-section>
        </x-ui.card>

        @if (! empty($agreement->metadata))
            <x-ui.card>
                <x-forms.form-section title="Audit metadata" description="Admin resolutions and cancellation details.">
                    <pre class="overflow-x-auto text-xs">{{ json_encode($agreement->metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
                </x-forms.form-section>
            </x-ui.card>
        @endif
    </div>
</x-layout.admin>

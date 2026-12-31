@use('App\Domain\Billing\Enums\SubscriptionEnquiryStatus')

@php
    $tz = 'Asia/Colombo';
    $fmt = fn ($dt) => $dt ? $dt->timezone($tz)->format('Y-m-d H:i') : '—';
    $canVerify = $enquiry->status === SubscriptionEnquiryStatus::PaymentUnderReview || $canReverifyLegacy;
    $canActivate = $enquiry->status === SubscriptionEnquiryStatus::PaymentVerified && ! $canReverifyLegacy;
    $amountMatches = $enquiry->verified_amount !== null
        && $enquiry->verified_currency === $enquiry->currency
        && \App\Domain\Orders\Support\Money::compare((string) $enquiry->verified_amount, (string) $enquiry->quoted_amount) === 0;
    $linkedBusinessId = $enquiry->business_id ?? $enquiry->submitted_business_id;
@endphp

<x-layout.admin title="Enquiry {{ $enquiry->reference }}">
    <x-layout.page-header
        title="Enquiry {{ $enquiry->reference }}"
        description="{{ $enquiry->status->label() }}"
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Sales enquiries', 'href' => route('admin.billing.enquiries.index')],
            ['label' => $enquiry->reference],
        ]"
    >
        @unless ($enquiry->assigned_admin_user_id === auth()->id())
            <x-slot:secondaryActions>
                <form method="post" action="{{ route('admin.billing.enquiries.assign', $enquiry) }}">
                    @csrf
                    <x-ui.button type="submit" variant="secondary" size="sm">Assign to me</x-ui.button>
                </form>
            </x-slot:secondaryActions>
        @endunless
    </x-layout.page-header>

    <div class="space-y-6">
        @if (session('success'))
            <x-feedback.alert tone="success">{{ session('success') }}</x-feedback.alert>
        @endif
        @error('enquiry')
            <x-feedback.alert tone="danger">{{ $message }}</x-feedback.alert>
        @enderror

        <x-ui.card>
            <x-forms.form-section title="Enquiry" description="Submitted details. Price shown is the server-side quote at submission time.">
                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div><dt class="text-helper">Full name</dt><dd class="font-medium">{{ $enquiry->full_name }}</dd></div>
                    <div><dt class="text-helper">Business name</dt><dd class="font-medium">{{ $enquiry->business_name }}</dd></div>
                    <div><dt class="text-helper">Email</dt><dd class="font-medium break-all">{{ $enquiry->email }}</dd></div>
                    <div><dt class="text-helper">WhatsApp / contact</dt><dd class="font-medium">{{ $enquiry->contact_number }}</dd></div>
                    <div><dt class="text-helper">Plan</dt><dd class="font-medium">{{ $enquiry->plan_name }} ({{ $enquiry->plan_code }})</dd></div>
                    <div><dt class="text-helper">Quoted</dt><dd class="font-medium">{{ $enquiry->quoted_amount }} {{ $enquiry->currency }}</dd></div>
                    <div><dt class="text-helper">Received</dt><dd class="font-medium">{{ $fmt($enquiry->created_at) }}</dd></div>
                    <div><dt class="text-helper">Submitted by</dt><dd class="font-medium">{{ $enquiry->submittedBy?->name ?? 'Guest' }}</dd></div>
                    <div><dt class="text-helper">Submitted from workspace</dt><dd class="font-medium">{{ $enquiry->submittedBusiness?->name ?? '—' }}</dd></div>
                    <div><dt class="text-helper">Assigned to</dt><dd class="font-medium">{{ $enquiry->assignedAdmin?->name ?? '—' }}</dd></div>
                </dl>
                @if ($enquiry->estimated_requirements)
                    <div class="mt-4">
                        <p class="text-helper">Estimated requirements</p>
                        <p class="mt-1 whitespace-pre-line">{{ $enquiry->estimated_requirements }}</p>
                    </div>
                @endif
                @if ($enquiry->message)
                    <div class="mt-4">
                        <p class="text-helper">Message</p>
                        <p class="mt-1 whitespace-pre-line">{{ $enquiry->message }}</p>
                    </div>
                @endif
            </x-forms.form-section>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section title="Payment & activation" description="Manual bank transfer only. Verify funds in the bank account before marking payment verified.">
                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    <div><dt class="text-helper">Contacted</dt><dd class="font-medium">{{ $fmt($enquiry->contacted_at) }}</dd></div>
                    <div><dt class="text-helper">Bank details sent</dt><dd class="font-medium">{{ $fmt($enquiry->bank_transfer_requested_at) }}</dd></div>
                    <div><dt class="text-helper">Evidence received</dt><dd class="font-medium">{{ $fmt($enquiry->payment_evidence_received_at) }}</dd></div>
                    <div>
                        <dt class="text-helper">Customer slip</dt>
                        <dd class="font-medium break-all" data-testid="enquiry-slip">
                            @if ($enquiry->evidence_path)
                                <a class="underline" href="{{ route('admin.billing.enquiries.slip', $enquiry) }}">Download {{ $enquiry->evidence_original_name }}</a>
                            @else
                                —
                            @endif
                        </dd>
                    </div>
                    <div><dt class="text-helper">Reference given by customer</dt><dd class="font-medium break-all">{{ $enquiry->customer_reference ?? '—' }}</dd></div>
                    <div><dt class="text-helper">Last message to customer</dt><dd class="font-medium whitespace-pre-line">{{ $enquiry->customer_message ?? '—' }}</dd></div>
                    <div>
                        <dt class="text-helper">Payment verified</dt>
                        <dd class="font-medium">
                            {{ $fmt($enquiry->payment_verified_at) }}
                            @if ($enquiry->paymentVerifiedBy) by {{ $enquiry->paymentVerifiedBy->name }} @endif
                        </dd>
                    </div>
                    <div><dt class="text-helper">Bank reference</dt><dd class="font-medium">{{ $enquiry->payment_reference ?? '—' }}</dd></div>
                    <div><dt class="text-helper">Payment method</dt><dd class="font-medium">Manual bank transfer</dd></div>
                    <div><dt class="text-helper">Expected amount</dt><dd class="font-medium" data-testid="enquiry-expected-amount">{{ $enquiry->quoted_amount }} {{ $enquiry->currency }}</dd></div>
                    <div>
                        <dt class="text-helper">Verified amount received</dt>
                        <dd class="font-medium" data-testid="enquiry-verified-amount">
                            @if ($enquiry->verified_amount !== null)
                                {{ $enquiry->verified_amount }} {{ $enquiry->verified_currency }}
                                @if ($amountMatches) <span class="text-success">(matches quote)</span> @else <span class="text-danger">(does not match quote)</span> @endif
                            @else
                                —
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-helper">Activated</dt>
                        <dd class="font-medium">
                            {{ $fmt($enquiry->activated_at) }}
                            @if ($enquiry->activatedBy) by {{ $enquiry->activatedBy->name }} @endif
                        </dd>
                    </div>
                    <div>
                        <dt class="text-helper">Linked business</dt>
                        <dd class="font-medium">
                            {{ $enquiry->business?->name ?? '—' }}
                            @if ($enquiry->business && ! $enquiry->business->is_active) (inactive) @endif
                        </dd>
                    </div>
                </dl>
            </x-forms.form-section>
        </x-ui.card>

        @unless ($enquiry->status->isTerminal())
            <x-ui.card>
                <x-forms.form-section title="Link business" description="The tenant business that receives the subscription on activation. Check the billing owner before linking.">
                    @if ($linkReview !== null)
                        <dl class="mb-4 grid gap-4 sm:grid-cols-2" data-testid="enquiry-link-review">
                            <div>
                                <dt class="text-helper">Current business billing owner</dt>
                                <dd class="font-medium break-all">
                                    {{ $linkReview['owner']?->name ?? 'Unknown' }}
                                    @if ($linkReview['owner']) &lt;{{ $linkReview['owner']->email }}&gt; @endif
                                </dd>
                            </div>
                            <div><dt class="text-helper">Enquiry email</dt><dd class="font-medium break-all">{{ $enquiry->email }}</dd></div>
                        </dl>
                        @foreach ($linkReview['mismatch_reasons'] as $reason)
                            <x-feedback.alert tone="warning" class="mb-2">{{ $reason }}</x-feedback.alert>
                        @endforeach
                    @endif
                    <form method="post" action="{{ route('admin.billing.enquiries.business', $enquiry) }}" class="flex flex-wrap items-end gap-3">
                        @csrf
                        <x-forms.checkbox
                            id="confirm_mismatch"
                            name="confirm_mismatch"
                            value="1"
                            label="I confirmed this business belongs to the enquiring customer, even if the owner or workspace differs"
                        />
                        <x-forms.form-field label="Business" htmlFor="business_id" :error="$errors->first('business_id')">
                            <x-forms.select id="business_id" name="business_id" required :invalid="$errors->has('business_id')">
                                <option value="">Select a business</option>
                                @foreach ($businesses as $business)
                                    <option value="{{ $business->id }}" @selected((string) old('business_id', $linkedBusinessId) === (string) $business->id)>
                                        {{ $business->name }} @unless ($business->is_active)(inactive)@endunless
                                    </option>
                                @endforeach
                            </x-forms.select>
                        </x-forms.form-field>
                        <x-ui.button type="submit" variant="secondary">Link business</x-ui.button>
                    </form>
                </x-forms.form-section>
            </x-ui.card>
        @endunless

        @if (count($manualTargets) > 0)
            <x-ui.card>
                <x-forms.form-section title="Update status" description="Record follow-up progress. Payment verification and activation have their own steps below.">
                    <form method="post" action="{{ route('admin.billing.enquiries.status', $enquiry) }}" class="space-y-4">
                        @csrf
                        <x-forms.form-field label="New status" htmlFor="status" required :error="$errors->first('status')">
                            <x-forms.select id="status" name="status" required :invalid="$errors->has('status')">
                                @foreach ($manualTargets as $target)
                                    <option value="{{ $target->value }}">{{ $target->label() }}</option>
                                @endforeach
                            </x-forms.select>
                        </x-forms.form-field>
                        <x-forms.form-field label="Message to the customer (they will see this, for example why a slip was rejected)" htmlFor="customer_message" :error="$errors->first('customer_message')">
                            <x-forms.textarea id="customer_message" name="customer_message" rows="2" maxlength="500" />
                        </x-forms.form-field>
                        <x-forms.form-field label="Internal note (optional)" htmlFor="status_note" :error="$errors->first('note')">
                            <x-forms.textarea id="status_note" name="note" rows="2" maxlength="2000" />
                        </x-forms.form-field>
                        <x-ui.button type="submit" variant="secondary">Update status</x-ui.button>
                    </form>
                </x-forms.form-section>
            </x-ui.card>
        @endif

        @if ($canVerify)
            <x-ui.card>
                <x-forms.form-section title="Verify payment" description="Only after confirming the funds arrived in the business bank account. Customer-supplied receipts alone are not proof of payment. The amount received must equal the quote exactly; under- and overpayments are rejected.">
                    @if ($canReverifyLegacy)
                        <x-feedback.alert tone="warning" class="mb-4">This enquiry was verified before the received amount was recorded. Re-verify with the exact amount received before activating.</x-feedback.alert>
                    @endif
                    <form method="post" action="{{ route('admin.billing.enquiries.verify-payment', $enquiry) }}" class="space-y-4">
                        @csrf
                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-forms.form-field label="Amount received (expected {{ $enquiry->quoted_amount }})" htmlFor="received_amount" required :error="$errors->first('received_amount')">
                                <x-forms.input id="received_amount" name="received_amount" required inputmode="decimal" maxlength="13" value="{{ old('received_amount') }}" :invalid="$errors->has('received_amount')" />
                            </x-forms.form-field>
                            <x-forms.form-field label="Currency received" htmlFor="received_currency" required :error="$errors->first('received_currency')">
                                <x-forms.input id="received_currency" name="received_currency" required maxlength="3" value="{{ old('received_currency', $enquiry->currency) }}" :invalid="$errors->has('received_currency')" />
                            </x-forms.form-field>
                        </div>
                        <x-forms.form-field label="Bank transaction reference" htmlFor="bank_reference" required :error="$errors->first('bank_reference')">
                            <x-forms.input id="bank_reference" name="bank_reference" required maxlength="120" value="{{ old('bank_reference') }}" :invalid="$errors->has('bank_reference')" />
                        </x-forms.form-field>
                        <x-forms.form-field label="Note (optional)" htmlFor="verify_note" :error="$errors->first('note')">
                            <x-forms.textarea id="verify_note" name="note" rows="2" maxlength="2000" />
                        </x-forms.form-field>
                        <x-forms.checkbox
                            id="confirm_funds_received"
                            name="confirm_funds_received"
                            value="1"
                            label="I confirmed the funds were received in the bank account"
                            :invalid="$errors->has('confirm_funds_received')"
                        />
                        @error('confirm_funds_received') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                        <x-ui.button type="submit">Mark payment verified</x-ui.button>
                    </form>
                </x-forms.form-section>
            </x-ui.card>
        @endif

        @if ($canActivate)
            <x-ui.card>
                <x-forms.form-section title="Activate subscription" description="Starts one paid period for the linked business and allocates welcome credits once. Safe to retry.">
                    <form method="post" action="{{ route('admin.billing.enquiries.activate', $enquiry) }}" class="space-y-4">
                        @csrf
                        @if ($linkedBusinessId === null)
                            <x-feedback.alert tone="warning">Link a business before activating.</x-feedback.alert>
                        @endif
                        <x-forms.checkbox
                            id="confirm_activation"
                            name="confirm_activation"
                            value="1"
                            label="Activate the paid subscription period for the linked business"
                            :invalid="$errors->has('confirm_activation')"
                        />
                        @error('confirm_activation') <p class="text-sm text-danger">{{ $message }}</p> @enderror
                        <x-ui.button type="submit">Activate subscription</x-ui.button>
                    </form>
                </x-forms.form-section>
            </x-ui.card>
        @endif

        <x-ui.card>
            <x-forms.form-section title="Notes & history" description="Append-only audit trail of this enquiry.">
                <form method="post" action="{{ route('admin.billing.enquiries.notes', $enquiry) }}" class="mb-6 space-y-3">
                    @csrf
                    <x-forms.form-field label="Add note" htmlFor="note_body" :error="$errors->first('note')">
                        <x-forms.textarea id="note_body" name="note" rows="2" maxlength="2000" required />
                    </x-forms.form-field>
                    <x-ui.button type="submit" variant="secondary" size="sm">Add note</x-ui.button>
                </form>

                <ol class="space-y-3">
                    @forelse ($enquiry->events as $event)
                        <li class="rounded-lg border border-border px-4 py-3">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="font-medium text-foreground">
                                    {{ str_replace('_', ' ', ucfirst($event->event_type)) }}
                                    @if ($event->to_status)
                                        <span class="text-helper">
                                            {{ $event->from_status ? (SubscriptionEnquiryStatus::tryFrom($event->from_status)?->label() ?? $event->from_status).' → ' : '' }}{{ SubscriptionEnquiryStatus::tryFrom($event->to_status)?->label() ?? $event->to_status }}
                                        </span>
                                    @endif
                                </span>
                                <span class="text-helper">{{ $event->actor?->name ?? 'Customer' }} · {{ $fmt($event->created_at) }}</span>
                            </div>
                            @if ($event->note)
                                <p class="mt-1 whitespace-pre-line text-sm">{{ $event->note }}</p>
                            @endif
                        </li>
                    @empty
                        <li class="text-helper">No history yet.</li>
                    @endforelse
                </ol>
            </x-forms.form-section>
        </x-ui.card>
    </div>
</x-layout.admin>

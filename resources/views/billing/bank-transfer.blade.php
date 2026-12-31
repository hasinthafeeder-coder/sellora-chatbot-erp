@use('App\Domain\Billing\Enums\SubscriptionEnquiryStatus')

@php
    $date = fn ($value, $format = 'Y-m-d') => $value?->timezone('Asia/Colombo')->format($format) ?? '—';
    $methods = [
        'manual_bank_transfer' => 'Bank transfer',
        'payhere_recurring' => 'Card (PayHere)',
    ];
@endphp

<x-layout.app title="Pay by bank transfer">
    <x-layout.content-container>
        <x-layout.page-header
            title="Pay by bank transfer"
            description="Start or renew your subscription. It is activated after we confirm the money in our bank account."
            :breadcrumbs="[
                ['label' => 'AI usage', 'href' => route('billing.usage')],
                ['label' => 'Bank transfer'],
            ]"
        />

        <div class="space-y-6">
            @if (session('success'))
                <x-feedback.alert tone="success">{{ session('success') }}</x-feedback.alert>
            @endif
            @error('transfer')
                <x-feedback.alert tone="danger">{{ $message }}</x-feedback.alert>
            @enderror

            <x-feedback.alert :tone="$subscriptionStatus['tone']" :title="$subscriptionStatus['label']">
                {{ $subscriptionStatus['description'] }}
                @if ($subscriptionStatus['paid_through'])
                    Paid through: {{ $date($subscriptionStatus['paid_through'], 'Y-m-d H:i') }} (Asia/Colombo).
                @endif
            </x-feedback.alert>

            @if ($subscriptionStatus['renewal_due'])
                <x-feedback.alert tone="warning" title="Renew soon" data-testid="renewal-due">
                    Automatic AI replies stop when your paid period ends. Renewing early does not lose any paid days.
                </x-feedback.alert>
            @endif

            @if ($openRequest === null && $blocker !== null)
                <x-feedback.alert tone="info" data-testid="bank-transfer-blocked">{{ $blocker }}</x-feedback.alert>
            @elseif ($openRequest === null)
                <x-ui.card>
                    <x-forms.form-section title="1. Create a payment request" description="You get the bank details and a reference to write on your transfer.">
                        <dl class="mb-4 grid gap-4 sm:grid-cols-2">
                            <div><dt class="text-helper">Plan</dt><dd class="font-medium">{{ $plan['product_name'] }}</dd></div>
                            <div><dt class="text-helper">Amount for one month</dt><dd class="font-medium">{{ $plan['display_amount'] }} {{ $plan['currency'] }}</dd></div>
                        </dl>
                        <form method="post" action="{{ route('billing.bank-transfer.store') }}" class="space-y-4">
                            @csrf
                            <x-forms.form-field label="WhatsApp or contact number" htmlFor="contact_number" required :error="$errors->first('contact_number')">
                                <x-forms.input id="contact_number" name="contact_number" required maxlength="40" autocomplete="tel" value="{{ old('contact_number') }}" :invalid="$errors->has('contact_number')" />
                            </x-forms.form-field>
                            <x-ui.button type="submit">Create payment request</x-ui.button>
                        </form>
                    </x-forms.form-section>
                </x-ui.card>
            @else
                <x-ui.card>
                    <x-forms.form-section title="Payment request {{ $openRequest->reference }}" description="{{ $openRequest->status->customerLabel() }}">
                        @if ($openRequest->customer_message)
                            <x-feedback.alert tone="warning" title="Message from our team" class="mb-4">
                                <span class="whitespace-pre-line">{{ $openRequest->customer_message }}</span>
                            </x-feedback.alert>
                        @endif

                        <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3" data-testid="bank-transfer-details">
                            <div><dt class="text-helper">Exact amount</dt><dd class="font-medium">{{ $openRequest->quoted_amount }} {{ $openRequest->currency }}</dd></div>
                            <div><dt class="text-helper">Write this reference on the transfer</dt><dd class="font-medium">{{ $openRequest->reference }}</dd></div>
                            @if ($bankDetails !== null)
                                <div><dt class="text-helper">Bank</dt><dd class="font-medium">{{ $bankDetails['bank_name'] }}</dd></div>
                                @if ($bankDetails['branch'] !== '')
                                    <div><dt class="text-helper">Branch</dt><dd class="font-medium">{{ $bankDetails['branch'] }}</dd></div>
                                @endif
                                <div><dt class="text-helper">Account name</dt><dd class="font-medium">{{ $bankDetails['account_name'] }}</dd></div>
                                <div><dt class="text-helper">Account number</dt><dd class="font-medium">{{ $bankDetails['account_number'] }}</dd></div>
                            @endif
                        </dl>

                        @if ($openRequest->status === SubscriptionEnquiryStatus::AwaitingBankTransfer)
                            <form method="post" action="{{ route('billing.bank-transfer.slip.store') }}" enctype="multipart/form-data" class="mt-6 space-y-4" data-testid="slip-form">
                                @csrf
                                <x-forms.form-field label="Bank slip (JPG, PNG or PDF, max 5 MB)" htmlFor="slip" required :error="$errors->first('slip')">
                                    <input
                                        type="file"
                                        name="slip"
                                        id="slip"
                                        accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                        required
                                        class="block w-full text-sm text-foreground"
                                    >
                                </x-forms.form-field>
                                <x-forms.form-field label="Bank transaction reference (optional)" htmlFor="customer_reference" :error="$errors->first('customer_reference')">
                                    <x-forms.input id="customer_reference" name="customer_reference" maxlength="120" value="{{ old('customer_reference') }}" :invalid="$errors->has('customer_reference')" />
                                </x-forms.form-field>
                                <x-ui.button type="submit">Send slip</x-ui.button>
                            </form>
                        @endif
                    </x-forms.form-section>
                </x-ui.card>
            @endif

            <x-ui.card>
                <x-forms.form-section title="Payment requests" description="Your latest bank-transfer requests.">
                    <x-tables.data-table :empty="$paymentRequests->isEmpty()" empty-title="No payment requests yet" empty-description="Requests you create appear here with their status.">
                        <x-tables.table>
                            <x-tables.table-header>
                                <x-tables.table-row>
                                    <x-tables.table-cell header>Date</x-tables.table-cell>
                                    <x-tables.table-cell header>Reference</x-tables.table-cell>
                                    <x-tables.table-cell header>Amount</x-tables.table-cell>
                                    <x-tables.table-cell header>Status</x-tables.table-cell>
                                    <x-tables.table-cell header>Slip</x-tables.table-cell>
                                </x-tables.table-row>
                            </x-tables.table-header>
                            <tbody>
                                @foreach ($paymentRequests as $paymentRequest)
                                    <x-tables.table-row>
                                        <x-tables.table-cell>{{ $date($paymentRequest->created_at) }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ $paymentRequest->reference }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ $paymentRequest->quoted_amount }} {{ $paymentRequest->currency }}</x-tables.table-cell>
                                        <x-tables.table-cell>
                                            {{ $paymentRequest->status->customerLabel() }}
                                            @if ($paymentRequest->customer_message)
                                                <p class="text-helper whitespace-pre-line">{{ $paymentRequest->customer_message }}</p>
                                            @endif
                                        </x-tables.table-cell>
                                        <x-tables.table-cell>
                                            @if ($paymentRequest->evidence_path)
                                                <a class="underline" href="{{ route('billing.bank-transfer.slip', $paymentRequest->id) }}">Download</a>
                                            @else
                                                —
                                            @endif
                                        </x-tables.table-cell>
                                    </x-tables.table-row>
                                @endforeach
                            </tbody>
                        </x-tables.table>
                    </x-tables.data-table>
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section title="Payment history" description="Confirmed subscription payments for all businesses on your billing account.">
                    <x-tables.data-table :empty="$payments->total() === 0" empty-title="No payments yet" empty-description="Confirmed payments appear here.">
                        <x-tables.table>
                            <x-tables.table-header>
                                <x-tables.table-row>
                                    <x-tables.table-cell header>Confirmed</x-tables.table-cell>
                                    <x-tables.table-cell header>Business</x-tables.table-cell>
                                    <x-tables.table-cell header>Amount</x-tables.table-cell>
                                    <x-tables.table-cell header>Method</x-tables.table-cell>
                                    <x-tables.table-cell header>Paid period</x-tables.table-cell>
                                </x-tables.table-row>
                            </x-tables.table-header>
                            <tbody data-testid="payment-history">
                                @foreach ($payments as $payment)
                                    @php($method = $payment->metadata['payment_method'] ?? null)
                                    <x-tables.table-row>
                                        <x-tables.table-cell>{{ $date($payment->created_at) }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ $payment->business?->name ?? '—' }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ $payment->price_amount }} {{ $payment->currency }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ $methods[$method] ?? ($method ? ucfirst(str_replace('_', ' ', $method)) : '—') }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ $date($payment->current_period_starts_at) }} to {{ $date($payment->current_period_ends_at) }}</x-tables.table-cell>
                                    </x-tables.table-row>
                                @endforeach
                            </tbody>
                        </x-tables.table>
                    </x-tables.data-table>
                    <div class="mt-4">{{ $payments->links() }}</div>
                </x-forms.form-section>
            </x-ui.card>
        </div>
    </x-layout.content-container>
</x-layout.app>

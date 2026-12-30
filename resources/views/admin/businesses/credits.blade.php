<x-layout.admin title="Add AI credits">
    <x-layout.page-header
        title="Add AI credits"
        description="For {{ $business->name }}. Add credits only after you have checked that the payment arrived."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Business Directory', 'href' => route('admin.businesses.index')],
            ['label' => $business->name, 'href' => route('admin.businesses.show', $business)],
            ['label' => 'Add AI credits'],
        ]"
    />

    <div class="space-y-6">
        @if (session('success'))
            <x-feedback.alert tone="success">{{ session('success') }}</x-feedback.alert>
        @endif
        @error('top_up')
            <x-feedback.alert tone="danger">{{ $message }}</x-feedback.alert>
        @enderror

        @if ($balance === null)
            <x-feedback.alert tone="warning" title="No billing owner">
                This business has no member yet, so credits cannot be added.
            </x-feedback.alert>
        @else
            <x-ui.card>
                <x-forms.form-section title="Current balance">
                    <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                        <div><dt class="text-helper">Available</dt><dd class="font-medium" data-testid="credits-available">{{ $balance['spendable'] }} LKR</dd></div>
                        <div><dt class="text-helper">Welcome</dt><dd class="font-medium">{{ $balance['welcome_remaining'] }} LKR</dd></div>
                        <div><dt class="text-helper">Renewal</dt><dd class="font-medium">{{ $balance['renewal_remaining'] }} LKR</dd></div>
                        <div><dt class="text-helper">Purchased</dt><dd class="font-medium">{{ $balance['purchased_remaining'] }} LKR</dd></div>
                    </dl>
                    @if ($sharedWith !== [])
                        <p class="text-helper mt-4">Shared with the same owner's other businesses: {{ implode(', ', $sharedWith) }}.</p>
                    @endif
                </x-forms.form-section>
            </x-ui.card>

            <form method="post" action="{{ route('admin.businesses.credits.store', $business) }}" class="space-y-6" data-testid="credit-top-up-form">
                @csrf
                <x-ui.card>
                    <x-forms.form-section
                        title="Verified payment"
                        description="LKR 1 paid adds 1 credit. Purchased credits expire after {{ (int) config('sellora.billing.purchased_credit_expiry_months', 3) }} months. AI also needs an active subscription."
                    >
                        <x-forms.form-field label="Amount (LKR)" htmlFor="amount" required :error="$errors->first('amount')">
                            <x-forms.input id="amount" name="amount" inputmode="decimal" required value="{{ old('amount') }}" :invalid="$errors->has('amount')" />
                        </x-forms.form-field>

                        <x-forms.form-field label="Payment reference" htmlFor="payment_reference" required :error="$errors->first('payment_reference')">
                            <x-forms.input id="payment_reference" name="payment_reference" maxlength="191" required value="{{ old('payment_reference') }}" :invalid="$errors->has('payment_reference')" />
                        </x-forms.form-field>

                        <x-forms.form-field label="Note" htmlFor="note" :error="$errors->first('note')">
                            <x-forms.input id="note" name="note" maxlength="255" value="{{ old('note') }}" :invalid="$errors->has('note')" />
                        </x-forms.form-field>

                        <x-forms.checkbox
                            id="payment_verified"
                            name="payment_verified"
                            value="1"
                            label="I checked that this payment was received"
                            :invalid="$errors->has('payment_verified')"
                        />
                        @error('payment_verified')
                            <p class="text-sm text-danger">{{ $message }}</p>
                        @enderror
                    </x-forms.form-section>
                </x-ui.card>

                <div class="flex flex-wrap items-center justify-end gap-2">
                    <x-ui.button variant="secondary" href="{{ route('admin.businesses.show', $business) }}">Cancel</x-ui.button>
                    <x-ui.button type="submit">Add credits</x-ui.button>
                </div>
            </form>
        @endif

        @if ($topUps->isNotEmpty())
            <x-ui.card>
                <x-forms.form-section title="Recent purchased credits">
                    <ul class="space-y-1 text-sm text-muted-foreground">
                        @foreach ($topUps as $topUp)
                            <li>
                                {{ $topUp->allocated_at?->timezone('Asia/Colombo')->format('Y-m-d H:i') }}:
                                {{ $topUp->original_amount }} LKR, reference {{ $topUp->purchase_reference }}
                            </li>
                        @endforeach
                    </ul>
                </x-forms.form-section>
            </x-ui.card>
        @endif
    </div>
</x-layout.admin>

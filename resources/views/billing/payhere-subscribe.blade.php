<x-layout.app title="Subscribe with card">
    <x-layout.content-container>
        <x-layout.page-header
            title="Subscribe with card (PayHere)"
            description="Monthly subscription charged automatically by PayHere until you cancel."
            :breadcrumbs="[
                ['label' => 'AI usage', 'href' => route('billing.usage')],
                ['label' => 'Subscribe with card'],
            ]"
        />

        <div class="space-y-6">
            @if ($sandbox)
                <x-feedback.alert tone="warning" title="PayHere sandbox mode">
                    This deployment uses the PayHere sandbox. No real card will be charged and sandbox payments do not represent real revenue.
                </x-feedback.alert>
            @endif

            @if (in_array($subscriptionStatus['state'], ['active'], true) && $subscriptionStatus['paid_through'])
                <x-feedback.alert tone="info" title="You already have paid access">
                    Your current paid period runs until {{ $subscriptionStatus['paid_through']->timezone('Asia/Colombo')->format('Y-m-d H:i') }} (Asia/Colombo).
                    The first card payment adds one month starting from the end of your current period, so no paid time is lost.
                </x-feedback.alert>
            @endif

            <x-ui.card>
                <x-forms.form-section title="Plan" description="Price is set by Sellora on the server and cannot be changed here.">
                    <dl class="grid gap-4 sm:grid-cols-3">
                        <div><dt class="text-helper">Plan</dt><dd class="font-medium">{{ $plan['product_name'] }}</dd></div>
                        <div><dt class="text-helper">Amount</dt><dd class="font-medium" data-testid="payhere-plan-amount">{{ $plan['display_amount'] }} {{ $plan['currency'] }} / month</dd></div>
                        <div><dt class="text-helper">Billing</dt><dd class="font-medium">Charged monthly by PayHere until cancelled</dd></div>
                    </dl>
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section
                    title="Billing details for PayHere"
                    description="PayHere requires these details for card payments. Sellora forwards them to PayHere and does not store them. Your card details are entered on PayHere's page and never reach Sellora."
                >
                    <form method="POST" action="{{ route('billing.payhere.start') }}" class="space-y-4">
                        @csrf
                        <div class="grid gap-4 sm:grid-cols-2">
                            <x-forms.form-field label="First name" htmlFor="first_name" required :error="$errors->first('first_name')">
                                <x-forms.input id="first_name" name="first_name" required maxlength="50" autocomplete="given-name" value="{{ old('first_name', $prefill['first_name']) }}" :invalid="$errors->has('first_name')" />
                            </x-forms.form-field>
                            <x-forms.form-field label="Last name" htmlFor="last_name" required :error="$errors->first('last_name')">
                                <x-forms.input id="last_name" name="last_name" required maxlength="50" autocomplete="family-name" value="{{ old('last_name', $prefill['last_name']) }}" :invalid="$errors->has('last_name')" />
                            </x-forms.form-field>
                            <x-forms.form-field label="Phone" htmlFor="phone" required :error="$errors->first('phone')">
                                <x-forms.input id="phone" name="phone" required maxlength="20" autocomplete="tel" value="{{ old('phone') }}" :invalid="$errors->has('phone')" />
                            </x-forms.form-field>
                            <x-forms.form-field label="City" htmlFor="city" required :error="$errors->first('city')">
                                <x-forms.input id="city" name="city" required maxlength="50" autocomplete="address-level2" value="{{ old('city') }}" :invalid="$errors->has('city')" />
                            </x-forms.form-field>
                        </div>
                        <x-forms.form-field label="Address" htmlFor="address" required :error="$errors->first('address')">
                            <x-forms.input id="address" name="address" required maxlength="100" autocomplete="street-address" value="{{ old('address') }}" :invalid="$errors->has('address')" />
                        </x-forms.form-field>

                        <ul class="list-disc space-y-1 pl-5 text-sm text-muted-foreground">
                            <li>PayHere charges {{ $plan['display_amount'] }} {{ $plan['currency'] }} now and then once every month.</li>
                            <li>Your subscription activates only after PayHere sends Sellora a verified payment confirmation.</li>
                            <li>Each successful payment extends your subscription by one month. Failed renewals do not extend access.</li>
                            <li>You can cancel automatic renewal from the billing page at any time; access continues until the end of the paid period.</li>
                        </ul>

                        <x-forms.checkbox
                            id="accept_recurring_terms"
                            name="accept_recurring_terms"
                            value="1"
                            label="I authorize PayHere to charge my card monthly for this subscription until I cancel, and I accept the Terms of Service."
                            :invalid="$errors->has('accept_recurring_terms')"
                        />
                        @error('accept_recurring_terms') <p class="text-sm text-danger">{{ $message }}</p> @enderror

                        <div class="flex flex-wrap gap-3">
                            <x-ui.button type="submit">Continue to PayHere</x-ui.button>
                            <x-ui.button :href="route('billing.usage')" variant="secondary">Back</x-ui.button>
                        </div>
                    </form>
                </x-forms.form-section>
            </x-ui.card>
        </div>
    </x-layout.content-container>
</x-layout.app>

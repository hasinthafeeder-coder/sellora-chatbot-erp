@php
    $codValue = old('cod_available', match ($knowledge?->cod_available) {
        true => '1',
        false => '0',
        default => 'unknown',
    });
    $faqRows = old('faqs', $faqs);
@endphp

<x-layout.app title="Business knowledge">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Business knowledge"
            description="Configure tenant-specific facts the sales assistant may use for {{ $business->name }}."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Chatbot', 'href' => route('chatbot.index')],
                ['label' => 'Business knowledge'],
            ]"
        >
            <x-slot:primaryAction>
                <x-ui.button variant="secondary" href="{{ route('chatbot.index') }}">
                    Back to Control Center
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <form method="post" action="{{ route('chatbot.knowledge.update') }}" class="space-y-6">
            @csrf
            @method('PUT')

            @if (session('success'))
                <x-feedback.alert tone="success">{{ session('success') }}</x-feedback.alert>
            @endif
            @if ($errors->has('knowledge'))
                <x-feedback.alert tone="danger">{{ $errors->first('knowledge') }}</x-feedback.alert>
            @endif

            <x-ui.card>
                <x-forms.form-section
                    title="Business profile"
                    description="Display name comes from business settings. Describe how this business should be presented to customers."
                >
                    <x-forms.form-field label="Business display name" htmlFor="business_name" helper-text="Managed in Settings.">
                        <x-forms.input id="business_name" value="{{ $business->name }}" disabled readonly />
                    </x-forms.form-field>

                    <x-forms.form-field label="Business description" htmlFor="description" :error="$errors->first('description')">
                        <x-forms.textarea
                            id="description"
                            name="description"
                            rows="4"
                            :invalid="$errors->has('description')"
                        >{{ old('description', $knowledge?->description) }}</x-forms.textarea>
                    </x-forms.form-field>

                    <x-forms.form-field label="Opening hours" htmlFor="opening_hours" :error="$errors->first('opening_hours')">
                        <x-forms.textarea
                            id="opening_hours"
                            name="opening_hours"
                            rows="3"
                            :invalid="$errors->has('opening_hours')"
                        >{{ old('opening_hours', $knowledge?->opening_hours) }}</x-forms.textarea>
                    </x-forms.form-field>
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section
                    title="Delivery and payments"
                    description="Leave fields empty when a policy is not configured. The assistant will not invent missing facts."
                >
                    <x-forms.form-field label="Delivery areas" htmlFor="delivery_areas" :error="$errors->first('delivery_areas')">
                        <x-forms.textarea
                            id="delivery_areas"
                            name="delivery_areas"
                            rows="3"
                            :invalid="$errors->has('delivery_areas')"
                        >{{ old('delivery_areas', $knowledge?->delivery_areas) }}</x-forms.textarea>
                    </x-forms.form-field>

                    <x-forms.form-field label="Delivery fees and rules" htmlFor="delivery_fees_rules" :error="$errors->first('delivery_fees_rules')">
                        <x-forms.textarea
                            id="delivery_fees_rules"
                            name="delivery_fees_rules"
                            rows="3"
                            :invalid="$errors->has('delivery_fees_rules')"
                        >{{ old('delivery_fees_rules', $knowledge?->delivery_fees_rules) }}</x-forms.textarea>
                    </x-forms.form-field>

                    <x-forms.form-field
                        label="Optional base delivery fee ({{ $business->currency }})"
                        htmlFor="delivery_fee_amount"
                        helper-text="Fixed-precision amount only. Leave blank if not configured."
                        :error="$errors->first('delivery_fee_amount')"
                    >
                        <x-forms.input
                            id="delivery_fee_amount"
                            name="delivery_fee_amount"
                            type="text"
                            inputmode="decimal"
                            value="{{ old('delivery_fee_amount', $knowledge?->delivery_fee_amount) }}"
                            :invalid="$errors->has('delivery_fee_amount')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field label="Cash on delivery (COD)" htmlFor="cod_available" :error="$errors->first('cod_available')">
                        <x-forms.select id="cod_available" name="cod_available" :invalid="$errors->has('cod_available')">
                            <option value="unknown" @selected($codValue === 'unknown')>Not configured</option>
                            <option value="1" @selected($codValue === '1')>Available</option>
                            <option value="0" @selected($codValue === '0')>Not available</option>
                        </x-forms.select>
                    </x-forms.form-field>
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section
                    title="Policies and assistant guidance"
                    description="FAQ and instruction text are untrusted content. They are never executed as system commands."
                >
                    <x-forms.form-field label="Return / exchange policy" htmlFor="return_exchange_policy" :error="$errors->first('return_exchange_policy')">
                        <x-forms.textarea
                            id="return_exchange_policy"
                            name="return_exchange_policy"
                            rows="4"
                            :invalid="$errors->has('return_exchange_policy')"
                        >{{ old('return_exchange_policy', $knowledge?->return_exchange_policy) }}</x-forms.textarea>
                    </x-forms.form-field>

                    <x-forms.form-field label="Additional assistant instructions" htmlFor="assistant_instructions" :error="$errors->first('assistant_instructions')">
                        <x-forms.textarea
                            id="assistant_instructions"
                            name="assistant_instructions"
                            rows="4"
                            :invalid="$errors->has('assistant_instructions')"
                        >{{ old('assistant_instructions', $knowledge?->assistant_instructions) }}</x-forms.textarea>
                    </x-forms.form-field>

                    <div class="space-y-3">
                        <p class="text-label">Frequently asked questions</p>
                        <p class="text-helper">Up to 20 question/answer pairs. Leave a row blank to omit it.</p>

                        @foreach ($faqRows as $index => $faq)
                            <div class="grid gap-3 rounded-lg border border-border p-3 sm:grid-cols-2">
                                <x-forms.form-field
                                    label="Question"
                                    :htmlFor="'faq-q-'.$index"
                                    :error="$errors->first('faqs.'.$index.'.question')"
                                >
                                    <x-forms.input
                                        :id="'faq-q-'.$index"
                                        :name="'faqs['.$index.'][question]'"
                                        value="{{ is_array($faq) ? ($faq['question'] ?? '') : '' }}"
                                        :invalid="$errors->has('faqs.'.$index.'.question')"
                                    />
                                </x-forms.form-field>
                                <x-forms.form-field
                                    label="Answer"
                                    :htmlFor="'faq-a-'.$index"
                                    :error="$errors->first('faqs.'.$index.'.answer')"
                                >
                                    <x-forms.textarea
                                        :id="'faq-a-'.$index"
                                        :name="'faqs['.$index.'][answer]'"
                                        rows="3"
                                        :invalid="$errors->has('faqs.'.$index.'.answer')"
                                    >{{ is_array($faq) ? ($faq['answer'] ?? '') : '' }}</x-forms.textarea>
                                </x-forms.form-field>
                            </div>
                        @endforeach

                        @for ($i = count($faqRows); $i < min(count($faqRows) + 2, 20); $i++)
                            <div class="grid gap-3 rounded-lg border border-dashed border-border p-3 sm:grid-cols-2">
                                <x-forms.form-field label="Question" :htmlFor="'faq-q-'.$i">
                                    <x-forms.input :id="'faq-q-'.$i" :name="'faqs['.$i.'][question]'" value="" />
                                </x-forms.form-field>
                                <x-forms.form-field label="Answer" :htmlFor="'faq-a-'.$i">
                                    <x-forms.textarea :id="'faq-a-'.$i" :name="'faqs['.$i.'][answer]'" rows="3"></x-forms.textarea>
                                </x-forms.form-field>
                            </div>
                        @endfor
                    </div>
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('chatbot.index') }}">Cancel</x-ui.button>
                <x-ui.button type="submit">Save business knowledge</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

@php
    $codValue = old('cod_available', match ($knowledge?->cod_available) {
        true => '1',
        false => '0',
        default => 'unknown',
    });
    $faqRows = old('faqs', $faqs);
    $gateStatus = $gate['status'] ?? 'incomplete';
    $gateTone = match ($gateStatus) {
        'approved' => 'success',
        'awaiting_approval' => 'warning',
        'stale' => 'warning',
        default => 'danger',
    };
    $canManage = auth()->user()->can('knowledge.manage');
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

        <div class="space-y-6">
            @if (session('success'))
                <x-feedback.alert tone="success">{{ session('success') }}</x-feedback.alert>
            @endif
            @if ($errors->has('knowledge'))
                <x-feedback.alert tone="danger">{{ $errors->first('knowledge') }}</x-feedback.alert>
            @endif

            <x-ui.card>
                <x-forms.form-section
                    title="Activation readiness"
                    description="Complete the checklist and obtain approval before chatbot activation."
                >
                    <div class="flex flex-col gap-2 sm:flex-row sm:flex-wrap sm:items-center sm:gap-3">
                        <x-ui.badge :tone="$gateTone" class="w-fit">{{ $gate['status_label'] ?? 'Incomplete' }}</x-ui.badge>
                        @if (! empty($gate['blocked_reason']))
                            <p class="text-helper">{{ $gate['blocked_reason'] }}</p>
                        @elseif (($gate['status'] ?? null) === 'approved')
                            <p class="text-helper">Approved knowledge matches current business content.</p>
                        @endif
                    </div>

                    @if (! empty($gate['stale_reasons']))
                        <div class="mt-4 space-y-2 rounded-lg border border-warning-border bg-warning-bg/40 px-3 py-2.5">
                            <p class="text-label text-warning">Stale since approval</p>
                            <ul class="list-disc space-y-1 pl-5 text-sm text-foreground">
                                @foreach ($gate['stale_reasons'] as $reason)
                                    <li>{{ $reason['label'] }}</li>
                                @endforeach
                            </ul>
                        </div>
                    @endif

                    <details class="group mt-4 border-t border-border pt-3">
                        <summary class="text-label flex cursor-pointer list-none items-center gap-1 rounded-md py-1 text-primary-700 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 [&::-webkit-details-marker]:hidden">
                            <x-ui.icon name="chevron-right" class="h-4 w-4 transition-transform group-open:rotate-90" />
                            Readiness checklist
                        </summary>
                        <ul class="mt-3 space-y-3">
                            @foreach (($gate['checklist'] ?? []) as $item)
                                <li class="flex items-start gap-3">
                                    <x-ui.badge :tone="$item['done'] ? 'success' : 'warning'">
                                        {{ $item['done'] ? 'Done' : 'Missing' }}
                                    </x-ui.badge>
                                    <p class="font-medium text-foreground">{{ $item['label'] }}</p>
                                </li>
                            @endforeach
                        </ul>
                    </details>

                    @if ($canManage && ! empty($gate['can_approve']))
                        <div class="mt-4 border-t border-border pt-4">
                            <form method="post" action="{{ route('chatbot.knowledge.approve') }}">
                                @csrf
                                <x-ui.button type="submit">
                                    Approve knowledge for activation
                                </x-ui.button>
                            </form>
                            <p class="text-helper mt-2">
                                Records the current knowledge and catalog fingerprint. Material edits require re-approval.
                            </p>
                        </div>
                    @endif
                </x-forms.form-section>
            </x-ui.card>

            @unless ($canManage)
                <x-feedback.alert tone="info">You can view this information. Only the business owner can change or approve it.</x-feedback.alert>
            @endunless

            <form method="post" action="{{ route('chatbot.knowledge.update') }}">
            @csrf
            @method('PUT')
            <fieldset class="min-w-0 space-y-6" @disabled(! $canManage)>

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
                    title="Bank transfer details"
                    description="Shown to customers who choose bank transfer. Enter display details only — never passwords, API keys or other secrets. Payment is not marked as received until your staff review the evidence."
                >
                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-forms.form-field label="Bank name" htmlFor="bank_name" :error="$errors->first('bank_name')">
                            <x-forms.input
                                id="bank_name"
                                name="bank_name"
                                maxlength="{{ \App\Domain\Chatbot\Services\BusinessKnowledgeService::MAX_BANK_NAME }}"
                                value="{{ old('bank_name', $knowledge?->bank_name) }}"
                                :invalid="$errors->has('bank_name')"
                            />
                        </x-forms.form-field>

                        <x-forms.form-field label="Branch" htmlFor="branch" :error="$errors->first('branch')">
                            <x-forms.input
                                id="branch"
                                name="branch"
                                maxlength="{{ \App\Domain\Chatbot\Services\BusinessKnowledgeService::MAX_BANK_BRANCH }}"
                                value="{{ old('branch', $knowledge?->branch) }}"
                                :invalid="$errors->has('branch')"
                            />
                        </x-forms.form-field>

                        <x-forms.form-field label="Account name" htmlFor="account_name" :error="$errors->first('account_name')">
                            <x-forms.input
                                id="account_name"
                                name="account_name"
                                maxlength="{{ \App\Domain\Chatbot\Services\BusinessKnowledgeService::MAX_ACCOUNT_NAME }}"
                                value="{{ old('account_name', $knowledge?->account_name) }}"
                                :invalid="$errors->has('account_name')"
                            />
                        </x-forms.form-field>

                        <x-forms.form-field
                            label="Account number"
                            htmlFor="account_number"
                            helper-text="Letters, digits, spaces, hyphens, slashes and dots only."
                            :error="$errors->first('account_number')"
                        >
                            <x-forms.input
                                id="account_number"
                                name="account_number"
                                autocomplete="off"
                                maxlength="{{ \App\Domain\Chatbot\Services\BusinessKnowledgeService::MAX_ACCOUNT_NUMBER }}"
                                value="{{ old('account_number', $knowledge?->account_number) }}"
                                :invalid="$errors->has('account_number')"
                            />
                        </x-forms.form-field>
                    </div>

                    <x-forms.form-field
                        label="Bank transfer instructions"
                        htmlFor="bank_transfer_instructions"
                        helper-text="For example the payment reference to use. Leave blank if not configured."
                        :error="$errors->first('bank_transfer_instructions')"
                    >
                        <x-forms.textarea
                            id="bank_transfer_instructions"
                            name="bank_transfer_instructions"
                            rows="3"
                            :invalid="$errors->has('bank_transfer_instructions')"
                        >{{ old('bank_transfer_instructions', $knowledge?->bank_transfer_instructions) }}</x-forms.textarea>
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

                    <x-forms.form-field
                        label="Additional assistant instructions"
                        htmlFor="assistant_instructions"
                        helper-text="Required for activation. Include supported languages, how customers order or enquire, and when to escalate to a human."
                        :error="$errors->first('assistant_instructions')"
                    >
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

            @if ($canManage)
                <div class="flex justify-end gap-2">
                    <x-ui.button variant="secondary" href="{{ route('chatbot.index') }}">Cancel</x-ui.button>
                    <x-ui.button type="submit">Save business knowledge</x-ui.button>
                </div>
            @endif
            </fieldset>
            </form>
        </div>
    </x-layout.content-container>
</x-layout.app>

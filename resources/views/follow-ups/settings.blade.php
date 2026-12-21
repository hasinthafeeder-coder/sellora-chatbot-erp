<x-layout.app title="Follow-ups">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Abandoned conversation follow-ups"
            description="Schedule safe recovery messages when customers stop responding. Templates must not invent scarcity or discounts."
            :breadcrumbs="[
                ['label' => 'Chatbot', 'href' => route('chatbot.index')],
                ['label' => 'Follow-ups'],
            ]"
        />

        <x-feedback.alert tone="info" class="mb-6" title="Messaging policy">
            Follow-ups only send when the conversation is still AI-handling, the customer has not opted out, and no open order exists (when cancel-on-order is enabled). External delivery requires <code>SELLORA_ORDER_LIFECYCLE_OUTBOUND_ENABLED=true</code>, a connected outbound-ready channel, and an open Meta messaging window (or an approved template). Delivery truth is the message provider status — never assumed from scheduling alone.
        </x-feedback.alert>

        <form method="post" action="{{ route('follow-ups.settings.update') }}" class="space-y-8">
            @csrf
            @method('PUT')

            <x-ui.card>
                <x-forms.form-section title="Automation">
                    <div class="space-y-4 p-4">
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" name="is_enabled" value="1" @checked(old('is_enabled', $setting->is_enabled)) />
                            Enable follow-ups
                        </label>
                        <label class="flex items-center gap-2 text-sm">
                            <input type="checkbox" name="cancel_on_order" value="1" @checked(old('cancel_on_order', $setting->cancel_on_order)) />
                            Cancel when an order is created for the conversation
                        </label>
                        <div class="grid gap-4 sm:grid-cols-2">
                            <div>
                                <label for="delay_minutes" class="text-label">Delay (minutes)</label>
                                <x-forms.input id="delay_minutes" type="number" name="delay_minutes" :value="old('delay_minutes', $setting->delay_minutes)" min="15" max="10080" />
                            </div>
                            <div>
                                <label for="max_follow_ups" class="text-label">Max follow-ups</label>
                                <x-forms.input id="max_follow_ups" type="number" name="max_follow_ups" :value="old('max_follow_ups', $setting->max_follow_ups)" min="1" max="3" />
                            </div>
                            <div>
                                <label for="working_hours_start" class="text-label">Working hours start</label>
                                <x-forms.input id="working_hours_start" type="text" name="working_hours_start" :value="old('working_hours_start', $setting->working_hours_start)" placeholder="09:00" />
                            </div>
                            <div>
                                <label for="working_hours_end" class="text-label">Working hours end</label>
                                <x-forms.input id="working_hours_end" type="text" name="working_hours_end" :value="old('working_hours_end', $setting->working_hours_end)" placeholder="18:00" />
                            </div>
                        </div>
                        <div>
                            <label for="message_template" class="text-label">Message template</label>
                            <textarea id="message_template" name="message_template" rows="4" class="w-full rounded-md border border-border bg-background px-3 py-2 text-sm">{{ old('message_template', $setting->message_template) }}</textarea>
                            @error('message_template')
                                <p class="mt-1 text-sm text-danger" role="alert">{{ $message }}</p>
                            @enderror
                        </div>
                    </div>
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('chatbot.index') }}">Back</x-ui.button>
                <x-ui.button type="submit">Save follow-up settings</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

<x-layout.app title="Settings">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Settings"
            description="View and update your active business profile."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Settings'],
            ]"
        />

        <form method="post" action="{{ route('settings.update') }}" class="space-y-6">
            @csrf
            @method('PUT')

            <x-ui.card>
                <x-forms.form-section
                    title="Business profile"
                    description="Only the business name can be updated here. Slug, currency, timezone, and activation are fixed for this workspace."
                >
                    <x-forms.form-field label="Business name" htmlFor="name" required :error="$errors->first('name')">
                        <x-forms.input
                            id="name"
                            name="name"
                            value="{{ old('name', $business->name) }}"
                            required
                            autofocus
                            :invalid="$errors->has('name')"
                        />
                    </x-forms.form-field>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-forms.form-field
                            label="Slug"
                            htmlFor="slug"
                            helper-text="Permanent; cannot be changed."
                        >
                            <x-forms.input
                                id="slug"
                                value="{{ $business->slug }}"
                                disabled
                                readonly
                            />
                        </x-forms.form-field>

                        <x-forms.form-field
                            label="Currency"
                            htmlFor="currency"
                            helper-text="Set at business creation."
                        >
                            <x-forms.input
                                id="currency"
                                value="{{ $business->currency }}"
                                disabled
                                readonly
                            />
                        </x-forms.form-field>
                    </div>

                    <div class="grid gap-4 sm:grid-cols-2">
                        <x-forms.form-field
                            label="Timezone"
                            htmlFor="timezone"
                            helper-text="Set at business creation."
                        >
                            <x-forms.input
                                id="timezone"
                                value="{{ $business->timezone }}"
                                disabled
                                readonly
                            />
                        </x-forms.form-field>

                        <div class="space-y-1.5">
                            <p class="text-label">Activation status</p>
                            <p class="text-helper">Managed by platform administrators.</p>
                            @if ($business->is_active)
                                <x-ui.badge tone="success">Active</x-ui.badge>
                            @else
                                <x-ui.badge tone="neutral">Inactive</x-ui.badge>
                            @endif
                        </div>
                    </div>
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('dashboard') }}">Cancel</x-ui.button>
                <x-ui.button type="submit">Save changes</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

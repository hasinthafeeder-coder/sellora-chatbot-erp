<x-layout.app title="Create business">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Create business"
            description="Start a new business workspace. You will become an active member automatically."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Create business'],
            ]"
        />

        <form method="post" action="{{ route('businesses.store') }}" class="space-y-6">
            @csrf

            <x-ui.card>
                <x-forms.form-section
                    title="Business details"
                    description="Currency defaults to LKR and timezone to Asia/Colombo for new businesses."
                >
                    <x-forms.form-field label="Business name" htmlFor="name" required :error="$errors->first('name')">
                        <x-forms.input
                            id="name"
                            name="name"
                            value="{{ old('name') }}"
                            required
                            autofocus
                            :invalid="$errors->has('name')"
                            placeholder="e.g. Sunrise Traders"
                        />
                    </x-forms.form-field>
                </x-forms.form-section>
            </x-ui.card>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <x-ui.button variant="secondary" href="{{ route('dashboard') }}">Cancel</x-ui.button>
                <x-ui.button type="submit">Create business</x-ui.button>
            </div>
        </form>
    </x-layout.content-container>
</x-layout.app>

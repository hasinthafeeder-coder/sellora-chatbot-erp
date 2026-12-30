@php
    $tz = config('app.timezone');
@endphp

<x-layout.admin title="{{ $business->name }}">
    <x-layout.page-header
        title="{{ $business->name }}"
        description="Account status and module access. Tenant catalog, orders, conversations and credentials are not shown here."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Business Directory', 'href' => route('admin.businesses.index')],
            ['label' => $business->name],
        ]"
    />

    <div class="space-y-6">
        @if (session('success'))
            <x-feedback.alert tone="success">{{ session('success') }}</x-feedback.alert>
        @endif
        @if ($errors->any())
            <x-feedback.alert tone="danger">Module access was not saved. Check the selections and try again.</x-feedback.alert>
        @endif

        <x-ui.card>
            <x-forms.form-section title="Account">
                <dl class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
                    <div>
                        <dt class="text-helper">Status</dt>
                        <dd>
                            @if ($business->is_active)
                                <x-ui.badge tone="success">Active</x-ui.badge>
                            @else
                                <x-ui.badge tone="neutral">Inactive</x-ui.badge>
                            @endif
                        </dd>
                    </div>
                    <div><dt class="text-helper">Created</dt><dd class="font-medium">{{ $business->created_at?->timezone($tz)->format('Y-m-d H:i') }}</dd></div>
                    <div><dt class="text-helper">Connected messaging channels</dt><dd class="font-medium" data-testid="connections-messaging">{{ $connections['messaging'] }}</dd></div>
                    <div><dt class="text-helper">Connected ad accounts / Feeder</dt><dd class="font-medium">{{ $connections['meta_ads'] }} / {{ $connections['feeder'] }}</dd></div>
                </dl>
                <x-ui.button class="mt-4" size="sm" variant="secondary" href="{{ route('admin.businesses.credits.create', $business) }}">Add AI credits</x-ui.button>
            </x-forms.form-section>
        </x-ui.card>

        <x-ui.card>
            <x-forms.form-section
                title="Module access"
                description="Controls which modules this business can use. Billing subscription and AI usage limits still apply separately. Disabling a module blocks its screens and new background actions; existing data and connected accounts are kept and resume when re-enabled."
            >
                <form method="post" action="{{ route('admin.businesses.modules.update', $business) }}" class="space-y-4" data-testid="module-access-form">
                    @csrf
                    @method('put')

                    <ul class="divide-y divide-border rounded-lg border border-border">
                        @foreach ($modules as $row)
                            @php
                                $module = $row['module'];
                                $checked = (bool) old('modules.'.$module->value, $row['enabled']);
                                $override = $overrides->get($module->value);
                            @endphp
                            <li class="flex flex-wrap items-start justify-between gap-3 px-4 py-3" data-testid="module-{{ $module->value }}">
                                <div class="min-w-0 flex-1">
                                    <input type="hidden" name="modules[{{ $module->value }}]" value="0">
                                    <x-forms.checkbox
                                        id="module_{{ $module->value }}"
                                        name="modules[{{ $module->value }}]"
                                        value="1"
                                        :checked="$checked"
                                        :label="$module->label()"
                                        :description="$module->description()"
                                        :invalid="$errors->has('modules.'.$module->value)"
                                    />
                                </div>
                                <div class="flex flex-wrap items-center gap-2">
                                    @unless ($module->isAvailable())
                                        <x-ui.badge tone="info">Not yet available</x-ui.badge>
                                    @endunless
                                    @if ($row['enabled'])
                                        <x-ui.badge tone="success">Enabled</x-ui.badge>
                                    @else
                                        <x-ui.badge tone="neutral">Disabled</x-ui.badge>
                                    @endif
                                    <span class="text-helper">
                                        @if ($override)
                                            Set {{ $override->updated_at?->timezone($tz)->format('Y-m-d H:i') }}
                                        @else
                                            Default
                                        @endif
                                    </span>
                                </div>
                            </li>
                        @endforeach
                    </ul>

                    <x-ui.button type="submit">Save module access</x-ui.button>
                </form>
            </x-forms.form-section>
        </x-ui.card>
    </div>
</x-layout.admin>

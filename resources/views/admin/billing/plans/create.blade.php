<x-layout.admin title="Create Billing Plan">
    <x-layout.page-header
        title="Create billing plan"
        description="Enter allowance, extra-usage rate, billing unit, and currency explicitly. Zero allowance and zero extra rate are valid when intentional."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Billing plans', 'href' => route('admin.billing.plans.index')],
            ['label' => 'Create'],
        ]"
    />

    @include('admin.billing.plans._form', [
        'action' => route('admin.billing.plans.store'),
        'method' => 'post',
        'plan' => null,
        'submitLabel' => 'Create plan',
    ])
</x-layout.admin>

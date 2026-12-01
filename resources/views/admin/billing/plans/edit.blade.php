<x-layout.admin title="Edit Billing Plan">
    <x-layout.page-header
        title="Edit billing plan"
        description="Updates apply to subsequent usage. Historical ledger rate snapshots are preserved."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Billing plans', 'href' => route('admin.billing.plans.index')],
            ['label' => $plan->name],
        ]"
    />

    @include('admin.billing.plans._form', [
        'action' => route('admin.billing.plans.update', $plan),
        'method' => 'put',
        'plan' => $plan,
        'submitLabel' => 'Save plan',
    ])
</x-layout.admin>

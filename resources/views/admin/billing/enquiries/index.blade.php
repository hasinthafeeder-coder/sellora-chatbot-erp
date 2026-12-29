@php
    $statusTone = fn ($status) => match ($status) {
        \App\Domain\Billing\Enums\SubscriptionEnquiryStatus::New => 'primary',
        \App\Domain\Billing\Enums\SubscriptionEnquiryStatus::Contacted,
        \App\Domain\Billing\Enums\SubscriptionEnquiryStatus::AwaitingBankTransfer => 'info',
        \App\Domain\Billing\Enums\SubscriptionEnquiryStatus::PaymentUnderReview,
        \App\Domain\Billing\Enums\SubscriptionEnquiryStatus::PaymentVerified => 'warning',
        \App\Domain\Billing\Enums\SubscriptionEnquiryStatus::Approved => 'success',
        \App\Domain\Billing\Enums\SubscriptionEnquiryStatus::Rejected => 'danger',
        default => 'neutral',
    };
    $isFiltered = $selectedStatus !== null || filled($search);
@endphp

<x-layout.admin title="Sales enquiries">
    <x-layout.page-header
        title="Subscription sales enquiries"
        description="Plan enquiries from the pricing page. Payments are verified manually against the bank account — an enquiry or a claimed transfer never activates a subscription."
        :breadcrumbs="[
            ['label' => 'System Administration', 'href' => route('admin.landing')],
            ['label' => 'Sales enquiries'],
        ]"
    />

    <x-layout.list-toolbar>
        <form method="get" action="{{ route('admin.billing.enquiries.index') }}" class="flex min-w-0 flex-1 flex-wrap items-center gap-2">
            <label for="enquiry-search" class="sr-only">Search enquiries</label>
            <div class="min-w-0 flex-1 sm:max-w-md">
                <x-forms.search-input
                    id="enquiry-search"
                    name="q"
                    value="{{ $search }}"
                    placeholder="Search by reference, name, business or email"
                />
            </div>
            <label for="enquiry-status" class="sr-only">Status</label>
            <x-forms.select id="enquiry-status" name="status" onchange="this.form.submit()">
                <option value="">All statuses</option>
                @foreach ($statuses as $status)
                    <option value="{{ $status->value }}" @selected($selectedStatus === $status)>{{ $status->label() }}</option>
                @endforeach
            </x-forms.select>
        </form>
    </x-layout.list-toolbar>

    <x-tables.data-table
        :empty="$enquiries->total() === 0"
        :empty-title="$isFiltered ? 'No enquiries found' : 'No enquiries yet'"
        :empty-description="$isFiltered ? 'No enquiries match these filters.' : 'Enquiries submitted from the pricing page will appear here.'"
    >
        <x-tables.table>
            <x-tables.table-header>
                <x-tables.table-row>
                    <x-tables.table-cell header>Reference</x-tables.table-cell>
                    <x-tables.table-cell header>Contact</x-tables.table-cell>
                    <x-tables.table-cell header>Plan</x-tables.table-cell>
                    <x-tables.table-cell header>Status</x-tables.table-cell>
                    <x-tables.table-cell header>Assigned</x-tables.table-cell>
                    <x-tables.table-cell header>Received</x-tables.table-cell>
                    <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                </x-tables.table-row>
            </x-tables.table-header>
            <tbody>
                @foreach ($enquiries as $enquiry)
                    <x-tables.table-row>
                        <x-tables.table-cell>
                            <span class="font-medium text-foreground">{{ $enquiry->reference }}</span>
                        </x-tables.table-cell>
                        <x-tables.table-cell>
                            <span class="font-medium text-foreground">{{ $enquiry->business_name }}</span>
                            <span class="text-helper mt-0.5 block">{{ $enquiry->full_name }} · {{ $enquiry->email }}</span>
                        </x-tables.table-cell>
                        <x-tables.table-cell>
                            {{ $enquiry->plan_name }}
                            <span class="text-helper mt-0.5 block">{{ $enquiry->quoted_amount }} {{ $enquiry->currency }}</span>
                        </x-tables.table-cell>
                        <x-tables.table-cell>
                            <x-ui.badge :tone="$statusTone($enquiry->status)">{{ $enquiry->status->label() }}</x-ui.badge>
                        </x-tables.table-cell>
                        <x-tables.table-cell>{{ $enquiry->assignedAdmin?->name ?? '—' }}</x-tables.table-cell>
                        <x-tables.table-cell>{{ $enquiry->created_at?->timezone('Asia/Colombo')->format('Y-m-d H:i') }}</x-tables.table-cell>
                        <x-tables.table-cell class="text-right">
                            <x-ui.button href="{{ route('admin.billing.enquiries.show', $enquiry) }}" variant="secondary" size="sm">Review</x-ui.button>
                        </x-tables.table-cell>
                    </x-tables.table-row>
                @endforeach
            </tbody>
        </x-tables.table>
        @if ($enquiries->hasPages())
            <div class="mt-4">{{ $enquiries->links() }}</div>
        @endif
    </x-tables.data-table>
</x-layout.admin>

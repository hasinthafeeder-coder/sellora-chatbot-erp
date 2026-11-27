@php
    use App\Domain\Purchases\Enums\PurchaseStatus;

    $statusTone = match ($purchase->status) {
        PurchaseStatus::Received => 'success',
        PurchaseStatus::Draft => 'neutral',
        default => 'neutral',
    };
@endphp

<x-layout.app title="Purchase #{{ $purchase->id }}">
    <x-layout.content-container>
        <x-layout.page-header
            title="Purchase #{{ $purchase->id }}"
            description="Historical purchase costs are retained. Catalog cost changes do not rewrite this purchase."
            :breadcrumbs="[
                ['label' => 'Purchases', 'href' => route('purchases.index')],
                ['label' => 'Purchase #'.$purchase->id],
            ]"
        >
            <x-slot:primaryAction>
                <div class="flex flex-wrap items-center gap-2">
                    @if ($purchase->isDraft())
                        <form method="post" action="{{ route('purchases.receive', $purchase) }}">
                            @csrf
                            <x-ui.button type="submit">Receive stock</x-ui.button>
                        </form>
                    @endif
                    <x-ui.button variant="secondary" href="{{ route('purchases.create') }}">
                        New purchase
                    </x-ui.button>
                </div>
            </x-slot:primaryAction>
        </x-layout.page-header>

        @if ($errors->has('receive'))
            <x-feedback.alert tone="danger" class="mb-6">
                {{ $errors->first('receive') }}
            </x-feedback.alert>
        @endif

        <div class="mb-6 grid gap-4 lg:grid-cols-3">
            <x-ui.card class="lg:col-span-2">
                <div class="grid gap-5 sm:grid-cols-2">
                    <div>
                        <p class="text-helper font-medium tracking-wide uppercase">Status</p>
                        <p class="mt-1.5">
                            <x-ui.badge :tone="$statusTone">{{ ucfirst($purchase->status->value) }}</x-ui.badge>
                        </p>
                    </div>
                    <div>
                        <p class="text-helper font-medium tracking-wide uppercase">Supplier</p>
                        <p class="mt-1.5 text-sm font-medium text-foreground">{{ $purchase->supplier?->name ?: '—' }}</p>
                    </div>
                    <div>
                        <p class="text-helper font-medium tracking-wide uppercase">Created</p>
                        <p class="mt-1.5 text-sm text-foreground">
                            {{ $purchase->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') ?: '—' }}
                        </p>
                    </div>
                    <div>
                        <p class="text-helper font-medium tracking-wide uppercase">Received</p>
                        <p class="mt-1.5 text-sm text-foreground">
                            {{ $purchase->received_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') ?: '—' }}
                        </p>
                    </div>
                </div>
                @if ($purchase->notes)
                    <div class="mt-5 border-t border-border pt-4">
                        <p class="text-helper font-medium tracking-wide uppercase">Notes</p>
                        <p class="mt-1.5 whitespace-pre-line text-sm text-foreground">{{ $purchase->notes }}</p>
                    </div>
                @endif
            </x-ui.card>

            <x-ui.card class="flex flex-col justify-center gap-1 bg-secondary-50/50">
                <p class="text-helper font-medium tracking-wide uppercase">Purchase total</p>
                <x-ui.money :amount="$purchase->total" :code="$currency" size="lg" />
                <p class="text-helper">Costs only — not selling price</p>
            </x-ui.card>
        </div>

        <x-layout.section title="Line items" class="mb-4">
            <x-tables.data-table
                :empty="$purchase->items->isEmpty()"
                empty-title="No line items"
                empty-description="This purchase has no items."
            >
                <x-tables.table>
                    <x-tables.table-header>
                        <x-tables.table-row>
                            <x-tables.table-cell header>Product</x-tables.table-cell>
                            <x-tables.table-cell header>SKU</x-tables.table-cell>
                            <x-tables.table-cell header class="text-right">Qty</x-tables.table-cell>
                            <x-tables.table-cell header class="text-right">Unit cost</x-tables.table-cell>
                            <x-tables.table-cell header class="text-right">Line total</x-tables.table-cell>
                        </x-tables.table-row>
                    </x-tables.table-header>
                    <tbody>
                        @foreach ($purchase->items as $item)
                            <x-tables.table-row>
                                <x-tables.table-cell>
                                    <div class="font-medium text-foreground">{{ $item->product_name }}</div>
                                    @if ($item->variant_name)
                                        <div class="text-helper">{{ $item->variant_name }}</div>
                                    @endif
                                </x-tables.table-cell>
                                <x-tables.table-cell>
                                    <span class="rounded-md bg-secondary-50 px-1.5 py-0.5 font-mono text-xs text-secondary-700">{{ $item->sku ?: '—' }}</span>
                                </x-tables.table-cell>
                                <x-tables.table-cell class="text-right font-financial">{{ $item->quantity }}</x-tables.table-cell>
                                <x-tables.table-cell class="text-right">
                                    <x-ui.money :amount="$item->unit_cost" :code="$currency" size="sm" />
                                </x-tables.table-cell>
                                <x-tables.table-cell class="text-right">
                                    <x-ui.money :amount="$item->line_total" :code="$currency" size="sm" />
                                </x-tables.table-cell>
                            </x-tables.table-row>
                        @endforeach
                    </tbody>
                </x-tables.table>

                <x-slot:footer>
                    <div class="flex flex-wrap justify-end gap-8 text-sm">
                        <div class="text-right">
                            <p class="text-helper">Total</p>
                            <x-ui.money :amount="$purchase->total" :code="$currency" />
                        </div>
                    </div>
                </x-slot:footer>
            </x-tables.data-table>
        </x-layout.section>

        @if ($purchase->isDraft())
            <p class="text-helper">
                This draft has not changed stock. Use Receive stock to record inventory receipts.
            </p>
        @else
            <p class="text-helper">
                Stock was increased through inventory receipt movements referenced to this purchase.
            </p>
        @endif
    </x-layout.content-container>
</x-layout.app>

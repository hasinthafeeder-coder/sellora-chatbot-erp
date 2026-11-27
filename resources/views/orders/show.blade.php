@php
    use App\Domain\Orders\Enums\OrderStatus;

    $statusTone = match ($order->status) {
        OrderStatus::Proposed => 'info',
        OrderStatus::Draft => 'neutral',
        default => 'neutral',
    };
@endphp

<x-layout.app title="Order #{{ $order->id }}">
    <x-layout.content-container>
        <x-layout.page-header
            title="Order #{{ $order->id }}"
            description="Historical commercial snapshot. Catalog price or name changes do not rewrite this order."
            :breadcrumbs="[
                ['label' => 'Orders', 'href' => route('orders.index')],
                ['label' => 'Order #'.$order->id],
            ]"
        >
            <x-slot:primaryAction>
                <x-ui.button variant="secondary" href="{{ route('orders.create') }}">
                    New draft order
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <div class="mb-6 grid gap-4 lg:grid-cols-3">
            <x-ui.card class="lg:col-span-2">
                <div class="grid gap-5 sm:grid-cols-2">
                    <div>
                        <p class="text-helper font-medium tracking-wide uppercase">Status</p>
                        <p class="mt-1.5">
                            <x-ui.badge :tone="$statusTone">{{ ucfirst($order->status->value) }}</x-ui.badge>
                        </p>
                    </div>
                    <div>
                        <p class="text-helper font-medium tracking-wide uppercase">Customer</p>
                        <p class="mt-1.5 text-sm font-medium text-foreground">{{ $order->customer_name ?: '—' }}</p>
                        @if ($order->customer_id)
                            <p class="mt-1 text-helper">
                                Linked customer record
                                @if ($order->customer)
                                    <a href="{{ route('customers.edit', $order->customer) }}" class="text-primary-700 hover:underline">#{{ $order->customer_id }}</a>
                                    @unless ($order->customer->is_active)
                                        <span class="text-muted">(inactive)</span>
                                    @endunless
                                @else
                                    #{{ $order->customer_id }}
                                @endif
                            </p>
                        @endif
                    </div>
                    <div>
                        <p class="text-helper font-medium tracking-wide uppercase">Phone</p>
                        <p class="mt-1.5 text-sm text-foreground">{{ $order->customer_phone ?: '—' }}</p>
                    </div>
                    <div>
                        <p class="text-helper font-medium tracking-wide uppercase">Created</p>
                        <p class="mt-1.5 text-sm text-foreground">
                            {{ $order->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') ?: '—' }}
                        </p>
                    </div>
                </div>
            </x-ui.card>

            <x-ui.card class="flex flex-col justify-center gap-1 bg-secondary-50/50">
                <p class="text-helper font-medium tracking-wide uppercase">Order total</p>
                <x-ui.money :amount="$order->total" :code="$currency" size="lg" />
                <p class="text-helper">Subtotal
                    <x-ui.money :amount="$order->subtotal" :code="$currency" size="sm" class="text-muted" />
                </p>
            </x-ui.card>
        </div>

        @if ($order->delivery_address || $order->payment_method)
            <x-ui.card class="mb-6">
                <div class="grid gap-5 sm:grid-cols-2">
                    @if ($order->delivery_address)
                        <div>
                            <p class="text-helper font-medium tracking-wide uppercase">Delivery address</p>
                            <p class="mt-1.5 whitespace-pre-line text-sm text-foreground">{{ $order->delivery_address }}</p>
                        </div>
                    @endif
                    @if ($order->payment_method)
                        <div>
                            <p class="text-helper font-medium tracking-wide uppercase">Payment method note</p>
                            <p class="mt-1.5 text-sm text-foreground">{{ $order->payment_method }}</p>
                            <p class="mt-1 text-helper">Informational only — not a payment confirmation.</p>
                        </div>
                    @endif
                </div>
            </x-ui.card>
        @endif

        <x-layout.section title="Line items" class="mb-4">
            <x-tables.data-table
                :empty="$order->items->isEmpty()"
                empty-title="No line items"
                empty-description="This order has no items."
            >
                <x-tables.table>
                    <x-tables.table-header>
                        <x-tables.table-row>
                            <x-tables.table-cell header>Product</x-tables.table-cell>
                            <x-tables.table-cell header>SKU</x-tables.table-cell>
                            <x-tables.table-cell header class="text-right">Qty</x-tables.table-cell>
                            <x-tables.table-cell header class="text-right">Unit price</x-tables.table-cell>
                            <x-tables.table-cell header class="text-right">Line total</x-tables.table-cell>
                        </x-tables.table-row>
                    </x-tables.table-header>
                    <tbody>
                        @foreach ($order->items as $item)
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
                                    <x-ui.money :amount="$item->unit_price" :code="$currency" size="sm" />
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
                            <p class="text-helper">Subtotal</p>
                            <x-ui.money :amount="$order->subtotal" :code="$currency" size="sm" />
                        </div>
                        <div class="text-right">
                            <p class="text-helper">Total</p>
                            <x-ui.money :amount="$order->total" :code="$currency" />
                        </div>
                    </div>
                </x-slot:footer>
            </x-tables.data-table>
        </x-layout.section>

        <p class="text-helper">
            Draft orders do not deduct inventory. Stock effects require a locked sales lifecycle decision.
        </p>
    </x-layout.content-container>
</x-layout.app>

@php
    $isPendingReview = $order->status->isPendingStaffReview();
    $deliveryFee = $order->presentationDeliveryFee();
@endphp

<x-layout.app title="Order #{{ $order->id }}">
    <x-layout.content-container>
        <x-layout.page-header
            title="Order #{{ $order->id }}"
            :description="$isPendingReview
                ? 'Pending staff review — commercial snapshot from a chatbot proposal. Reviewing does not confirm the sale or change stock.'
                : 'Historical commercial snapshot. Catalog price or name changes do not rewrite this order.'"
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

        @if ($isPendingReview)
            <x-ui.card class="mb-6 border-warning-border bg-warning-bg/40" role="status">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <p class="text-sm font-medium text-foreground">Pending Staff Review</p>
                        <p class="mt-1 text-helper">
                            Inspect customer details and line items below. This order remains
                            <span class="font-medium text-foreground">proposed</span> in the system of record.
                            Customer confirmation in chat is not ERP confirmation (LD-1).
                        </p>
                        <p class="mt-2 text-helper">
                            Sale confirmation is blocked until the Task 32 implementation specification is approved and Task 32 is explicitly released.
                            Confirmation must not deduct stock; stock issue belongs to fulfilment after release.
                        </p>
                    </div>
                    <div class="shrink-0">
                        <x-ui.button type="button" disabled title="Task 32 confirmation is blocked">
                            Confirm sale
                        </x-ui.button>
                        <p class="mt-1.5 max-w-[14rem] text-helper">Disabled — Task 32 blocked</p>
                    </div>
                </div>
            </x-ui.card>
        @endif

        <div class="mb-6 grid gap-4 lg:grid-cols-3">
            <x-ui.card class="lg:col-span-2">
                <div class="grid gap-5 sm:grid-cols-2">
                    <div>
                        <p class="text-helper font-medium tracking-wide uppercase">Review status</p>
                        <p class="mt-1.5">
                            <x-ui.badge :tone="$order->status->staffReviewTone()">
                                {{ $order->status->staffReviewLabel() }}
                            </x-ui.badge>
                        </p>
                        <p class="mt-1 text-helper">Stored status: {{ $order->status->value }}</p>
                    </div>
                    <div>
                        <p class="text-helper font-medium tracking-wide uppercase">Source</p>
                        <p class="mt-1.5 text-sm font-medium text-foreground">
                            @if ($order->isChatbotProposal())
                                Chatbot proposal
                            @else
                                Staff draft
                            @endif
                        </p>
                        @if ($order->conversation_id)
                            <p class="mt-1 text-helper">
                                Conversation
                                <a href="{{ route('conversations.show', $order->conversation_id) }}" class="text-primary-700 hover:underline">
                                    #{{ $order->conversation_id }}
                                </a>
                            </p>
                        @endif
                    </div>
                    <div>
                        <p class="text-helper font-medium tracking-wide uppercase">Customer name</p>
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
                        <p class="text-helper font-medium tracking-wide uppercase">Created</p>
                        <p class="mt-1.5 text-sm text-foreground">
                            {{ $order->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') ?: '—' }}
                        </p>
                        @if ($order->createdByUser)
                            <p class="mt-1 text-helper">By {{ $order->createdByUser->name }}</p>
                        @endif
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

        <x-ui.card class="mb-6">
            <p class="mb-4 text-sm font-medium text-foreground">Customer &amp; delivery details</p>
            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <p class="text-helper font-medium tracking-wide uppercase">Primary phone</p>
                    <p class="mt-1.5 text-sm text-foreground">{{ $order->customer_phone ?: '—' }}</p>
                </div>
                <div>
                    <p class="text-helper font-medium tracking-wide uppercase">Secondary phone</p>
                    <p class="mt-1.5 text-sm text-foreground">{{ $order->customer_phone_secondary ?: '—' }}</p>
                </div>
                <div class="sm:col-span-2">
                    <p class="text-helper font-medium tracking-wide uppercase">Delivery address</p>
                    <p class="mt-1.5 whitespace-pre-line text-sm text-foreground">{{ $order->delivery_address ?: '—' }}</p>
                </div>
                <div>
                    <p class="text-helper font-medium tracking-wide uppercase">Postal code</p>
                    <p class="mt-1.5 text-sm text-foreground">{{ $order->postal_code ?: '—' }}</p>
                </div>
                <div>
                    <p class="text-helper font-medium tracking-wide uppercase">Payment method note</p>
                    <p class="mt-1.5 text-sm text-foreground">{{ $order->payment_method ?: '—' }}</p>
                    @if ($order->payment_method)
                        <p class="mt-1 text-helper">Informational only — not a payment confirmation.</p>
                    @endif
                </div>
            </div>
        </x-ui.card>

        <x-layout.section title="Order summary" class="mb-4">
            <x-tables.data-table
                :empty="$order->items->isEmpty()"
                empty-title="No line items"
                empty-description="This order has no items to review."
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
                            <p class="text-helper">Delivery fee</p>
                            @if ($deliveryFee !== null)
                                <x-ui.money :amount="$deliveryFee" :code="$currency" size="sm" />
                                <p class="mt-0.5 text-helper">Shown when present on the proposal; not allocated into total until Task 32.</p>
                            @else
                                <p class="font-financial text-muted">Not included</p>
                                <p class="mt-0.5 text-helper">Order totals are catalog line prices only (LD-11).</p>
                            @endif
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
            Draft and proposed orders do not deduct inventory. Opening this review page does not change stock.
            Stock effects require Task 32 fulfilment issue after confirmation is released.
        </p>
    </x-layout.content-container>
</x-layout.app>

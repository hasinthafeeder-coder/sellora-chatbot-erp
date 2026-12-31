@php
    $isPendingReview = $order->status->isPendingStaffReview();
    $isConfirmable = $order->status->isConfirmable();
    $deliveryFee = $order->hasSnapshottedDeliveryFee()
        ? (string) $order->delivery_fee_amount
        : $order->presentationDeliveryFee();
    $feeIsSnapshotted = $order->hasSnapshottedDeliveryFee();
@endphp

<x-layout.app title="Order #{{ $order->id }}">
    <x-layout.content-container>
        <x-layout.page-header
            title="Order #{{ $order->id }}"
            :description="$order->status === \App\Domain\Orders\Enums\OrderStatus::Confirmed
                ? 'Confirmed commercial snapshot. Confirmation did not deduct stock or collect payment.'
                : ($isPendingReview
                    ? 'Pending staff review — commercial snapshot from a chatbot proposal. Customer confirmation in chat is not ERP confirmation.'
                    : 'Draft commercial snapshot. Catalog price or name changes do not rewrite this order.')"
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

        @if ($errors->has('confirm'))
            <x-feedback.alert tone="danger" class="mb-6" role="alert">
                {{ $errors->first('confirm') }}
            </x-feedback.alert>
        @endif

        @if (session('success'))
            <x-feedback.alert tone="success" class="mb-6" role="status">
                {{ session('success') }}
            </x-feedback.alert>
        @endif

        @if ($isConfirmable)
            <x-ui.card class="mb-6 border-warning-border bg-warning-bg/40" role="status">
                <div class="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <p class="text-sm font-medium text-foreground">
                            {{ $isPendingReview ? 'Pending Staff Review' : 'Draft ready for confirmation' }}
                        </p>
                        <p class="mt-1 text-helper">
                            Stored status: {{ $order->status->value }}.
                            Inspect customer details and line items below. Confirmation freezes commercial terms,
                            validates live stock availability, and does <span class="font-medium text-foreground">not</span>
                            deduct inventory or collect payment.
                        </p>
                        @if ($order->isChatbotProposal())
                            <p class="mt-2 text-helper">
                                Chatbot / customer confirmation is not ERP confirmation (LD-1).
                            </p>
                        @endif
                    </div>
                    <div class="shrink-0">
                        @if ($canConfirm ?? false)
                            <form method="post" action="{{ route('orders.confirm', $order) }}">
                                @csrf
                                <x-ui.button type="submit">
                                    Confirm sale
                                </x-ui.button>
                            </form>
                            <p class="mt-1.5 max-w-[14rem] text-helper">Stock is issued at fulfilment, not confirmation.</p>
                        @else
                            <x-ui.button type="button" disabled title="Not authorized to confirm">
                                Confirm sale
                            </x-ui.button>
                        @endif
                    </div>
                </div>
            </x-ui.card>
        @endif

        @php
            $isConfirmed = $order->status === \App\Domain\Orders\Enums\OrderStatus::Confirmed;
        @endphp

        @if ($isConfirmed)
            <x-ui.card class="mb-6">
                <p class="text-label mb-2">Lifecycle snapshot</p>
                <div class="flex flex-wrap items-center gap-2">
                    <x-ui.badge :tone="$order->status->staffReviewTone()">{{ $order->status->staffReviewLabel() }}</x-ui.badge>
                    <x-ui.badge :tone="$order->fulfilmentState()->tone()">{{ $order->fulfilmentState()->label() }}</x-ui.badge>
                    <x-ui.badge :tone="$order->paymentState()->tone()">{{ $order->paymentState()->label() }}</x-ui.badge>
                </div>
                <p class="mt-2 text-helper">Order, fulfilment, and payment states are independent after confirmation.</p>
            </x-ui.card>
        @endif

        <div class="mb-6 grid gap-4 lg:grid-cols-3">
            <x-ui.card class="lg:col-span-2">
                <p class="mb-4 text-sm font-medium text-foreground">Order details</p>
                <div class="grid gap-5 sm:grid-cols-2">
                    <div>
                        <p class="text-label">Review status</p>
                        <p class="mt-1.5">
                            <x-ui.badge :tone="$order->status->staffReviewTone()">
                                {{ $order->status->staffReviewLabel() }}
                            </x-ui.badge>
                        </p>
                        <p class="mt-1 text-helper">Stored status: {{ $order->status->value }}</p>
                        @if ($order->confirmed_at)
                            <p class="mt-1 text-helper">
                                Confirmed {{ $order->confirmed_at->timezone(config('app.timezone'))->format('Y-m-d H:i') }}
                                @if ($order->confirmedByUser)
                                    by {{ $order->confirmedByUser->name }}
                                @endif
                            </p>
                        @endif
                    </div>
                    <div>
                        <p class="text-label">Source</p>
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
                                @if (\App\Support\Workspace\Navigation::routeAvailable('conversations.show'))
                                    <a href="{{ route('conversations.show', $order->conversation_id) }}" class="text-primary-700 hover:underline">
                                        #{{ $order->conversation_id }}
                                    </a>
                                @else
                                    #{{ $order->conversation_id }}
                                @endif
                            </p>
                        @endif
                    </div>
                    <div>
                        <p class="text-label">Customer name</p>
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
                        <p class="text-label">Created</p>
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
                <p class="text-label">Order total</p>
                <x-ui.money :amount="$order->total" :code="$currency" size="lg" />
                <p class="text-helper">Subtotal
                    <x-ui.money :amount="$order->subtotal" :code="$currency" size="sm" class="text-muted" />
                </p>
                @if ($feeIsSnapshotted)
                    <p class="text-helper">Delivery
                        <x-ui.money :amount="$order->delivery_fee_amount" :code="$currency" size="sm" class="text-muted" />
                    </p>
                @elseif ($deliveryFee === null)
                    <p class="text-helper">Delivery fee not determined — not invented.</p>
                @endif
            </x-ui.card>
        </div>

        <x-layout.section title="Customer &amp; delivery" class="mb-6">
            <x-ui.card>
            <div class="grid gap-5 sm:grid-cols-2">
                <div>
                    <p class="text-label">Primary phone</p>
                    <p class="mt-1.5 text-sm text-foreground">{{ $order->customer_phone ?: '—' }}</p>
                </div>
                <div>
                    <p class="text-label">Secondary phone</p>
                    <p class="mt-1.5 text-sm text-foreground">{{ $order->customer_phone_secondary ?: '—' }}</p>
                </div>
                <div class="sm:col-span-2">
                    <p class="text-label">Delivery address</p>
                    <p class="mt-1.5 whitespace-pre-line text-sm text-foreground">{{ $order->delivery_address ?: '—' }}</p>
                </div>
                <div>
                    <p class="text-label">Postal code</p>
                    <p class="mt-1.5 text-sm text-foreground">{{ $order->postal_code ?: '—' }}</p>
                </div>
                <div>
                    <p class="text-label">Payment method note</p>
                    <p class="mt-1.5 text-sm text-foreground">{{ $order->payment_method ?: '—' }}</p>
                    @if ($order->payment_method)
                        <p class="mt-1 text-helper">Informational only — not a payment confirmation.</p>
                    @endif
                </div>
            </div>
            </x-ui.card>
        </x-layout.section>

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
                            @if ($feeIsSnapshotted)
                                <x-ui.money :amount="$order->delivery_fee_amount" :code="$currency" size="sm" />
                                <p class="mt-0.5 text-helper">Snapshotted at create — historical.</p>
                            @elseif ($deliveryFee !== null)
                                <x-ui.money :amount="$deliveryFee" :code="$currency" size="sm" />
                                <p class="mt-0.5 text-helper">Legacy proposal presentation only.</p>
                            @else
                                <p class="font-financial text-muted">Not determined</p>
                                <p class="mt-0.5 text-helper">Fee was not invented when configuration was missing.</p>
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

        @if ($order->status === \App\Domain\Orders\Enums\OrderStatus::Confirmed)
            @php
                $fulfilmentState = $order->fulfilmentState();
                $outstandingTotal = $order->totalFulfillableQuantity();
                $resolvedTotal = $order->totalResolvedUnfulfilledQuantity();
            @endphp

            <x-layout.section title="Fulfilment" class="mb-6">
                <div class="mb-4 flex flex-wrap items-center gap-3">
                    <x-ui.badge :tone="$fulfilmentState->tone()">{{ $fulfilmentState->label() }}</x-ui.badge>
                    <span class="text-helper">
                        {{ $order->totalFulfilledQuantity() }} of {{ $order->totalOrderedQuantity() }} units fulfilled
                        · {{ $outstandingTotal }} remaining
                        @if ($resolvedTotal > 0) · {{ $resolvedTotal }} resolved as not issued @endif
                        · Fulfilment is tracked separately from order status.
                    </span>
                </div>

                @if ($errors->has('fulfil') || $errors->has('lines') || $errors->has('lines.*'))
                    <x-feedback.alert tone="danger" class="mb-4" role="alert">
                        {{ $errors->first('fulfil') ?: ($errors->first('lines') ?: $errors->first('lines.*')) }}
                    </x-feedback.alert>
                @endif

                <form method="post" action="{{ route('orders.fulfil', $order) }}">
                    @csrf
                    <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) str()->uuid()) }}">

                    <x-tables.data-table :empty="$order->items->isEmpty()" empty-title="No line items" empty-description="Nothing to fulfil.">
                        <x-tables.table>
                            <x-tables.table-header>
                                <x-tables.table-row>
                                    <x-tables.table-cell header>Product</x-tables.table-cell>
                                    <x-tables.table-cell header class="text-right">Ordered</x-tables.table-cell>
                                    <x-tables.table-cell header class="text-right">Fulfilled</x-tables.table-cell>
                                    <x-tables.table-cell header class="text-right">Remaining</x-tables.table-cell>
                                    @if ($canFulfil ?? false)
                                        <x-tables.table-cell header class="text-right">Fulfil now</x-tables.table-cell>
                                    @endif
                                </x-tables.table-row>
                            </x-tables.table-header>
                            <tbody>
                                @foreach ($order->items as $index => $item)
                                    @php $remaining = $item->fulfillableQuantity(); @endphp
                                    <x-tables.table-row>
                                        <x-tables.table-cell>
                                            <div class="font-medium text-foreground">{{ $item->product_name }}</div>
                                            @if ($item->variant_name)
                                                <div class="text-helper">{{ $item->variant_name }}</div>
                                            @endif
                                        </x-tables.table-cell>
                                        <x-tables.table-cell class="text-right font-financial">{{ $item->quantity }}</x-tables.table-cell>
                                        <x-tables.table-cell class="text-right font-financial">{{ $item->fulfilled_quantity }}</x-tables.table-cell>
                                        <x-tables.table-cell class="text-right font-financial">{{ $remaining }}</x-tables.table-cell>
                                        @if ($canFulfil ?? false)
                                            <x-tables.table-cell class="text-right">
                                                @if ($remaining > 0)
                                                    <input type="hidden" name="lines[{{ $index }}][order_item_id]" value="{{ $item->id }}">
                                                    <x-forms.input
                                                        type="number"
                                                        min="0"
                                                        max="{{ $remaining }}"
                                                        step="1"
                                                        class="ml-auto max-w-24 text-right"
                                                        name="lines[{{ $index }}][quantity]"
                                                        id="fulfil-qty-{{ $item->id }}"
                                                        aria-label="Quantity to fulfil for {{ $item->product_name }}"
                                                        value="{{ old('lines.'.$index.'.quantity', $remaining) }}"
                                                    />
                                                @else
                                                    <span class="text-helper">Done</span>
                                                @endif
                                            </x-tables.table-cell>
                                        @endif
                                    </x-tables.table-row>
                                @endforeach
                            </tbody>
                        </x-tables.table>
                    </x-tables.data-table>

                    @if ($outstandingTotal > 0)
                        <div class="mt-4 flex flex-col items-end gap-1">
                            @if ($canFulfil ?? false)
                                <x-ui.button type="submit">Fulfil &amp; issue stock</x-ui.button>
                                <p class="text-helper">Issues stock through inventory. Set a line to 0 to skip it.</p>
                            @else
                                <x-ui.button type="button" disabled title="Not authorized to fulfil">Fulfil &amp; issue stock</x-ui.button>
                            @endif
                        </div>
                    @endif
                </form>

                @php
                    $resolutionError = collect(['quantity_resolution', 'reason', 'notes', ...\App\Domain\Delivery\Services\OrderQuantityResolutionService::UNSUPPORTED_KEYS])->map(fn ($key) => $errors->first($key))->filter()->first();
                @endphp
                @if (($canResolveQuantity ?? false) && $outstandingTotal > 0)
                    <details class="mt-6 rounded-lg border border-border px-3 py-2.5" @if ($errors->has('quantity_resolution')) open @endif>
                        <summary class="cursor-pointer text-sm font-medium text-foreground">Resolve quantity that will not be issued</summary>
                        @if ($errors->has('quantity_resolution') && $resolutionError)
                            <x-feedback.alert tone="danger" class="mt-3" role="alert">{{ $resolutionError }}</x-feedback.alert>
                        @endif
                        <form method="post" action="{{ route('orders.quantity-resolutions.store', $order) }}" class="mt-3 space-y-3">
                            @csrf
                            <input type="hidden" name="idempotency_key" value="{{ (string) str()->uuid() }}">
                            @foreach ($order->items as $index => $item)
                                @php $unissued = $item->fulfillableQuantity(); @endphp
                                @if ($unissued > 0)
                                    <div class="flex items-center justify-between gap-3">
                                        <label for="resolve-qty-{{ $item->id }}" class="text-sm text-foreground">{{ $item->product_name }} <span class="text-helper">({{ $unissued }} not issued)</span></label>
                                        <input type="hidden" name="lines[{{ $index }}][order_item_id]" value="{{ $item->id }}">
                                        <x-forms.input type="number" min="0" max="{{ $unissued }}" step="1" class="max-w-24 text-right" name="lines[{{ $index }}][quantity]" id="resolve-qty-{{ $item->id }}" value="0" />
                                    </div>
                                @endif
                            @endforeach
                            <div class="flex flex-col gap-1.5">
                                <label for="resolve-reason" class="text-label">Reason</label>
                                <x-forms.input type="text" name="reason" id="resolve-reason" maxlength="120" required />
                            </div>
                            <div class="flex flex-col gap-1.5">
                                <label for="resolve-notes" class="text-label">Note (optional)</label>
                                <x-forms.textarea name="notes" id="resolve-notes" maxlength="500" rows="2"></x-forms.textarea>
                            </div>
                            <div class="flex flex-col items-end gap-1">
                                <x-ui.button type="submit" variant="secondary">Resolve as not issued</x-ui.button>
                                <p class="text-helper">Only closes these units for delivery tracking. Order total, amount due, payment, stock and order status are not changed, and the units are not counted as delivered.</p>
                            </div>
                        </form>
                    </details>
                @endif

                @if ($order->quantityResolutions->isNotEmpty())
                    <ul class="mt-4 space-y-2 text-sm">
                        @foreach ($order->quantityResolutions as $resolution)
                            <li class="rounded-lg border border-border bg-secondary-50/30 px-3 py-2.5">
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-ui.badge tone="neutral">Resolved as not issued</x-ui.badge>
                                    <span class="text-helper">
                                        {{ $resolution->occurred_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}
                                        @if ($resolution->resolvedByUser) · {{ $resolution->resolvedByUser->name }} @endif
                                    </span>
                                </div>
                                <p class="mt-1 text-helper">
                                    @foreach ($resolution->lines as $resolutionLine)
                                        {{ $resolutionLine->orderItem?->product_name }} × {{ $resolutionLine->quantity }}@unless ($loop->last), @endunless
                                    @endforeach
                                </p>
                                <p class="mt-1 text-helper">Reason: {{ $resolution->reason }}</p>
                                @if ($resolution->notes)
                                    <p class="mt-1 text-helper">Note: {{ $resolution->notes }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($order->fulfilmentBatches->isNotEmpty())
                    <x-layout.section title="Fulfilment batches" class="mt-6">
                        <ul class="space-y-2 text-sm">
                            @foreach ($order->fulfilmentBatches as $batch)
                                @php
                                    $batchTone = $batch->status === \App\Domain\Fulfilment\Enums\FulfilmentBatchStatus::Completed ? 'success' : 'warning';
                                    $batchLabel = $batch->status === \App\Domain\Fulfilment\Enums\FulfilmentBatchStatus::Completed ? 'Completed' : 'Open';
                                @endphp
                                <li class="rounded-lg border border-border bg-secondary-50/30 px-3 py-2.5">
                                    <div class="flex flex-wrap items-center gap-2">
                                        <span class="font-medium text-foreground">Batch #{{ $batch->id }}</span>
                                        <x-ui.badge :tone="$batchTone">{{ $batchLabel }}</x-ui.badge>
                                        <span class="text-helper">
                                            {{ $batch->created_at?->timezone(config('app.timezone'))->format('Y-m-d H:i') }}
                                            @if ($batch->createdByUser) · {{ $batch->createdByUser->name }} @endif
                                        </span>
                                    </div>
                                    <p class="mt-1 text-helper">
                                        @foreach ($batch->lines as $batchLine)
                                            {{ $batchLine->orderItem?->product_name }} × {{ $batchLine->quantity }}@unless ($loop->last), @endunless
                                        @endforeach
                                    </p>
                                </li>
                            @endforeach
                        </ul>
                    </x-layout.section>
                @endif
            </x-layout.section>

            @php
                $deliveredUnits = $order->totalDeliveredQuantity();
                $failedUnits = (int) $order->items->sum('failed_delivery_quantity');
                $returnedUnits = (int) $order->items->sum('returned_quantity');
                $sellableReturnedUnits = (int) $order->items->sum('sellable_returned_quantity');
                $awaitingOutcome = $order->totalAwaitingDeliveryOutcomeQuantity();
                $deliveryTimezone = $order->business?->timezone ?: config('app.timezone');
                $deliveryNow = now()->timezone($deliveryTimezone);
            @endphp

            <x-layout.section title="Delivery" class="mb-6" id="delivery">
                <div class="mb-4 flex flex-wrap items-center gap-3">
                    @if ($order->isDeliveryComplete())
                        <x-ui.badge tone="success">Delivery complete</x-ui.badge>
                    @elseif ($deliveredUnits + $failedUnits > 0)
                        <x-ui.badge tone="warning">Partially recorded</x-ui.badge>
                    @else
                        <x-ui.badge tone="neutral">No outcome recorded</x-ui.badge>
                    @endif
                    <span class="text-helper">
                        {{ $deliveredUnits }} delivered · {{ $failedUnits }} failed · {{ $returnedUnits }} returned · {{ $sellableReturnedUnits }} sellable restocked · {{ $awaitingOutcome }} issued and awaiting an outcome.
                        Delivery does not change stock, order status, or payment. After a failed delivery, only goods physically received and approved as sellable return to stock.
                    </span>
                </div>

                @php
                    $deliveryError = collect(['delivery', 'outcome', 'occurred_at', 'reason', 'notes'])->map(fn ($key) => $errors->first($key))->filter()->first();
                @endphp
                @if ($deliveryError)
                    <x-feedback.alert tone="danger" class="mb-4" role="alert">{{ $deliveryError }}</x-feedback.alert>
                @endif

                @if (($canRecordDelivery ?? false) && $awaitingOutcome > 0)
                    <form method="post" action="{{ route('orders.deliveries.store', $order) }}" class="space-y-4">
                        @csrf
                        <input type="hidden" name="idempotency_key" value="{{ (string) str()->uuid() }}">

                        <x-tables.data-table :empty="false">
                            <x-tables.table>
                                <x-tables.table-header>
                                    <x-tables.table-row>
                                        <x-tables.table-cell header>Product</x-tables.table-cell>
                                        <x-tables.table-cell header class="text-right">Issued</x-tables.table-cell>
                                        <x-tables.table-cell header class="text-right">Delivered</x-tables.table-cell>
                                        <x-tables.table-cell header class="text-right">Failed</x-tables.table-cell>
                                        <x-tables.table-cell header class="text-right">Record now</x-tables.table-cell>
                                    </x-tables.table-row>
                                </x-tables.table-header>
                                <tbody>
                                    @foreach ($order->items as $index => $item)
                                        @php $itemAwaiting = $item->awaitingDeliveryOutcomeQuantity(); @endphp
                                        <x-tables.table-row>
                                            <x-tables.table-cell>
                                                <div class="font-medium text-foreground">{{ $item->product_name }}</div>
                                                @if ($item->variant_name)
                                                    <div class="text-helper">{{ $item->variant_name }}</div>
                                                @endif
                                            </x-tables.table-cell>
                                            <x-tables.table-cell class="text-right font-financial">{{ $item->fulfilled_quantity }}</x-tables.table-cell>
                                            <x-tables.table-cell class="text-right font-financial">{{ $item->delivered_quantity }}</x-tables.table-cell>
                                            <x-tables.table-cell class="text-right font-financial">{{ $item->failed_delivery_quantity }}</x-tables.table-cell>
                                            <x-tables.table-cell class="text-right">
                                                @if ($itemAwaiting > 0)
                                                    <input type="hidden" name="lines[{{ $index }}][order_item_id]" value="{{ $item->id }}">
                                                    <x-forms.input
                                                        type="number"
                                                        min="0"
                                                        max="{{ $itemAwaiting }}"
                                                        step="1"
                                                        class="ml-auto max-w-24 text-right"
                                                        name="lines[{{ $index }}][quantity]"
                                                        id="delivery-qty-{{ $item->id }}"
                                                        aria-label="Delivery quantity for {{ $item->product_name }}"
                                                        value="{{ $itemAwaiting }}"
                                                    />
                                                @else
                                                    <span class="text-helper">—</span>
                                                @endif
                                            </x-tables.table-cell>
                                        </x-tables.table-row>
                                    @endforeach
                                </tbody>
                            </x-tables.table>
                        </x-tables.data-table>

                        <div class="grid gap-4 md:grid-cols-3">
                            <div class="flex flex-col gap-1.5">
                                <label for="delivery-outcome" class="text-label">Outcome</label>
                                <x-forms.select
                                    name="outcome"
                                    id="delivery-outcome"
                                    :value="old('outcome', 'delivered')"
                                    :options="[
                                        ['value' => 'delivered', 'label' => 'Delivered'],
                                        ['value' => 'failed', 'label' => 'Delivery failed'],
                                    ]"
                                />
                            </div>
                            <div class="flex flex-col gap-1.5">
                                <label for="delivery-occurred-at" class="text-label">Date and time ({{ $deliveryTimezone }})</label>
                                <x-forms.input
                                    type="datetime-local"
                                    name="occurred_at"
                                    id="delivery-occurred-at"
                                    min="{{ $deliveryNow->copy()->subDays(\App\Domain\Delivery\Services\OrderDeliveryService::MAX_BACKDATE_DAYS)->format('Y-m-d\TH:i') }}"
                                    max="{{ $deliveryNow->format('Y-m-d\TH:i') }}"
                                    value="{{ old('occurred_at', $deliveryNow->format('Y-m-d\TH:i')) }}"
                                />
                            </div>
                            <div class="flex flex-col gap-1.5">
                                <label for="delivery-reason" class="text-label">Reason (required if failed)</label>
                                <x-forms.input type="text" name="reason" id="delivery-reason" maxlength="120" value="{{ old('reason') }}" />
                            </div>
                        </div>
                        <div class="flex flex-col gap-1.5">
                            <label for="delivery-notes" class="text-label">Note (optional)</label>
                            <x-forms.textarea name="notes" id="delivery-notes" maxlength="500" rows="2">{{ old('notes') }}</x-forms.textarea>
                        </div>
                        <div class="flex flex-col items-end gap-1">
                            <x-ui.button type="submit">Record delivery outcome</x-ui.button>
                            <p class="text-helper">Recorded outcomes cannot be edited. Failed deliveries do not restore stock. Up to {{ \App\Domain\Delivery\Services\OrderDeliveryService::MAX_BACKDATE_DAYS }} days back.</p>
                        </div>
                    </form>
                @elseif ($awaitingOutcome === 0 && $order->outstandingQuantity() > 0 && ! $order->isDeliveryComplete())
                    <p class="text-helper">Fulfil items before recording delivery outcomes.</p>
                @endif

                @if ($errors->has('delivery_correction'))
                    <x-feedback.alert tone="danger" class="mt-4" role="alert">{{ $errors->first('delivery_correction') }}</x-feedback.alert>
                @endif
                @if ($errors->has('return_receipt'))
                    <x-feedback.alert tone="danger" class="mt-4" role="alert">{{ $errors->first('return_receipt') }}</x-feedback.alert>
                @endif

                @if ($order->deliveryOutcomes->isNotEmpty())
                    @php
                        $voidedOutcomeIds = $order->deliveryOutcomes
                            ->where('outcome', \App\Domain\Delivery\Enums\DeliveryOutcome::Voided)
                            ->pluck('corrects_outcome_id')
                            ->map(fn ($id) => (int) $id)
                            ->all();
                    @endphp
                    <ul class="mt-6 space-y-2 text-sm">
                        @foreach ($order->deliveryOutcomes as $deliveryOutcome)
                            @php
                                $isVoided = in_array((int) $deliveryOutcome->id, $voidedOutcomeIds, true);
                                $isVoid = $deliveryOutcome->outcome === \App\Domain\Delivery\Enums\DeliveryOutcome::Voided;
                                $activeRedeliveries = $order->deliveryOutcomes->filter(fn ($other) => $other->outcome === \App\Domain\Delivery\Enums\DeliveryOutcome::Redelivered
                                    && (int) $other->corrects_outcome_id === (int) $deliveryOutcome->id
                                    && ! in_array((int) $other->id, $voidedOutcomeIds, true));
                                $outcomeReceipts = $order->returnReceipts->where('order_delivery_outcome_id', $deliveryOutcome->id);
                                $redeliverable = [];
                                $returnable = [];
                                if ($deliveryOutcome->outcome === \App\Domain\Delivery\Enums\DeliveryOutcome::Failed && ! $isVoided) {
                                    foreach ($deliveryOutcome->lines as $failedLine) {
                                        $done = $activeRedeliveries->flatMap->lines->where('order_item_id', $failedLine->order_item_id)->sum('quantity');
                                        $returned = $outcomeReceipts->flatMap->lines->where('order_item_id', $failedLine->order_item_id)->sum('received_quantity');
                                        $left = min(
                                            (int) $failedLine->quantity - (int) $done - (int) $returned,
                                            (int) ($failedLine->orderItem?->returnableFailedQuantity() ?? 0),
                                        );
                                        if ($left > 0) {
                                            $redeliverable[] = ['line' => $failedLine, 'left' => $left];
                                            $returnable[] = ['line' => $failedLine, 'left' => $left];
                                        }
                                    }
                                }
                                $canVoid = ! $isVoid && ! $isVoided && $activeRedeliveries->isEmpty() && $outcomeReceipts->isEmpty();
                            @endphp
                            <li class="rounded-lg border border-border bg-secondary-50/30 px-3 py-2.5" id="delivery-outcome-{{ $deliveryOutcome->id }}">
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-ui.badge :tone="$deliveryOutcome->outcome->tone()">{{ $deliveryOutcome->outcome->label() }}</x-ui.badge>
                                    @if ($isVoided)
                                        <x-ui.badge tone="neutral">Voided</x-ui.badge>
                                    @endif
                                    <span class="text-helper">
                                        #{{ $deliveryOutcome->id }}
                                        · {{ $deliveryOutcome->occurred_at?->timezone($deliveryTimezone)->format('Y-m-d H:i') }}
                                        · {{ $deliveryOutcome->source->label() }}
                                        @if ($deliveryOutcome->recordedByUser) · {{ $deliveryOutcome->recordedByUser->name }} @endif
                                        @if ($deliveryOutcome->corrects_outcome_id) · corrects #{{ $deliveryOutcome->corrects_outcome_id }} @endif
                                    </span>
                                </div>
                                <p class="mt-1 text-helper">
                                    @foreach ($deliveryOutcome->lines as $deliveryLine)
                                        {{ $deliveryLine->orderItem?->product_name }} × {{ $deliveryLine->quantity }}@unless ($loop->last), @endunless
                                    @endforeach
                                </p>
                                @if ($deliveryOutcome->reason)
                                    <p class="mt-1 text-helper">Reason: {{ $deliveryOutcome->reason }}</p>
                                @endif
                                @if ($deliveryOutcome->notes)
                                    <p class="mt-1 text-helper">Note: {{ $deliveryOutcome->notes }}</p>
                                @endif

                                @if (($canCorrectDelivery ?? false) && ($canVoid || $redeliverable !== []))
                                    <details class="mt-2">
                                        <summary class="cursor-pointer text-helper">Correct this outcome</summary>
                                        <div class="mt-2 space-y-3">
                                            @if ($redeliverable !== [])
                                                <form method="post" action="{{ route('orders.deliveries.redeliver', [$order, $deliveryOutcome->id]) }}" class="space-y-2">
                                                    @csrf
                                                    <input type="hidden" name="idempotency_key" value="{{ (string) str()->uuid() }}">
                                                    @foreach ($redeliverable as $index => $entry)
                                                        <div class="flex items-center justify-between gap-3">
                                                            <label for="redeliver-{{ $deliveryOutcome->id }}-{{ $entry['line']->order_item_id }}" class="text-sm">{{ $entry['line']->orderItem?->product_name }} <span class="text-helper">({{ $entry['left'] }} failed)</span></label>
                                                            <input type="hidden" name="lines[{{ $index }}][order_item_id]" value="{{ $entry['line']->order_item_id }}">
                                                            <x-forms.input type="number" min="0" max="{{ $entry['left'] }}" step="1" class="max-w-24 text-right" name="lines[{{ $index }}][quantity]" id="redeliver-{{ $deliveryOutcome->id }}-{{ $entry['line']->order_item_id }}" value="{{ $entry['left'] }}" />
                                                        </div>
                                                    @endforeach
                                                    <x-forms.input type="datetime-local" name="occurred_at" aria-label="Re-delivery date and time" min="{{ $deliveryNow->copy()->subDays(\App\Domain\Delivery\Services\OrderDeliveryService::MAX_BACKDATE_DAYS)->format('Y-m-d\TH:i') }}" max="{{ $deliveryNow->format('Y-m-d\TH:i') }}" value="{{ $deliveryNow->format('Y-m-d\TH:i') }}" />
                                                    <x-forms.input type="text" name="reason" maxlength="120" required placeholder="Reason for re-delivery" aria-label="Reason for re-delivery" />
                                                    <div class="flex justify-end">
                                                        <x-ui.button type="submit" variant="secondary">Record re-delivery</x-ui.button>
                                                    </div>
                                                </form>
                                            @endif
                                            @if ($canVoid)
                                                <form method="post" action="{{ route('orders.deliveries.void', [$order, $deliveryOutcome->id]) }}" class="space-y-2">
                                                    @csrf
                                                    <input type="hidden" name="idempotency_key" value="{{ (string) str()->uuid() }}">
                                                    <x-forms.input type="text" name="reason" maxlength="120" required placeholder="Reason for voiding" aria-label="Reason for voiding" />
                                                    <div class="flex justify-end">
                                                        <x-ui.button type="submit" variant="secondary">Void outcome</x-ui.button>
                                                    </div>
                                                </form>
                                            @endif
                                            <p class="text-helper">Corrections are added as new records; this outcome stays in the history. Corrections do not change stock.</p>
                                        </div>
                                    </details>
                                @endif

                                @if (($canReceiveReturn ?? false) && $returnable !== [])
                                    <details class="mt-2" @if ($errors->has('return_receipt')) open @endif>
                                        <summary class="cursor-pointer text-helper">Record return receipt</summary>
                                        <form method="post" action="{{ route('orders.return-receipts.store', [$order, $deliveryOutcome->id]) }}" class="mt-2 space-y-2">
                                            @csrf
                                            <input type="hidden" name="idempotency_key" value="{{ (string) str()->uuid() }}">
                                            @foreach ($returnable as $index => $entry)
                                                <div class="grid gap-2 md:grid-cols-[1fr_auto_auto] md:items-center">
                                                    <label class="text-sm" for="return-received-{{ $deliveryOutcome->id }}-{{ $entry['line']->order_item_id }}">{{ $entry['line']->orderItem?->product_name }} <span class="text-helper">({{ $entry['left'] }} failed, not yet returned)</span></label>
                                                    <x-forms.input type="number" min="0" max="{{ $entry['left'] }}" step="1" class="max-w-24 text-right" name="lines[{{ $index }}][received_quantity]" id="return-received-{{ $deliveryOutcome->id }}-{{ $entry['line']->order_item_id }}" value="{{ $entry['left'] }}" aria-label="Received quantity for {{ $entry['line']->orderItem?->product_name }}" />
                                                    <x-forms.input type="number" min="0" max="{{ $entry['left'] }}" step="1" class="max-w-24 text-right" name="lines[{{ $index }}][sellable_quantity]" id="return-sellable-{{ $deliveryOutcome->id }}-{{ $entry['line']->order_item_id }}" value="{{ $entry['left'] }}" aria-label="Sellable quantity for {{ $entry['line']->orderItem?->product_name }}" />
                                                    <input type="hidden" name="lines[{{ $index }}][order_item_id]" value="{{ $entry['line']->order_item_id }}">
                                                </div>
                                            @endforeach
                                            <p class="text-helper">Received is the quantity physically back. Sellable is the quantity approved to return to stock. Unsellable received units stay out of available stock.</p>
                                            <x-forms.input type="datetime-local" name="occurred_at" aria-label="Return receipt date and time" min="{{ $deliveryNow->copy()->subDays(\App\Domain\Delivery\Services\OrderDeliveryService::MAX_BACKDATE_DAYS)->format('Y-m-d\TH:i') }}" max="{{ $deliveryNow->format('Y-m-d\TH:i') }}" value="{{ $deliveryNow->format('Y-m-d\TH:i') }}" />
                                            <x-forms.input type="text" name="reason" maxlength="120" required placeholder="Reason for the return receipt" aria-label="Reason for the return receipt" />
                                            <x-forms.textarea name="notes" maxlength="500" rows="2" placeholder="Condition notes (optional)" aria-label="Return receipt notes">{{ old('notes') }}</x-forms.textarea>
                                            <div class="flex justify-end">
                                                <x-ui.button type="submit" variant="secondary">Record return receipt</x-ui.button>
                                            </div>
                                        </form>
                                    </details>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($order->returnReceipts->isNotEmpty())
                    <ul class="mt-6 space-y-2 text-sm">
                        @foreach ($order->returnReceipts as $receipt)
                            <li class="rounded-lg border border-border bg-secondary-50/30 px-3 py-2.5">
                                <div class="flex flex-wrap items-center gap-2">
                                    <x-ui.badge tone="neutral">Return receipt</x-ui.badge>
                                    <span class="text-helper">
                                        #{{ $receipt->id }}
                                        · failed delivery #{{ $receipt->order_delivery_outcome_id }}
                                        · {{ $receipt->occurred_at?->timezone($deliveryTimezone)->format('Y-m-d H:i') }}
                                        @if ($receipt->recordedByUser) · {{ $receipt->recordedByUser->name }} @endif
                                    </span>
                                </div>
                                <p class="mt-1 text-helper">
                                    @foreach ($receipt->lines as $receiptLine)
                                        {{ $receiptLine->orderItem?->product_name }} received × {{ $receiptLine->received_quantity }}, sellable × {{ $receiptLine->sellable_quantity }}@unless ($loop->last); @endunless
                                    @endforeach
                                </p>
                                @if ($receipt->reason)
                                    <p class="mt-1 text-helper">Reason: {{ $receipt->reason }}</p>
                                @endif
                                @if ($receipt->notes)
                                    <p class="mt-1 text-helper">Note: {{ $receipt->notes }}</p>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-layout.section>

            @php
                $paymentState = $order->paymentState();
                $fulfilledUnits = $order->totalFulfilledQuantity();
                $hasOutstanding = \App\Domain\Orders\Support\Money::compare((string) $outstandingAmount, '0.00') > 0;
                $openIsPending = $openPayment?->status === \App\Domain\Payments\Enums\OrderPaymentStatus::Pending;
                $paymentErrorKeys = ['payment', 'amount', 'reference', 'evidence', 'decision', 'notes'];
                $paymentError = collect($paymentErrorKeys)->map(fn ($key) => $errors->first($key))->filter()->first();
            @endphp

            <x-layout.section title="Payment" class="mb-6" id="payment">
                <div class="mb-4 flex flex-wrap items-center gap-3">
                    <x-ui.badge :tone="$paymentState->tone()">{{ $paymentState->label() }}</x-ui.badge>
                    <span class="text-helper">
                        Paid <x-ui.money :amount="$paidAmount" :code="$currency" size="sm" class="text-muted" />
                        · Outstanding <x-ui.money :amount="$outstandingAmount" :code="$currency" size="sm" class="text-muted" />.
                        Payment is tracked separately from order status; confirmation does not mean paid.
                    </span>
                </div>

                @if ($paymentError)
                    <x-feedback.alert tone="danger" class="mb-4" role="alert">{{ $paymentError }}</x-feedback.alert>
                @endif

                @if ($order->payments->isEmpty())
                    <p class="mb-4 text-helper">No payment records yet.</p>
                @else
                    <ul class="mb-4 space-y-3 text-sm">
                        @foreach ($order->payments as $payment)
                            <li class="rounded-lg border border-border bg-secondary-50/30 px-3 py-2.5">
                                <div class="flex flex-wrap items-center gap-2">
                                    <span class="font-medium text-foreground">Payment #{{ $payment->id }}</span>
                                    <x-ui.badge :tone="$payment->status->tone()">{{ $payment->status->label() }}</x-ui.badge>
                                    <span class="text-helper">{{ $payment->method->label() }}</span>
                                    <x-ui.money :amount="$payment->amount" :code="$payment->currency" size="sm" />
                                </div>
                                <div class="mt-1 text-helper">
                                    @if ($payment->reference) Reference {{ $payment->reference }} · @endif
                                    @if ($payment->recordedByUser) Recorded by {{ $payment->recordedByUser->name }} · @endif
                                    @if ($payment->paid_at) Paid {{ $payment->paid_at->timezone(config('app.timezone'))->format('Y-m-d H:i') }} · @endif
                                    @if ($payment->decidedByUser)
                                        Decided by {{ $payment->decidedByUser->name }}
                                        @if ($payment->decided_at) {{ $payment->decided_at->timezone(config('app.timezone'))->format('Y-m-d H:i') }} @endif
                                    @endif
                                </div>
                                @if ($payment->decision_notes)
                                    <p class="mt-1 text-helper">Notes: {{ $payment->decision_notes }}</p>
                                @endif
                                @if ($payment->evidence_path && $canReviewPayment)
                                    <p class="mt-1 text-helper">
                                        Evidence:
                                        <a href="{{ route('payments.evidence', $payment) }}" class="text-primary-700 hover:underline">
                                            {{ $payment->evidence_original_name ?: 'Download evidence' }}
                                        </a>
                                        (customer evidence is not proof of payment until staff decide)
                                    </p>
                                @endif

                                @if ($canReviewPayment && $payment->status === \App\Domain\Payments\Enums\OrderPaymentStatus::UnderReview)
                                    <form method="post" action="{{ route('payments.decide', $payment) }}" class="mt-3 grid gap-3 sm:grid-cols-3 sm:items-end">
                                        @csrf
                                        <div class="flex flex-col gap-1.5">
                                            <label for="decision-{{ $payment->id }}" class="text-label">Decision</label>
                                            <x-forms.select
                                                name="decision"
                                                id="decision-{{ $payment->id }}"
                                                :options="[
                                                    ['value' => 'paid', 'label' => 'Mark paid'],
                                                    ['value' => 'rejected', 'label' => 'Reject evidence'],
                                                    ['value' => 'insufficient', 'label' => 'Insufficient amount'],
                                                ]"
                                            />
                                        </div>
                                        <div class="flex flex-col gap-1.5">
                                            <label for="decision-notes-{{ $payment->id }}" class="text-label">Notes (optional)</label>
                                            <x-forms.input type="text" name="notes" id="decision-notes-{{ $payment->id }}" maxlength="2000" />
                                        </div>
                                        <div>
                                            <x-ui.button type="submit">Record decision</x-ui.button>
                                        </div>
                                    </form>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif

                @if ($canRecordPayment && $hasOutstanding)
                    @if ($openIsPending || $openPayment === null)
                        <div class="grid gap-6 lg:grid-cols-2">
                            <div>
                                <p class="mb-2 text-sm font-medium text-foreground">Record COD collection</p>
                                @if ($fulfilledUnits > 0)
                                    <form method="post" action="{{ route('orders.payments.cod-collect', $order) }}" class="space-y-3">
                                        @csrf
                                        <input type="hidden" name="idempotency_key" value="{{ old('idempotency_key', (string) str()->uuid()) }}">
                                        <div class="flex flex-col gap-1.5">
                                            <label for="cod-amount" class="text-label">Amount collected</label>
                                            <x-forms.input type="text" inputmode="decimal" name="amount" id="cod-amount" value="{{ old('amount', $outstandingAmount) }}" required />
                                        </div>
                                        <div class="flex flex-col gap-1.5">
                                            <label for="cod-reference" class="text-label">Receipt reference (optional)</label>
                                            <x-forms.input type="text" name="reference" id="cod-reference" maxlength="120" value="{{ old('reference') }}" />
                                        </div>
                                        <x-ui.button type="submit">Record COD collection</x-ui.button>
                                        <p class="text-helper">Collected against {{ $fulfilledUnits }} fulfilled unit(s). Only staff can record collection.</p>
                                    </form>
                                @else
                                    <p class="text-helper">COD collection can be recorded once at least one item has been fulfilled.</p>
                                @endif
                            </div>

                            <div>
                                <p class="mb-2 text-sm font-medium text-foreground">Bank-transfer evidence</p>
                                <form method="post" action="{{ route('orders.payments.bank-evidence', $order) }}" enctype="multipart/form-data" class="space-y-3">
                                    @csrf
                                    <input type="hidden" name="idempotency_key" value="{{ (string) str()->uuid() }}">
                                    <div class="flex flex-col gap-1.5">
                                        <label for="bank-evidence" class="text-label">Evidence (JPG, PNG or PDF, max 5 MB)</label>
                                        <input
                                            type="file"
                                            name="evidence"
                                            id="bank-evidence"
                                            accept=".jpg,.jpeg,.png,.pdf,image/jpeg,image/png,application/pdf"
                                            required
                                            class="block w-full text-sm text-foreground"
                                        >
                                    </div>
                                    <div class="flex flex-col gap-1.5">
                                        <label for="bank-amount" class="text-label">Amount transferred (optional)</label>
                                        <x-forms.input type="text" inputmode="decimal" name="amount" id="bank-amount" value="{{ old('amount') }}" />
                                    </div>
                                    <div class="flex flex-col gap-1.5">
                                        <label for="bank-reference" class="text-label">Bank reference (optional)</label>
                                        <x-forms.input type="text" name="reference" id="bank-reference" maxlength="120" value="{{ old('reference') }}" />
                                    </div>
                                    <x-ui.button type="submit" variant="secondary">Submit for review</x-ui.button>
                                    <p class="text-helper">Evidence is not payment. The order stays unpaid until staff mark it paid.</p>
                                </form>
                            </div>
                        </div>
                    @endif
                @elseif ($hasOutstanding === false && $order->payments->isNotEmpty())
                    <p class="text-helper">No outstanding balance.</p>
                @endif
            </x-layout.section>
        @endif

        <p class="text-helper">
            Draft, proposed, and confirmed orders do not deduct inventory at confirmation.
            Stock effects require fulfilment issue after confirmation.
        </p>
    </x-layout.content-container>
</x-layout.app>

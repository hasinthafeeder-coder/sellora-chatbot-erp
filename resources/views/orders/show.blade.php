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
                                <a href="{{ route('conversations.show', $order->conversation_id) }}" class="text-primary-700 hover:underline">
                                    #{{ $order->conversation_id }}
                                </a>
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
                $outstandingTotal = $order->outstandingQuantity();
            @endphp

            <x-layout.section title="Fulfilment" class="mb-6">
                <div class="mb-4 flex flex-wrap items-center gap-3">
                    <x-ui.badge :tone="$fulfilmentState->tone()">{{ $fulfilmentState->label() }}</x-ui.badge>
                    <span class="text-helper">
                        {{ $order->totalFulfilledQuantity() }} of {{ $order->totalOrderedQuantity() }} units fulfilled
                        · {{ $outstandingTotal }} remaining. Fulfilment is tracked separately from order status.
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
                                    @php $remaining = $item->outstandingQuantity(); @endphp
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

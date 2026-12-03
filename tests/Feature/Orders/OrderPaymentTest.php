<?php

namespace Tests\Feature\Orders;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Fulfilment\Services\FulfilmentService;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Payments\Enums\OrderPaymentMethod;
use App\Domain\Payments\Enums\OrderPaymentState;
use App\Domain\Payments\Enums\OrderPaymentStatus;
use App\Domain\Payments\Exceptions\PaymentException;
use App\Domain\Payments\Models\OrderPayment;
use App\Domain\Payments\Services\OrderPaymentService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\StaffInbox\Enums\StaffInboxItemStatus;
use App\Domain\StaffInbox\Enums\StaffInboxItemType;
use App\Domain\StaffInbox\Models\StaffInboxItem;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Task 32 Phase C — payments (Decision 9 / spec §7.3).
 */
class OrderPaymentTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    private const DISK = 'payment_evidence';

    public function test_confirm_leaves_payment_unpaid_with_a_pending_record(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Pay Confirm', 'pay-confirm');
        $this->seedStock($business, $variant, 10, 'pay-confirm-open');

        $order = $this->confirmedOrder($business, $user, $variant, 2, 'pay-confirm-1', 'COD');

        $order = $order->fresh();
        $this->assertSame(OrderStatus::Confirmed, $order->status);
        $this->assertSame('unpaid', $order->payment_status);
        $this->assertSame(OrderPaymentState::Unpaid, $order->paymentState());

        $payments = OrderPayment::query()->where('order_id', $order->id)->get();
        $this->assertCount(1, $payments);
        $payment = $payments->first();
        $this->assertSame(OrderPaymentStatus::Pending, $payment->status);
        $this->assertSame(OrderPaymentMethod::Cod, $payment->method);
        $this->assertSame('200.00', (string) $payment->amount);
        $this->assertSame($business->currency ?: 'LKR', $payment->currency);
        $this->assertNull($payment->paid_at);
        $this->assertSame(0, OrderPayment::query()->where('status', 'paid')->count());

        // ensurePendingPayment is idempotent: still exactly one open record.
        $again = app(OrderPaymentService::class)->ensurePendingPayment($business, $order);
        $this->assertSame($payment->id, $again->id);
        $this->assertSame(1, OrderPayment::query()->where('order_id', $order->id)->count());
    }

    public function test_payment_method_normalisation(): void
    {
        $this->assertSame(OrderPaymentMethod::Cod, OrderPaymentMethod::normalize('COD'));
        $this->assertSame(OrderPaymentMethod::Cod, OrderPaymentMethod::normalize('Cash on delivery'));
        $this->assertSame(OrderPaymentMethod::BankTransfer, OrderPaymentMethod::normalize('Bank transfer'));
        $this->assertSame(OrderPaymentMethod::BankTransfer, OrderPaymentMethod::normalize('bank_deposit'));
        $this->assertSame(OrderPaymentMethod::Other, OrderPaymentMethod::normalize('Card'));
        $this->assertSame(OrderPaymentMethod::Other, OrderPaymentMethod::normalize(null));
    }

    public function test_cod_collect_marks_paid_with_audit_and_duplicate_reference_is_safe(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Cod Shop', 'cod-shop');
        $this->seedStock($business, $variant, 10, 'cod-open');
        $order = $this->confirmedOrder($business, $user, $variant, 2, 'cod-order-1', 'COD');
        $this->fulfilAll($business, $order, $user, 'cod-batch-1');

        $service = app(OrderPaymentService::class);
        $payment = $service->recordCodCollection($business, $order, $user, [
            'amount' => '200',
            'reference' => 'RCPT-1',
            'idempotency_key' => 'cod-collect-1',
        ]);

        $this->assertSame(OrderPaymentStatus::Paid, $payment->status);
        $this->assertSame(OrderPaymentMethod::Cod, $payment->method);
        $this->assertSame('200.00', (string) $payment->amount);
        $this->assertSame($user->id, $payment->recorded_by_user_id);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame('RCPT-1', $payment->reference);
        $this->assertSame('paid', $order->fresh()->payment_status);

        // Replay with the same reference/key returns the existing record.
        $replay = $service->recordCodCollection($business, $order, $user, [
            'amount' => '200.00',
            'reference' => 'RCPT-1',
        ]);
        $this->assertSame($payment->id, $replay->id);
        $this->assertSame(1, OrderPayment::query()->where('status', 'paid')->count());

        // Same reference with a different amount is a conflict, nothing changes.
        try {
            $service->recordCodCollection($business, $order, $user, ['amount' => '150.00', 'reference' => 'RCPT-1']);
            $this->fail('Expected PaymentException');
        } catch (PaymentException) {
            // expected
        }
        $this->assertSame(1, OrderPayment::query()->where('status', 'paid')->count());
    }

    public function test_cod_reference_reused_on_another_order_conflicts(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Ref Shop', 'ref-shop');
        $this->seedStock($business, $variant, 10, 'ref-open');
        $orderA = $this->confirmedOrder($business, $user, $variant, 1, 'ref-order-a', 'COD');
        $orderB = $this->confirmedOrder($business, $user, $variant, 1, 'ref-order-b', 'COD');
        $this->fulfilAll($business, $orderA, $user, 'ref-batch-a');
        $this->fulfilAll($business, $orderB, $user, 'ref-batch-b');

        $service = app(OrderPaymentService::class);
        $service->recordCodCollection($business, $orderA, $user, ['amount' => '100.00', 'reference' => 'DUP-1']);

        $this->expectException(PaymentException::class);
        $service->recordCodCollection($business, $orderB, $user, ['amount' => '100.00', 'reference' => 'DUP-1']);
    }

    public function test_cod_collection_requires_fulfilled_quantity_and_rejects_over_collection(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Gate Shop', 'gate-shop');
        $this->seedStock($business, $variant, 10, 'gate-open');
        $order = $this->confirmedOrder($business, $user, $variant, 2, 'gate-order', 'COD');
        $service = app(OrderPaymentService::class);

        try {
            $service->recordCodCollection($business, $order, $user, ['amount' => '100.00']);
            $this->fail('Expected PaymentException before fulfilment');
        } catch (PaymentException) {
            // expected
        }
        $this->assertSame(0, OrderPayment::query()->where('status', 'paid')->count());

        $this->fulfilAll($business, $order, $user, 'gate-batch');

        try {
            $service->recordCodCollection($business, $order, $user, ['amount' => '200.01']);
            $this->fail('Expected PaymentException for over-collection');
        } catch (PaymentException) {
            // expected
        }

        try {
            $service->recordCodCollection($business, $order, $user, ['amount' => '0']);
            $this->fail('Expected PaymentException for zero amount');
        } catch (PaymentException) {
            // expected
        }

        $this->assertSame(0, OrderPayment::query()->where('status', 'paid')->count());
        $this->assertSame('unpaid', $order->fresh()->payment_status);
    }

    public function test_partial_cod_collection_keeps_remainder_pending(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Partial Pay', 'partial-pay');
        $this->seedStock($business, $variant, 10, 'partial-pay-open');
        $order = $this->confirmedOrder($business, $user, $variant, 2, 'partial-pay-order', 'COD');
        $this->fulfilAll($business, $order, $user, 'partial-pay-batch');

        $service = app(OrderPaymentService::class);
        $service->recordCodCollection($business, $order, $user, ['amount' => '120.00', 'reference' => 'PART-1']);

        $order = $order->fresh();
        $this->assertSame('partially_paid', $order->payment_status);
        $this->assertSame('120.00', $service->paidAmount($order));
        $this->assertSame('80.00', $service->outstandingAmount($order));

        $open = $service->openPayment($order);
        $this->assertNotNull($open);
        $this->assertSame(OrderPaymentStatus::Pending, $open->status);
        $this->assertSame('80.00', (string) $open->amount);

        $service->recordCodCollection($business, $order, $user, ['amount' => '80.00', 'reference' => 'PART-2']);

        $order = $order->fresh();
        $this->assertSame('paid', $order->payment_status);
        $this->assertNull($service->openPayment($order));
        $this->assertSame('0.00', $service->outstandingAmount($order));
    }

    public function test_bank_evidence_goes_under_review_not_paid_then_staff_marks_paid(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Bank Shop', 'bank-shop');
        $this->seedStock($business, $variant, 10, 'bank-open');
        $order = $this->confirmedOrder($business, $user, $variant, 2, 'bank-order', 'Bank transfer');
        $service = app(OrderPaymentService::class);

        $payment = $service->submitBankTransferEvidence($business, $order, $user, [
            'evidence_path' => $business->id.'/'.$order->id.'/proof.png',
            'evidence_original_name' => 'proof.png',
            'reference' => 'BANK-1',
            'idempotency_key' => 'bank-submit-1',
        ]);

        $this->assertSame(OrderPaymentStatus::UnderReview, $payment->status);
        $this->assertSame(OrderPaymentMethod::BankTransfer, $payment->method);
        $this->assertNull($payment->paid_at);
        $this->assertSame('under_review', $order->fresh()->payment_status);
        $this->assertSame(0, OrderPayment::query()->where('status', 'paid')->count());

        // A second submission while under review is rejected.
        try {
            $service->submitBankTransferEvidence($business, $order, $user, [
                'evidence_path' => $business->id.'/'.$order->id.'/proof2.png',
            ]);
            $this->fail('Expected PaymentException');
        } catch (PaymentException) {
            // expected
        }

        $decided = $service->decideBankTransfer($business, $payment, $user, 'paid', 'Matches statement');

        $this->assertSame(OrderPaymentStatus::Paid, $decided->status);
        $this->assertSame($user->id, $decided->decided_by_user_id);
        $this->assertNotNull($decided->decided_at);
        $this->assertNotNull($decided->paid_at);
        $this->assertSame('Matches statement', $decided->decision_notes);
        $this->assertSame('paid', $order->fresh()->payment_status);

        // Same decision replayed is idempotent; a conflicting decision is refused.
        $this->assertSame($decided->id, $service->decideBankTransfer($business, $decided, $user, 'paid')->id);
        try {
            $service->decideBankTransfer($business, $decided, $user, 'rejected');
            $this->fail('Expected PaymentException');
        } catch (PaymentException) {
            // expected
        }
        $this->assertSame('paid', $order->fresh()->payment_status);
    }

    public function test_bank_evidence_rejected_and_insufficient_remain_unpaid(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Reject Shop', 'reject-shop');
        $this->seedStock($business, $variant, 10, 'reject-open');
        $order = $this->confirmedOrder($business, $user, $variant, 1, 'reject-order', 'Bank transfer');
        $service = app(OrderPaymentService::class);

        $first = $service->submitBankTransferEvidence($business, $order, $user, [
            'evidence_path' => $business->id.'/'.$order->id.'/a.png',
        ]);
        $service->decideBankTransfer($business, $first, $user, OrderPaymentStatus::Rejected, 'Blurry');

        $order = $order->fresh();
        $this->assertSame('unpaid', $order->payment_status);
        $this->assertSame(OrderPaymentStatus::Rejected, $first->fresh()->status);
        $this->assertNull($first->fresh()->paid_at);
        $this->assertSame('100.00', $service->outstandingAmount($order));

        // Customer can resubmit: a fresh record goes under review again.
        $second = $service->submitBankTransferEvidence($business, $order, $user, [
            'evidence_path' => $business->id.'/'.$order->id.'/b.png',
            'amount' => '40.00',
        ]);
        $this->assertNotSame($first->id, $second->id);
        $service->decideBankTransfer($business, $second, $user, 'insufficient', 'Short');

        $order = $order->fresh();
        $this->assertSame('unpaid', $order->payment_status);
        $this->assertSame(OrderPaymentStatus::Insufficient, $second->fresh()->status);
        $this->assertSame(0, OrderPayment::query()->where('status', 'paid')->count());
    }

    public function test_bank_evidence_inbox_item_is_deduplicated_and_resolved_on_decision(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Inbox Shop', 'inbox-shop');
        $this->seedStock($business, $variant, 10, 'inbox-open');
        $order = $this->confirmedOrder($business, $user, $variant, 1, 'inbox-order', 'Bank transfer');
        $service = app(OrderPaymentService::class);

        $payload = [
            'evidence_path' => $business->id.'/'.$order->id.'/p.png',
            'reference' => 'INBOX-1',
            'idempotency_key' => 'inbox-submit-1',
        ];

        $payment = $service->submitBankTransferEvidence($business, $order, $user, $payload);
        $replay = $service->submitBankTransferEvidence($business, $order, $user, $payload);
        $this->assertSame($payment->id, $replay->id);

        $items = StaffInboxItem::query()
            ->where('business_id', $business->id)
            ->where('type', StaffInboxItemType::PaymentReview->value)
            ->get();
        $this->assertCount(1, $items);
        $item = $items->first();
        $this->assertSame($order->id, $item->order_id);
        $this->assertSame('order_payment', $item->subject_type);
        $this->assertSame($payment->id, (int) $item->subject_id);
        $this->assertSame(StaffInboxItemStatus::Open, $item->status);
        $this->assertSame('disabled', $item->outbound_delivery_status);

        $service->decideBankTransfer($business, $payment, $user, 'rejected');

        $item = $item->fresh();
        $this->assertSame(StaffInboxItemStatus::Resolved, $item->status);
        $this->assertSame('disabled', $item->outbound_delivery_status);
        $this->assertSame(1, StaffInboxItem::query()->where('type', StaffInboxItemType::PaymentReview->value)->count());
    }

    public function test_cross_tenant_http_payment_actions_are_forbidden(): void
    {
        Storage::fake(self::DISK);

        [$userA, $businessA, $variantA] = $this->memberWithVariant('Tenant A', 'pay-a');
        [$userB, $businessB] = $this->memberWithBusiness('Tenant B', 'pay-b');
        $this->seedStock($businessA, $variantA, 10, 'tenant-open');
        $order = $this->confirmedOrder($businessA, $userA, $variantA, 1, 'tenant-order', 'Bank transfer');
        $this->fulfilAll($businessA, $order, $userA, 'tenant-batch');

        $payment = app(OrderPaymentService::class)->submitBankTransferEvidence($businessA, $order, $userA, [
            'evidence_path' => $businessA->id.'/'.$order->id.'/proof.png',
        ]);
        Storage::disk(self::DISK)->put($payment->evidence_path, 'x');

        $acting = fn () => $this->actingAs($userB)->withSession($this->businessSession($businessB));

        $acting()->post(route('orders.payments.cod-collect', $order), ['amount' => '100.00'])->assertForbidden();
        $acting()->post(route('orders.payments.bank-evidence', $order), [
            'evidence' => UploadedFile::fake()->image('proof.png'),
        ])->assertForbidden();
        $acting()->post(route('payments.decide', $payment), ['decision' => 'paid'])->assertForbidden();
        $acting()->get(route('payments.evidence', $payment))->assertForbidden();
        $acting()->get(route('orders.show', $order))->assertForbidden();

        $this->assertSame(OrderPaymentStatus::UnderReview, $payment->fresh()->status);
        $this->assertSame(0, OrderPayment::query()->where('status', 'paid')->count());

        // Service-level isolation as well.
        $this->expectException(PaymentException::class);
        app(OrderPaymentService::class)->decideBankTransfer($businessB, $payment, $userB, 'paid');
    }

    public function test_http_cod_collect_and_bank_evidence_flow_with_ui(): void
    {
        Storage::fake(self::DISK);

        [$user, $business, $variant] = $this->memberWithVariant('Http Pay', 'http-pay');
        $this->seedStock($business, $variant, 10, 'http-pay-open');
        $order = $this->confirmedOrder($business, $user, $variant, 2, 'http-pay-order', 'COD');

        $acting = fn () => $this->actingAs($user)->withSession($this->businessSession($business));

        $acting()->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Payment')
            ->assertSee('Unpaid')
            ->assertSee('COD collection can be recorded once at least one item has been fulfilled.')
            ->assertSee('Bank-transfer evidence');

        // COD before fulfilment is refused with an error.
        $acting()->post(route('orders.payments.cod-collect', $order), ['amount' => '100.00'])
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHasErrors('payment');

        $this->fulfilAll($business, $order, $user, 'http-pay-batch');

        $acting()->get(route('orders.show', $order))->assertSee('Record COD collection');

        $acting()->post(route('orders.payments.cod-collect', $order), [
            'amount' => '50.00',
            'reference' => 'HTTP-COD-1',
            'idempotency_key' => 'http-cod-key',
        ])->assertRedirect(route('orders.show', $order))->assertSessionHas('success');

        $this->assertSame('partially_paid', $order->fresh()->payment_status);

        // Mass-assignment style fields are refused.
        $acting()->post(route('orders.payments.cod-collect', $order), ['amount' => '10.00', 'status' => 'paid'])
            ->assertSessionHasErrors('status');
        $acting()->post(route('orders.payments.cod-collect', $order), ['amount' => 'abc'])
            ->assertSessionHasErrors('amount');

        // Bank evidence is stored privately and stays under review.
        $acting()->post(route('orders.payments.bank-evidence', $order), [
            'evidence' => UploadedFile::fake()->image('slip.png'),
            'amount' => '150.00',
            'reference' => 'HTTP-BANK-1',
            'idempotency_key' => 'http-bank-key',
        ])->assertRedirect(route('orders.show', $order))->assertSessionHas('success');

        $evidence = OrderPayment::query()->where('reference', 'HTTP-BANK-1')->firstOrFail();
        $this->assertSame(OrderPaymentStatus::UnderReview, $evidence->status);
        $this->assertStringStartsWith($business->id.'/'.$order->id.'/', $evidence->evidence_path);
        Storage::disk(self::DISK)->assertExists($evidence->evidence_path);
        $this->assertArrayNotHasKey('evidence_path', $evidence->toArray());
        $this->assertSame('under_review', $order->fresh()->payment_status);

        $acting()->get(route('orders.show', $order))
            ->assertOk()
            ->assertSee('Under review')
            ->assertSee('Record decision')
            ->assertSee('slip.png')
            ->assertDontSee($evidence->evidence_path);

        $acting()->get(route('payments.evidence', $evidence))->assertOk();

        $acting()->post(route('payments.decide', $evidence), ['decision' => 'paid', 'notes' => 'ok'])
            ->assertRedirect(route('orders.show', $order))
            ->assertSessionHas('success');

        $this->assertSame('paid', $order->fresh()->payment_status);
        $this->assertSame(OrderPaymentStatus::Paid, $evidence->fresh()->status);

        $acting()->post(route('payments.decide', $evidence), ['decision' => 'bogus'])
            ->assertSessionHasErrors('decision');
    }

    public function test_bank_evidence_rejects_bad_file_types_and_stores_nothing(): void
    {
        Storage::fake(self::DISK);

        [$user, $business, $variant] = $this->memberWithVariant('Mime Shop', 'mime-shop');
        $this->seedStock($business, $variant, 10, 'mime-open');
        $order = $this->confirmedOrder($business, $user, $variant, 1, 'mime-order', 'Bank transfer');

        $this->actingAs($user)->withSession($this->businessSession($business))
            ->post(route('orders.payments.bank-evidence', $order), [
                'evidence' => UploadedFile::fake()->create('evil.php', 10, 'application/x-php'),
            ])
            ->assertSessionHasErrors('evidence');

        $this->actingAs($user)->withSession($this->businessSession($business))
            ->post(route('orders.payments.bank-evidence', $order), [
                'evidence' => UploadedFile::fake()->create('huge.pdf', 6000, 'application/pdf'),
            ])
            ->assertSessionHasErrors('evidence');

        $this->assertSame([], Storage::disk(self::DISK)->allFiles());
        $this->assertSame(0, OrderPayment::query()->where('status', 'under_review')->count());
    }

    public function test_chatbot_and_customers_have_no_route_to_mark_paid_and_claims_are_ignored(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Claim Shop', 'claim-shop');
        $this->seedStock($business, $variant, 10, 'claim-open');

        // A chatbot-style proposal that *claims* payment in free text.
        $proposed = app(OrderService::class)->createProposed($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'customer_name' => 'Claimant',
            'payment_method' => 'Bank transfer - already paid, receipt sent',
            'idempotency_key' => 'claim-proposal',
        ], ['user' => $user]);

        $this->assertSame(OrderStatus::Proposed, $proposed->status);
        $this->assertSame('unpaid', $proposed->fresh()->payment_status);
        $this->assertSame(0, OrderPayment::query()->count());

        // Payments cannot be recorded against an unconfirmed order.
        try {
            app(OrderPaymentService::class)->submitBankTransferEvidence($business, $proposed, $user, [
                'evidence_path' => $business->id.'/'.$proposed->id.'/x.png',
            ]);
            $this->fail('Expected PaymentException');
        } catch (PaymentException) {
            // expected
        }

        $confirmed = app(OrderService::class)->confirm($business, $proposed, $user);
        $this->assertSame('unpaid', $confirmed->fresh()->payment_status);
        $this->assertSame(0, OrderPayment::query()->where('status', 'paid')->count());

        // Every payment route requires an authenticated business member.
        $paymentRoutes = collect(Route::getRoutes()->getRoutes())
            ->filter(fn ($route) => str_contains($route->uri(), 'payments'));
        $this->assertGreaterThanOrEqual(4, $paymentRoutes->count());
        foreach ($paymentRoutes as $route) {
            $this->assertContains('auth', $route->gatherMiddleware(), $route->uri().' must require auth');
            $this->assertContains('business.context', $route->gatherMiddleware(), $route->uri().' must require business context');
            $this->assertFalse(str_contains($route->uri(), 'webhook'), 'No webhook/public route may mark paid.');
        }

        // Guests (customers) are bounced.
        $this->post(route('orders.payments.cod-collect', $confirmed), ['amount' => '100.00'])
            ->assertRedirect();
        $this->post(route('payments.decide', OrderPayment::query()->first() ?? 1), ['decision' => 'paid'])
            ->assertRedirect();
        $this->assertSame(0, OrderPayment::query()->where('status', 'paid')->count());
    }

    public function test_orders_index_filters_by_status_and_shows_payment_and_fulfilment(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Index Shop', 'index-shop');
        $this->seedStock($business, $variant, 10, 'index-open');

        $draft = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'customer_name' => 'Draft Dana',
            'idempotency_key' => 'index-draft',
            'user' => $user,
        ]);
        $proposed = app(OrderService::class)->createProposed($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1]],
            'customer_name' => 'Proposal Priya',
            'payment_method' => 'COD',
            'idempotency_key' => 'index-proposed',
        ], ['user' => $user]);
        $confirmed = $this->confirmedOrder($business, $user, $variant, 1, 'index-confirmed', 'COD');
        $confirmed->forceFill(['customer_name' => 'Confirmed Chen'])->save();
        $this->fulfilAll($business, $confirmed, $user, 'index-batch');
        app(OrderPaymentService::class)->recordCodCollection($business, $confirmed, $user, ['amount' => '100.00']);

        // Another tenant's order never leaks into the list.
        [$other, $otherBusiness, $otherVariant] = $this->memberWithVariant('Other Shop', 'index-other');
        $this->seedStock($otherBusiness, $otherVariant, 5, 'index-other-open');
        $foreign = $this->confirmedOrder($otherBusiness, $other, $otherVariant, 1, 'index-foreign', 'COD');
        $foreign->forceFill(['customer_name' => 'Foreign Fay'])->save();

        $acting = fn () => $this->actingAs($user)->withSession($this->businessSession($business));

        $acting()->get(route('orders.index'))
            ->assertOk()
            ->assertSee('Draft Dana')
            ->assertSee('Proposal Priya')
            ->assertSee('Confirmed Chen')
            ->assertSee('Chatbot')
            ->assertSee('Fulfilled')
            ->assertSee('Paid')
            ->assertDontSee('Foreign Fay');

        $acting()->get(route('orders.index', ['status' => 'proposed']))
            ->assertOk()
            ->assertSee('Proposal Priya')
            ->assertDontSee('Draft Dana')
            ->assertDontSee('Confirmed Chen');

        $acting()->get(route('orders.index', ['status' => 'confirmed']))
            ->assertOk()
            ->assertSee('Confirmed Chen')
            ->assertDontSee('Proposal Priya');

        $acting()->get(route('orders.index', ['status' => 'draft']))
            ->assertOk()
            ->assertSee('Draft Dana')
            ->assertDontSee('Confirmed Chen');

        $acting()->get(route('orders.index', ['status' => 'confirmed', 'payment_status' => 'unpaid']))
            ->assertOk()
            ->assertDontSee('Confirmed Chen');

        $acting()->get(route('orders.index', ['payment_status' => 'paid']))
            ->assertOk()
            ->assertSee('Confirmed Chen');

        // Unknown filter values are ignored rather than erroring.
        $acting()->get(route('orders.index', ['status' => 'nonsense']))
            ->assertOk()
            ->assertSee('Draft Dana');

        $this->assertSame(OrderStatus::Draft, $draft->fresh()->status);
        $this->assertSame(OrderStatus::Proposed, $proposed->fresh()->status);
    }

    private function confirmedOrder(
        Business $business,
        User $user,
        ProductVariant $variant,
        int $quantity,
        string $key,
        ?string $paymentMethod = null,
    ): Order {
        $draft = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => $quantity]],
            'payment_method' => $paymentMethod,
            'user' => $user,
            'idempotency_key' => $key,
        ]);

        return app(OrderService::class)->confirm($business, $draft, $user)->load('items');
    }

    private function fulfilAll(Business $business, Order $order, User $user, string $key): void
    {
        $order->loadMissing('items');

        app(FulfilmentService::class)->fulfil($business, $order, $user, [
            'lines' => $order->items->map(fn ($item) => [
                'order_item_id' => $item->id,
                'quantity' => $item->quantity,
            ])->all(),
            'idempotency_key' => $key,
        ]);
    }

    private function seedStock(Business $business, ProductVariant $variant, int $quantity, string $key): void
    {
        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => $quantity,
            'idempotency_key' => $key,
        ]);
    }

    /**
     * @return array{0: User, 1: Business, 2: ProductVariant}
     */
    private function memberWithVariant(string $name, string $slug): array
    {
        [$user, $business] = $this->memberWithBusiness($name, $slug);
        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'PROD-'.$slug,
            'name' => 'Test Product',
            'description' => null,
            'is_active' => true,
        ]);
        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'VAR-'.$slug,
            'name' => 'Default',
            'price' => '100.00',
            'cost_price' => '1.00',
            'is_available' => true,
        ]);

        return [$user, $business, $variant];
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function memberWithBusiness(string $name, string $slug): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
        $this->attach($user, $business);

        return [$user, $business];
    }

    private function attach(User $user, Business $business): BusinessMembership
    {
        return app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);
    }

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}

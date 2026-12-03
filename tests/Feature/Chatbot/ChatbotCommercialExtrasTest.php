<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Chatbot\Services\BusinessKnowledgeService;
use App\Domain\Chatbot\Services\SalesContextService;
use App\Domain\Chatbot\Support\BankAccountMask;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Services\ConversationManager;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Exceptions\OrderException;
use App\Domain\Orders\Models\Order;
use App\Domain\Orders\Services\OrderProposalValidator;
use App\Domain\Orders\Services\OrderService;
use App\Domain\Orders\Services\OrderSummaryBuilder;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Products\Services\ProductCatalogService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Tests\Support\MocksAiProvider;
use Tests\TestCase;

/**
 * Task 32 Phase D — chatbot commercial extras
 * (REQ-COD, REQ-DELIV-Q, REQ-BANK, REQ-NEG, REQ-VAR).
 *
 * AI is always mocked; no Meta/Gemini/WhatsApp calls are made.
 */
class ChatbotCommercialExtrasTest extends TestCase
{
    use MocksAiProvider;
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    private const ACCOUNT_A = '1234-5678-9012';

    private const ACCOUNT_B = '9999-8888-7777';

    // ---------------------------------------------------------------------
    // REQ-BANK
    // ---------------------------------------------------------------------

    public function test_member_can_save_bank_details_and_form_renders_them(): void
    {
        [$user, $business] = $this->memberWithBusiness('Bank Shop', 'bank-shop');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->put(route('chatbot.knowledge.update'), [
                'cod_available' => 'unknown',
                'bank_name' => 'People\'s Bank',
                'account_name' => 'Bank Shop (Pvt) Ltd',
                'account_number' => self::ACCOUNT_A,
                'branch' => 'Colombo 03',
                'bank_transfer_instructions' => 'Use your order number as the reference.',
            ])
            ->assertRedirect(route('chatbot.knowledge.edit'));

        $knowledge = BusinessKnowledge::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('People\'s Bank', $knowledge->bank_name);
        $this->assertSame(self::ACCOUNT_A, $knowledge->account_number);
        $this->assertSame('Colombo 03', $knowledge->branch);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.knowledge.edit'))
            ->assertOk()
            ->assertSee('Bank transfer details', false)
            ->assertSee(self::ACCOUNT_A, false);
    }

    public function test_bank_detail_validation_rejects_oversized_and_unsafe_values(): void
    {
        [$user, $business] = $this->memberWithBusiness('Bank Shop', 'bank-shop-validate');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('chatbot.knowledge.edit'))
            ->put(route('chatbot.knowledge.update'), [
                'bank_name' => str_repeat('x', BusinessKnowledgeService::MAX_BANK_NAME + 1),
                'account_number' => 'api_key=sk-live-123;DROP',
                'bank_transfer_instructions' => str_repeat('y', BusinessKnowledgeService::MAX_BANK_TRANSFER_INSTRUCTIONS + 1),
            ])
            ->assertRedirect(route('chatbot.knowledge.edit'))
            ->assertSessionHasErrors(['bank_name', 'account_number', 'bank_transfer_instructions']);

        $this->assertSame(0, BusinessKnowledge::query()->where('business_id', $business->id)->count());

        $this->expectException(InvalidArgumentException::class);
        app(BusinessKnowledgeService::class)->upsert($business, ['account_number' => "12\n34"]);
    }

    public function test_partial_knowledge_upsert_does_not_erase_bank_details(): void
    {
        [, $business] = $this->memberWithBusiness('Keep Shop', 'keep-shop');

        $service = app(BusinessKnowledgeService::class);
        $service->upsert($business, ['bank_name' => 'Keep Bank', 'account_number' => self::ACCOUNT_A]);
        $service->upsert($business, ['description' => 'Only the description changes']);

        $knowledge = BusinessKnowledge::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertSame('Keep Bank', $knowledge->bank_name);
        $this->assertSame(self::ACCOUNT_A, $knowledge->account_number);
        $this->assertSame('Only the description changes', $knowledge->description);
    }

    public function test_bank_details_are_tenant_isolated_in_knowledge_form_and_sales_context(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'bank-iso-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'bank-iso-b');

        $service = app(BusinessKnowledgeService::class);
        $service->upsert($businessA, ['bank_name' => 'Bank A', 'account_number' => self::ACCOUNT_A]);
        $service->upsert($businessB, ['bank_name' => 'Bank B', 'account_number' => self::ACCOUNT_B]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('chatbot.knowledge.edit'))
            ->assertOk()
            ->assertSee(self::ACCOUNT_A, false)
            ->assertDontSee(self::ACCOUNT_B, false)
            ->assertDontSee('Bank B', false);

        $context = app(SalesContextService::class);
        $promptA = $context->toPromptContext($businessA);
        $promptB = $context->toPromptContext($businessB);

        $this->assertStringContainsString(self::ACCOUNT_A, $promptA);
        $this->assertStringNotContainsString(self::ACCOUNT_B, $promptA);
        $this->assertStringNotContainsString('Bank B', $promptA);
        $this->assertStringContainsString(self::ACCOUNT_B, $promptB);
        $this->assertStringNotContainsString(self::ACCOUNT_A, $promptB);

        $built = $context->buildForBusiness($businessA);
        $this->assertSame(self::ACCOUNT_A, $built->knowledge['bank_transfer']['account_number']);

        // A foreign business can never be read through the customer-safe accessor.
        $foreignRecord = BusinessKnowledge::query()->where('business_id', $businessB->id)->firstOrFail();
        $this->assertNull($service->customerSafeBankDetails($businessA, $foreignRecord));
    }

    public function test_unconfigured_bank_details_are_reported_as_not_available(): void
    {
        [, $business] = $this->memberWithBusiness('No Bank', 'no-bank');

        $prompt = app(SalesContextService::class)->toPromptContext($business);

        $this->assertStringContainsString('Bank transfer details: (not configured)', $prompt);
        $this->assertStringContainsString('Bank transfer details are not configured.', $prompt);
    }

    public function test_account_numbers_are_masked_for_logs_and_hidden_from_serialisation(): void
    {
        $this->assertSame('**********9012', BankAccountMask::mask(self::ACCOUNT_A));
        $this->assertSame('**', BankAccountMask::mask('12'));
        $this->assertNull(BankAccountMask::mask(null));
        $this->assertNull(BankAccountMask::mask('   '));

        [, $business] = $this->memberWithBusiness('Mask Shop', 'mask-shop');
        $knowledge = app(BusinessKnowledgeService::class)->upsert($business, [
            'account_number' => self::ACCOUNT_A,
        ]);

        $this->assertSame('**********9012', $knowledge->maskedAccountNumber());
        $this->assertArrayNotHasKey('account_number', $knowledge->toArray());
        $this->assertStringNotContainsString(self::ACCOUNT_A, $knowledge->toJson());
    }

    // ---------------------------------------------------------------------
    // REQ-NEG
    // ---------------------------------------------------------------------

    public function test_minimum_selling_price_is_set_via_product_edit_and_cannot_exceed_price(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Min Shop', 'min-shop', '100.00');
        $product = $variant->product;

        $payload = fn (string $price, ?string $min): array => [
            'name' => $product->name,
            'sku' => $product->sku,
            'is_active' => '1',
            'variants' => [[
                'id' => $variant->id,
                'name' => $variant->name,
                'sku' => $variant->sku,
                'price' => $price,
                'minimum_selling_price' => $min,
                'is_available' => '1',
            ]],
        ];

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->put(route('products.update', $product), $payload('100.00', '80.00'))
            ->assertSessionHasNoErrors();

        $this->assertSame('80.00', $variant->fresh()->minimum_selling_price);
        $this->assertSame('80.00', $variant->fresh()->effectiveMinimumSellingPrice());

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('products.edit', $product))
            ->put(route('products.update', $product), $payload('100.00', '120.00'))
            ->assertSessionHasErrors(['variants.0.minimum_selling_price']);

        $this->assertSame('80.00', $variant->fresh()->minimum_selling_price);

        // Blank clears the minimum => floor falls back to catalog price (Q3).
        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->put(route('products.update', $product), $payload('100.00', ''))
            ->assertSessionHasNoErrors();

        $this->assertNull($variant->fresh()->minimum_selling_price);
        $this->assertSame('100.00', $variant->fresh()->effectiveMinimumSellingPrice());
    }

    public function test_catalog_service_rejects_minimum_above_price_including_price_drops(): void
    {
        [, , $variant] = $this->memberWithVariant('Svc Shop', 'svc-shop', '100.00', minimum: '90.00');
        $product = $variant->product;
        $service = app(ProductCatalogService::class);

        try {
            $service->update($product, ['variants' => [['id' => $variant->id, 'price' => '80.00']]]);
            $this->fail('Lowering the price below the minimum must be rejected.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString('Minimum selling price', $exception->getMessage());
        }

        $this->assertSame('100.00', $variant->fresh()->price);

        $service->update($product, ['variants' => [['id' => $variant->id, 'minimum_selling_price' => '70.00', 'price' => '80.00']]]);
        $this->assertSame('70.00', $variant->fresh()->minimum_selling_price);
        $this->assertSame('80.00', $variant->fresh()->price);
    }

    public function test_negotiated_price_below_minimum_is_rejected_server_side(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Neg Shop', 'neg-shop', '100.00', minimum: '80.00');

        $below = app(OrderProposalValidator::class)->validate($business, $this->proposal($variant, negotiated: '79.99'));
        $this->assertFalse($below->isValid());
        $this->assertTrue(collect($below->errors())->contains(
            fn (string $e): bool => str_contains($e, 'below the minimum selling price')
        ));

        // Even with the unit_price + is_negotiated shape the floor is enforced.
        $flagged = app(OrderProposalValidator::class)->validate($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1, 'unit_price' => '10.00', 'is_negotiated' => true]],
        ]);
        $this->assertFalse($flagged->isValid());

        try {
            app(OrderService::class)->createProposed($business, $this->proposal($variant, negotiated: '50.00'), ['user' => $user]);
            $this->fail('Below-floor negotiated proposal must not persist.');
        } catch (OrderException $exception) {
            $this->assertStringContainsString('below the minimum selling price', $exception->getMessage());
        }

        $this->assertSame(0, Order::query()->count());
    }

    public function test_null_minimum_defaults_floor_to_catalog_price_so_no_discount_is_possible(): void
    {
        [, $business, $variant] = $this->memberWithVariant('Firm Shop', 'firm-shop', '100.00');

        $this->assertSame('100.00', $variant->effectiveMinimumSellingPrice());

        $result = app(OrderProposalValidator::class)->validate($business, $this->proposal($variant, negotiated: '99.00'));
        $this->assertFalse($result->isValid());

        // Equal to catalog price is not a negotiation and stays valid.
        $equal = app(OrderProposalValidator::class)->validate($business, $this->proposal($variant, negotiated: '100.00'));
        $this->assertTrue($equal->isValid());
        $this->assertFalse($equal->items()[0]['is_negotiated']);
    }

    public function test_negotiated_price_above_catalog_and_unflagged_price_changes_are_rejected(): void
    {
        [, $business, $variant] = $this->memberWithVariant('Cap Shop', 'cap-shop', '100.00', minimum: '80.00');

        $above = app(OrderProposalValidator::class)->validate($business, $this->proposal($variant, negotiated: '120.00'));
        $this->assertFalse($above->isValid());

        // A bare, differing unit_price is tampering — never an implicit negotiation.
        $bare = app(OrderProposalValidator::class)->validate($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1, 'unit_price' => '90.00']],
        ]);
        $this->assertFalse($bare->isValid());
        $this->assertContains('Proposed unit price does not match catalog selling price.', $bare->errors());
    }

    public function test_valid_negotiated_price_persists_explicit_line_snapshot(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Deal Shop', 'deal-shop', '100.00', minimum: '80.00');
        app(BusinessKnowledgeService::class)->upsert($business, ['delivery_fee_amount' => '250.00']);

        $order = app(OrderService::class)->createProposed(
            $business,
            $this->proposal($variant, negotiated: '85.50', quantity: 2),
            ['user' => $user],
        );

        $item = $order->items->firstOrFail();
        $this->assertSame(OrderStatus::Proposed, $order->status);
        $this->assertSame('85.50', $item->unit_price);
        $this->assertTrue($item->is_negotiated);
        $this->assertSame('100.00', $item->list_unit_price);
        $this->assertSame('171.00', $item->line_total);
        $this->assertSame('171.00', $order->subtotal);
        $this->assertSame('421.00', $order->total);

        // Catalog drift afterwards never rewrites the snapshot.
        $variant->forceFill(['price' => '150.00'])->save();
        $this->assertSame('85.50', $item->fresh()->unit_price);
        $this->assertSame('100.00', $item->fresh()->list_unit_price);
    }

    public function test_staff_draft_path_never_honours_negotiated_prices(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Draft Shop', 'draft-shop', '100.00', minimum: '60.00');

        $order = app(OrderService::class)->createDraft($business, [
            'items' => [['product_variant_id' => $variant->id, 'quantity' => 1, 'negotiated_unit_price' => '60.00']],
            'user' => $user,
        ]);

        $this->assertSame('100.00', $order->items->first()->unit_price);
        $this->assertFalse($order->items->first()->is_negotiated);
        $this->assertNull($order->items->first()->list_unit_price);
    }

    public function test_negotiation_is_allowed_before_confirm_and_rejected_after_confirm(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Late Shop', 'late-shop', '100.00', minimum: '70.00');
        $this->seedStock($business, $variant, 10, 'late-open');

        $order = app(OrderService::class)->createProposed(
            $business,
            $this->proposal($variant, quantity: 2),
            ['user' => $user],
        );
        $itemId = (int) $order->items->first()->id;

        $renegotiated = app(OrderService::class)->renegotiateLinePrice($business, $order, $itemId, '75.00', $user);
        $this->assertSame('75.00', $renegotiated->items->first()->unit_price);
        $this->assertSame('150.00', $renegotiated->total);
        $this->assertSame('100.00', $renegotiated->items->first()->list_unit_price);

        try {
            app(OrderService::class)->renegotiateLinePrice($business, $order, $itemId, '60.00', $user);
            $this->fail('Below-floor renegotiation must be rejected.');
        } catch (OrderException $exception) {
            $this->assertStringContainsString('below the minimum selling price', $exception->getMessage());
        }
        $this->assertSame('75.00', $order->items()->first()->unit_price);

        app(OrderService::class)->confirm($business, $order, $user);

        try {
            app(OrderService::class)->renegotiateLinePrice($business, $order->fresh(), $itemId, '72.00', $user);
            $this->fail('Negotiation after confirm must be rejected.');
        } catch (OrderException $exception) {
            $this->assertStringContainsString('confirmed orders are frozen', $exception->getMessage());
        }

        $this->assertSame('75.00', $order->items()->first()->unit_price);
        $this->assertSame('150.00', $order->fresh()->total);
    }

    public function test_cross_tenant_negotiation_cannot_target_another_business_order(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'neg-iso-a');
        [$userB, $businessB, $variantB] = $this->memberWithVariant('Shop B', 'neg-iso-b', '100.00', minimum: '70.00');

        $order = app(OrderService::class)->createProposed($businessB, $this->proposal($variantB), ['user' => $userB]);

        $this->expectException(OrderException::class);
        app(OrderService::class)->renegotiateLinePrice(
            $businessA,
            $order,
            (int) $order->items->first()->id,
            '70.00',
            $userA,
        );
    }

    public function test_chat_negotiation_below_minimum_does_not_create_a_proposal(): void
    {
        [, $business, $variant] = $this->memberWithVariant('Chat Neg', 'chat-neg', '100.00', minimum: '80.00');
        $conversation = $this->conversation($business);

        $this->mockAiProviderWithExtraction(
            'Sure, I can do 40.00 for you.',
            $this->extractionPayload($variant->id, negotiated: '40.00'),
        );

        $assistant = app(ConversationManager::class)->handleCustomerMessage($conversation, 'Yes confirm at 40');

        $this->assertFalse((bool) data_get($assistant->metadata, 'order_proposal.persisted'));
        $this->assertSame(0, Order::query()->count());
        $this->assertTrue(collect(data_get($assistant->metadata, 'order_proposal.errors', []))
            ->contains(fn (string $e): bool => str_contains($e, 'below the minimum selling price')));
        $this->assertStringNotContainsString('Order summary', $assistant->content);
    }

    public function test_chat_negotiation_within_floor_persists_a_proposed_order_with_snapshot(): void
    {
        [, $business, $variant] = $this->memberWithVariant('Chat Deal', 'chat-deal', '100.00', minimum: '80.00');
        $conversation = $this->conversation($business);

        $this->mockAiProviderWithExtraction(
            'We can offer 90.00 per unit.',
            $this->extractionPayload($variant->id, negotiated: '90.00', quantity: 2),
        );

        $assistant = app(ConversationManager::class)->handleCustomerMessage($conversation, 'Yes confirm at 90');

        $order = Order::query()->with('items')->firstOrFail();
        $this->assertSame(OrderStatus::Proposed, $order->status);
        $this->assertSame('90.00', $order->items->first()->unit_price);
        $this->assertTrue($order->items->first()->is_negotiated);
        $this->assertSame('100.00', $order->items->first()->list_unit_price);
        $this->assertSame('180.00', $order->subtotal);
        $this->assertStringContainsString('agreed price; list price LKR 100.00', $assistant->content);
    }

    // ---------------------------------------------------------------------
    // REQ-DELIV-Q + order summaries
    // ---------------------------------------------------------------------

    public function test_delivery_fee_is_snapshotted_from_knowledge_and_later_changes_do_not_alter_the_order(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Fee Shop', 'fee-shop', '100.00');
        $knowledge = app(BusinessKnowledgeService::class);
        $knowledge->upsert($business, ['delivery_fee_amount' => '300.00']);

        $order = app(OrderService::class)->createProposed($business, $this->proposal($variant), ['user' => $user]);

        $this->assertSame('300.00', $order->delivery_fee_amount);
        $this->assertSame('400.00', $order->total);

        $knowledge->upsert($business, ['delivery_fee_amount' => '999.00']);

        $this->assertSame('300.00', $order->fresh()->delivery_fee_amount);
        $this->assertSame('400.00', $order->fresh()->total);
        $this->assertStringContainsString('Delivery fee: LKR 300.00', app(OrderSummaryBuilder::class)->render($order->fresh()));
    }

    public function test_missing_delivery_fee_is_never_invented_in_orders_summaries_or_context(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('No Fee Shop', 'no-fee-shop', '100.00');

        $order = app(OrderService::class)->createProposed($business, $this->proposal($variant), ['user' => $user]);

        $this->assertNull($order->delivery_fee_amount);
        $this->assertSame('100.00', $order->total);

        $summary = app(OrderSummaryBuilder::class)->build($order);
        $this->assertNull($summary['delivery_fee']);
        $this->assertNull($summary['total']);

        $text = app(OrderSummaryBuilder::class)->render($order);
        $this->assertStringContainsString('Delivery fee: to be confirmed by our team', $text);
        $this->assertStringContainsString('Order total: to be confirmed once the delivery fee is known', $text);
        $this->assertStringNotContainsString('Order total: LKR', $text);

        $prompt = app(SalesContextService::class)->toPromptContext($business);
        $this->assertStringContainsString('Delivery fees are not configured.', $prompt);
        $this->assertStringContainsString('offer a human handover', $prompt);
        $this->assertStringNotContainsString('Configured delivery fee amount', $prompt);
    }

    public function test_order_summary_uses_persisted_snapshots_after_catalog_price_change(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Snap Shop', 'snap-shop', '100.00', variantName: 'Blue / M');
        app(BusinessKnowledgeService::class)->upsert($business, ['delivery_fee_amount' => '200.00']);

        $order = app(OrderService::class)->createProposed(
            $business,
            $this->proposal($variant, quantity: 3) + ['payment_method' => 'COD'],
            ['user' => $user],
        );

        $before = app(OrderSummaryBuilder::class)->build($order);

        $variant->forceFill(['price' => '999.00', 'name' => 'Renamed', 'sku' => 'CHANGED'])->save();
        $variant->product->forceFill(['name' => 'Renamed product'])->save();

        $after = app(OrderSummaryBuilder::class)->build($order->fresh());
        $this->assertSame($before, $after);

        $line = $after['lines'][0];
        $this->assertSame('Test Product', $line['product_name']);
        $this->assertSame('Blue / M', $line['variant_name']);
        $this->assertSame(3, $line['quantity']);
        $this->assertSame('100.00', $line['unit_price']);
        $this->assertSame('300.00', $line['line_total']);
        $this->assertSame('300.00', $after['subtotal']);
        $this->assertSame('200.00', $after['delivery_fee']);
        $this->assertSame('500.00', $after['total']);

        $text = app(OrderSummaryBuilder::class)->render($order->fresh());
        $this->assertStringContainsString('3 x Test Product (Blue / M) @ LKR 100.00 = LKR 300.00', $text);
        $this->assertStringContainsString('Order total: LKR 500.00', $text);
        $this->assertStringNotContainsString('999.00', $text);
        $this->assertStringNotContainsString('Renamed', $text);
    }

    public function test_bank_transfer_summary_includes_only_this_tenants_bank_details(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Summary A', 'summary-a', '100.00');
        [, $other] = $this->memberWithBusiness('Summary B', 'summary-b');

        $knowledge = app(BusinessKnowledgeService::class);
        $knowledge->upsert($business, [
            'bank_name' => 'Bank A',
            'account_name' => 'Summary A Ltd',
            'account_number' => self::ACCOUNT_A,
            'branch' => 'Kandy',
            'bank_transfer_instructions' => 'Quote your order reference.',
        ]);
        $knowledge->upsert($other, ['bank_name' => 'Bank B', 'account_number' => self::ACCOUNT_B]);

        $order = app(OrderService::class)->createProposed(
            $business,
            $this->proposal($variant) + ['payment_method' => 'bank_transfer'],
            ['user' => $user],
        );

        $text = app(OrderSummaryBuilder::class)->render($order);

        $this->assertStringContainsString('Payment: Bank transfer', $text);
        $this->assertStringContainsString('Bank: Bank A', $text);
        $this->assertStringContainsString('Account number: '.self::ACCOUNT_A, $text);
        $this->assertStringContainsString('Quote your order reference.', $text);
        $this->assertStringContainsString('only marked as received after our team verifies it', $text);
        $this->assertStringNotContainsString(self::ACCOUNT_B, $text);
        $this->assertStringNotContainsString('Bank B', $text);

        $masked = app(OrderSummaryBuilder::class)->build($order, maskBank: true);
        $this->assertSame('**********9012', $masked['bank']['account_number']);
        $this->assertStringNotContainsString(self::ACCOUNT_A, json_encode($masked, JSON_THROW_ON_ERROR));
    }

    public function test_bank_transfer_without_configured_details_does_not_invent_any(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('Unset Bank', 'unset-bank', '100.00');

        $order = app(OrderService::class)->createProposed(
            $business,
            $this->proposal($variant) + ['payment_method' => 'Bank Transfer'],
            ['user' => $user],
        );

        $text = app(OrderSummaryBuilder::class)->render($order);
        $this->assertStringContainsString('bank details are not configured yet', $text);
        $this->assertStringNotContainsString('Account number', $text);
    }

    public function test_chat_reply_appends_persisted_summary_once_with_masked_metadata_and_no_account_in_logs(): void
    {
        [, $business, $variant] = $this->memberWithVariant('Reply Shop', 'reply-shop', '100.00');
        app(BusinessKnowledgeService::class)->upsert($business, [
            'delivery_fee_amount' => '150.00',
            'bank_name' => 'Reply Bank',
            'account_number' => self::ACCOUNT_A,
        ]);
        $conversation = $this->conversation($business);

        Log::spy();

        $this->mockAiProviderWithExtraction(
            'Great, your details are saved.',
            $this->extractionPayload($variant->id, quantity: 2, payment: 'bank_transfer'),
        );

        $assistant = app(ConversationManager::class)->handleCustomerMessage($conversation, 'Yes confirm', 'chat_api', [
            'provider_message_id' => 'reply-1',
        ]);

        $this->assertStringStartsWith('Great, your details are saved.', $assistant->content);
        $this->assertStringContainsString('2 x Test Product (Default) @ LKR 100.00 = LKR 200.00', $assistant->content);
        $this->assertStringContainsString('Order total: LKR 350.00', $assistant->content);
        $this->assertStringContainsString('Account number: '.self::ACCOUNT_A, $assistant->content);
        $this->assertSame(1, substr_count($assistant->content, 'Order summary (reference'));

        // Metadata/logs never carry the full account number.
        $this->assertStringNotContainsString(self::ACCOUNT_A, json_encode($assistant->metadata, JSON_THROW_ON_ERROR));
        $this->assertSame('**********9012', data_get($assistant->metadata, 'order_proposal.summary.bank.account_number'));
        Log::shouldNotHaveReceived('warning', fn (string $message): bool => $message === 'chat.order_proposal.summary_failed');

        // Webhook/outbound retry for the same customer message reuses the reply untouched.
        $retry = app(ConversationManager::class)->handleCustomerMessage($conversation, 'Yes confirm', 'chat_api', [
            'provider_message_id' => 'reply-1',
        ]);
        $this->assertSame($assistant->id, $retry->id);
        $this->assertSame(1, substr_count($retry->content, 'Order summary (reference'));
        $this->assertSame(1, Order::query()->count());
    }

    // ---------------------------------------------------------------------
    // REQ-COD
    // ---------------------------------------------------------------------

    public function test_cod_chat_proposal_stays_proposed_and_is_not_confirmed_or_paid(): void
    {
        [, $business, $variant] = $this->memberWithVariant('COD Shop', 'cod-shop', '100.00');
        $this->seedStock($business, $variant, 5, 'cod-open');
        app(BusinessKnowledgeService::class)->upsert($business, ['cod_available' => true, 'delivery_fee_amount' => '100.00']);
        $conversation = $this->conversation($business);

        $this->mockAiProviderWithExtraction(
            'Thanks! Your COD order is noted.',
            $this->extractionPayload($variant->id, quantity: 2, payment: 'COD'),
        );

        $assistant = app(ConversationManager::class)->handleCustomerMessage($conversation, 'Yes, confirm my COD order');

        $order = Order::query()->firstOrFail();
        $this->assertSame(OrderStatus::Proposed, $order->status);
        $this->assertSame('COD', $order->payment_method);
        $this->assertNull($order->confirmed_at);
        $this->assertNull($order->confirmed_by_user_id);
        $this->assertSame(0, $order->payments()->count());
        $this->assertSame(5, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());

        $this->assertStringContainsString('Cash on delivery', $assistant->content);
        $this->assertStringContainsString('not yet confirmed', $assistant->content);
        $this->assertStringContainsString('Nothing is confirmed, paid or dispatched until then.', $assistant->content);
        $this->assertStringNotContainsString('Our team will confirm that cash on delivery is available', $assistant->content);

        // A second customer "confirmation" still does not confirm anything.
        $this->mockAiProviderWithExtraction('Noted again.', $this->extractionPayload($variant->id, quantity: 2, payment: 'COD'));
        app(ConversationManager::class)->handleCustomerMessage($conversation, 'Yes confirm again', 'chat_api', [
            'provider_message_id' => 'cod-2',
        ]);

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(OrderStatus::Proposed, $order->fresh()->status);
    }

    public function test_cod_summary_flags_unconfirmed_cod_availability_without_blocking_the_proposal(): void
    {
        [$user, $business, $variant] = $this->memberWithVariant('COD Unknown', 'cod-unknown', '100.00');

        $order = app(OrderService::class)->createProposed(
            $business,
            $this->proposal($variant) + ['payment_method' => 'cash on delivery'],
            ['user' => $user],
        );

        $this->assertSame(OrderStatus::Proposed, $order->status);
        $text = app(OrderSummaryBuilder::class)->render($order);
        $this->assertStringContainsString('Our team will confirm that cash on delivery is available', $text);
    }

    // ---------------------------------------------------------------------
    // Phase 4B regression
    // ---------------------------------------------------------------------

    public function test_replace_existing_proposal_flag_remains_non_destructive_and_never_supersedes(): void
    {
        [, $business, $variant] = $this->memberWithVariant('Replace Shop', 'replace-shop', '100.00');
        $conversation = $this->conversation($business);

        $this->mockAiProviderWithExtraction('Recorded.', $this->extractionPayload($variant->id, quantity: 1));
        $first = app(ConversationManager::class)->handleCustomerMessage($conversation, 'Yes confirm', 'chat_api', [
            'provider_message_id' => 'rep-1',
        ]);

        $payload = json_decode($this->extractionPayload($variant->id, quantity: 4), true, 512, JSON_THROW_ON_ERROR);
        $payload['replace_existing_proposal'] = true;

        $this->mockAiProviderWithExtraction('Revision noted.', json_encode($payload, JSON_THROW_ON_ERROR));
        $second = app(ConversationManager::class)->handleCustomerMessage($conversation, 'Make it 4 and replace', 'chat_api', [
            'provider_message_id' => 'rep-2',
        ]);

        $this->assertSame(1, Order::query()->count());
        $this->assertSame(1, (int) Order::query()->first()->items()->sum('quantity'));
        $this->assertSame(OrderStatus::Proposed, Order::query()->first()->status);
        $this->assertTrue((bool) data_get($second->metadata, 'order_proposal.skipped_existing_proposal'));
        $this->assertTrue((bool) data_get($second->metadata, 'order_proposal.replace_existing_proposal_requested'));
        $this->assertFalse((bool) data_get($second->metadata, 'order_proposal.replace_existing_proposal_applied'));
        $this->assertSame(
            (int) data_get($first->fresh()->metadata, 'order_proposal.order_id'),
            (int) data_get($second->metadata, 'order_proposal.order_id'),
        );

        // The reply states the recorded order (qty 1) and routes changes to staff.
        $this->assertStringContainsString('1 x Test Product (Default)', $second->content);
        $this->assertStringNotContainsString('4 x Test Product', $second->content);
        $this->assertStringContainsString('Requests to change an existing order are reviewed by our team', $second->content);
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function proposal(ProductVariant $variant, ?string $negotiated = null, int $quantity = 1): array
    {
        $item = ['product_variant_id' => $variant->id, 'quantity' => $quantity];

        if ($negotiated !== null) {
            $item['negotiated_unit_price'] = $negotiated;
        }

        return ['items' => [$item]];
    }

    private function extractionPayload(
        int $variantId,
        int $quantity = 1,
        ?string $negotiated = null,
        string $payment = 'COD',
    ): string {
        $item = ['product_variant_id' => $variantId, 'quantity' => $quantity];

        if ($negotiated !== null) {
            $item['negotiated_unit_price'] = $negotiated;
        }

        return json_encode([
            'ready' => true,
            'customer_confirmed' => true,
            'items' => [$item],
            'customer_name' => 'Nimal Perera',
            'customer_phone' => '0771234567',
            'customer_phone_secondary' => '0719876543',
            'delivery_address' => '12 Galle Road, Colombo',
            'postal_code' => '00300',
            'payment_method' => $payment,
        ], JSON_THROW_ON_ERROR);
    }

    private function conversation(Business $business): Conversation
    {
        return Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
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
    private function memberWithVariant(
        string $name,
        string $slug,
        string $price,
        ?string $minimum = null,
        string $variantName = 'Default',
    ): array {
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
            'name' => $variantName,
            'attributes' => ['size' => 'M'],
            'price' => $price,
            'minimum_selling_price' => $minimum,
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
        $business = app(BusinessService::class)->create(['name' => $name, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        return [$user, $business];
    }

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}

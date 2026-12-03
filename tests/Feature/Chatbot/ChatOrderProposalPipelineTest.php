<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Services\ConversationManager;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Orders\Enums\OrderStatus;
use App\Domain\Orders\Models\Order;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\MocksAiProvider;
use Tests\TestCase;

class ChatOrderProposalPipelineTest extends TestCase
{
    use MocksAiProvider;
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_chat_turn_persists_proposed_order_without_stock_deduction(): void
    {
        [$business, $variant] = $this->seedCatalogBusiness();

        app(StockMovementService::class)->openingBalance($business, $variant, [
            'quantity' => 9,
            'idempotency_key' => 'proposal-stock-open',
        ]);

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->mockAiProviderWithExtraction(
            'Please confirm this summary: 2 x Proposal Item at LKR 100.00 each.',
            $this->readyConfirmedPayload($variant->id, quantity: 2),
        );

        $assistant = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Yes, confirm my order',
        );

        $this->assertSame('assistant', $assistant->role);
        $this->assertTrue((bool) data_get($assistant->metadata, 'order_proposal.persisted'));

        $orderId = (int) data_get($assistant->metadata, 'order_proposal.order_id');
        $order = Order::query()->findOrFail($orderId);

        $this->assertSame(OrderStatus::Proposed, $order->status);
        $this->assertSame((int) $conversation->id, (int) $order->conversation_id);
        $this->assertSame('Nimal Perera', $order->customer_name);
        $this->assertSame('0771234567', $order->customer_phone);
        $this->assertSame('0719876543', $order->customer_phone_secondary);
        $this->assertSame('12 Galle Road, Colombo', $order->delivery_address);
        $this->assertSame('00300', $order->postal_code);
        $this->assertSame('200.00', $order->total);
        $this->assertSame(9, $variant->fresh()->stock_quantity);
        $this->assertSame(1, StockMovement::query()->count());
        $this->assertSame(
            sprintf('chat_proposal:%d:%d', $conversation->id, data_get($assistant->metadata, 'in_reply_to_message_id')),
            $order->idempotency_key,
        );
    }

    public function test_missing_customer_details_do_not_persist_even_when_confirmed_flag_set(): void
    {
        [$business, $variant] = $this->seedCatalogBusiness();

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->mockAiProviderWithExtraction(
            'I still need your postal code and second number.',
            json_encode([
                'ready' => true,
                'customer_confirmed' => true,
                'items' => [
                    ['product_variant_id' => $variant->id, 'quantity' => 1],
                ],
                'customer_name' => 'Nimal',
                'customer_phone' => '0771234567',
                'delivery_address' => 'Colombo',
            ], JSON_THROW_ON_ERROR),
        );

        $assistant = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Confirm please',
        );

        $this->assertFalse((bool) data_get($assistant->metadata, 'order_proposal.persisted'));
        $this->assertSame('missing_customer_details', data_get($assistant->metadata, 'order_proposal.gate'));
        $this->assertContains('postal_code', data_get($assistant->metadata, 'order_proposal.missing_fields'));
        $this->assertContains('customer_phone_secondary', data_get($assistant->metadata, 'order_proposal.missing_fields'));
        $this->assertSame(0, Order::query()->count());
    }

    public function test_explicit_confirmation_required_before_proposed_order(): void
    {
        [$business, $variant] = $this->seedCatalogBusiness();

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $payload = json_decode($this->readyConfirmedPayload($variant->id), true, 512, JSON_THROW_ON_ERROR);
        $payload['customer_confirmed'] = false;

        $this->mockAiProviderWithExtraction(
            'Here is your summary. Reply yes to confirm.',
            json_encode($payload, JSON_THROW_ON_ERROR),
        );

        $assistant = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'My details are complete',
        );

        $this->assertFalse((bool) data_get($assistant->metadata, 'order_proposal.persisted'));
        $this->assertSame('awaiting_customer_confirmation', data_get($assistant->metadata, 'order_proposal.gate'));
        $this->assertSame(0, Order::query()->count());
    }

    public function test_duplicate_confirmation_reuses_existing_proposed_order(): void
    {
        [$business, $variant] = $this->seedCatalogBusiness();

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->mockAiProviderWithExtraction(
            'Order proposal stored for staff review.',
            $this->readyConfirmedPayload($variant->id),
        );

        $first = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Yes confirm',
            'chat_api',
            ['provider_message_id' => 'confirm-1'],
        );

        $this->mockAiProviderWithExtraction(
            'Already noted for staff.',
            $this->readyConfirmedPayload($variant->id),
        );

        $second = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Yes confirm again',
            'chat_api',
            ['provider_message_id' => 'confirm-2'],
        );

        $this->assertTrue((bool) data_get($first->fresh()->metadata, 'order_proposal.persisted'));
        $this->assertTrue((bool) data_get($second->metadata, 'order_proposal.skipped_existing_proposal'));
        $this->assertFalse((bool) data_get($second->metadata, 'order_proposal.replace_existing_proposal_applied'));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(
            (int) data_get($first->fresh()->metadata, 'order_proposal.order_id'),
            (int) data_get($second->metadata, 'order_proposal.order_id'),
        );
    }

    public function test_replace_existing_proposal_flag_does_not_create_second_open_proposal(): void
    {
        [$business, $variant] = $this->seedCatalogBusiness();

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->mockAiProviderWithExtraction(
            'Order proposal stored for staff review.',
            $this->readyConfirmedPayload($variant->id, quantity: 1),
        );

        $first = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Yes confirm',
            'chat_api',
            ['provider_message_id' => 'replace-1'],
        );

        $payload = json_decode(
            $this->readyConfirmedPayload($variant->id, quantity: 3),
            true,
            512,
            JSON_THROW_ON_ERROR,
        );
        $payload['replace_existing_proposal'] = true;

        $this->mockAiProviderWithExtraction(
            'Revision noted; prior proposal remains until supersede is approved.',
            json_encode($payload, JSON_THROW_ON_ERROR),
        );

        $second = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Change quantity to 3 and replace the proposal',
            'chat_api',
            ['provider_message_id' => 'replace-2'],
        );

        $this->assertTrue((bool) data_get($first->fresh()->metadata, 'order_proposal.persisted'));
        $this->assertTrue((bool) data_get($second->metadata, 'order_proposal.skipped_existing_proposal'));
        $this->assertTrue((bool) data_get($second->metadata, 'order_proposal.replace_existing_proposal_requested'));
        $this->assertFalse((bool) data_get($second->metadata, 'order_proposal.replace_existing_proposal_applied'));
        $this->assertSame(1, Order::query()->count());
        $this->assertSame(
            (int) data_get($first->fresh()->metadata, 'order_proposal.order_id'),
            (int) data_get($second->metadata, 'order_proposal.order_id'),
        );
        $this->assertSame(1, (int) Order::query()->first()->items()->sum('quantity'));
    }

    public function test_invalid_extraction_does_not_persist_order_or_break_reply(): void
    {
        [$business, $variant] = $this->seedCatalogBusiness();

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->mockAiProviderWithExtraction(
            'Which colour would you like?',
            json_encode([
                'ready' => true,
                'customer_confirmed' => true,
                'items' => [
                    ['product_variant_id' => $variant->id, 'quantity' => 0],
                ],
                'customer_name' => 'Nimal Perera',
                'customer_phone' => '0771234567',
                'customer_phone_secondary' => '0719876543',
                'delivery_address' => '12 Galle Road, Colombo',
                'postal_code' => '00300',
            ], JSON_THROW_ON_ERROR),
        );

        $assistant = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'I might buy something',
        );

        $this->assertSame('Which colour would you like?', $assistant->content);
        $this->assertTrue((bool) data_get($assistant->metadata, 'order_proposal.attempted'));
        $this->assertFalse((bool) data_get($assistant->metadata, 'order_proposal.persisted'));
        $this->assertSame(0, Order::query()->count());
    }

    public function test_not_ready_extraction_skips_persistence(): void
    {
        [$business] = $this->seedCatalogBusiness();

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->mockAiProviderWithExtraction(
            'We have blue and pink available.',
            '{"ready":false,"customer_confirmed":false,"items":[]}',
        );

        $assistant = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'What colours do you have?',
        );

        $this->assertSame('We have blue and pink available.', $assistant->content);
        $this->assertFalse((bool) data_get($assistant->metadata, 'order_proposal.ready'));
        $this->assertSame(0, Order::query()->count());
    }

    public function test_proposal_idempotent_on_retry_and_never_confirms(): void
    {
        [$business, $variant] = $this->seedCatalogBusiness();

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => 'ai_handling',
        ]);

        $this->mockAiProviderWithExtraction(
            'Proposal ready for staff review.',
            $this->readyConfirmedPayload($variant->id, quantity: 1, name: 'Ayesha Fernando'),
        );

        $first = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Yes, confirm',
            'chat_api',
            ['provider_message_id' => 'retry-msg-1'],
        );

        $second = app(ConversationManager::class)->handleCustomerMessage(
            $conversation,
            'Yes, confirm',
            'chat_api',
            ['provider_message_id' => 'retry-msg-1'],
        );

        $this->assertSame($first->id, $second->id);
        $this->assertSame(1, Order::query()->count());
        $order = Order::query()->first();
        $this->assertSame(OrderStatus::Proposed, $order->status);
        $this->assertSame('proposed', $order->status->value);
    }

    private function readyConfirmedPayload(int $variantId, int $quantity = 2, string $name = 'Nimal Perera'): string
    {
        return json_encode([
            'ready' => true,
            'customer_confirmed' => true,
            'items' => [
                ['product_variant_id' => $variantId, 'quantity' => $quantity],
            ],
            'customer_name' => $name,
            'customer_phone' => '0771234567',
            'customer_phone_secondary' => '0719876543',
            'delivery_address' => '12 Galle Road, Colombo',
            'postal_code' => '00300',
            'payment_method' => 'COD',
        ], JSON_THROW_ON_ERROR);
    }

    /**
     * @return array{0: Business, 1: ProductVariant}
     */
    private function seedCatalogBusiness(): array
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Proposal Shop',
            'slug' => 'proposal-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => 'PROP-SKU',
            'name' => 'Proposal Item',
            'description' => 'Test item',
            'is_active' => true,
        ]);

        $variant = ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => 'PROP-SKU-V1',
            'name' => 'Default',
            'attributes' => ['colour' => 'blue'],
            'price' => '100.00',
            'cost_price' => '40.00',
            'is_available' => true,
        ]);

        return [$business, $variant];
    }
}

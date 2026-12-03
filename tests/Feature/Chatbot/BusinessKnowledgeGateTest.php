<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\ChatbotStatus;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Services\BusinessKnowledgeGateService;
use App\Domain\Chatbot\Services\BusinessKnowledgeService;
use App\Domain\Chatbot\Services\ChatbotControlCenterService;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Models\ProductVariant;
use App\Domain\Products\Services\ProductCatalogService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class BusinessKnowledgeGateTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_incomplete_knowledge_blocks_activation(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.activate'))
            ->assertRedirect(route('chatbot.index'))
            ->assertSessionHasErrors('chatbot');

        $this->assertNull(ChatbotSetting::query()->where('business_id', $business->id)->first());

        $evaluation = app(BusinessKnowledgeGateService::class)->evaluate($business);
        $this->assertSame(BusinessKnowledgeGateService::STATUS_INCOMPLETE, $evaluation['status']);
        $this->assertFalse($evaluation['can_activate']);
        $this->assertNotEmpty($evaluation['missing']);
    }

    public function test_complete_but_unapproved_knowledge_blocks_activation(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        $this->seedCompleteKnowledge($business);
        $this->seedPricedProduct($business);

        $evaluation = app(BusinessKnowledgeGateService::class)->evaluate($business);
        $this->assertTrue($evaluation['is_complete']);
        $this->assertSame(BusinessKnowledgeGateService::STATUS_AWAITING_APPROVAL, $evaluation['status']);
        $this->assertFalse($evaluation['can_activate']);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.activate'))
            ->assertRedirect(route('chatbot.index'))
            ->assertSessionHasErrors('chatbot');

        $this->assertNull(ChatbotSetting::query()->where('business_id', $business->id)->first());
    }

    public function test_complete_and_approved_knowledge_permits_activation(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        $this->seedCompleteKnowledge($business);
        $this->seedPricedProduct($business);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.knowledge.approve'))
            ->assertRedirect(route('chatbot.knowledge.edit'))
            ->assertSessionHas('success');

        $knowledge = BusinessKnowledge::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($knowledge?->knowledge_approved_at);
        $this->assertSame((int) $user->id, (int) $knowledge->knowledge_approved_by_user_id);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.activate'))
            ->assertRedirect(route('chatbot.index'))
            ->assertSessionHas('success');

        $setting = ChatbotSetting::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($setting);
        $this->assertSame(ChatbotStatus::Active, $setting->status);
    }

    public function test_material_knowledge_edits_invalidate_approval(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        $this->seedCompleteKnowledge($business);
        $this->seedPricedProduct($business);
        app(BusinessKnowledgeGateService::class)->approve($business, $user);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->put(route('chatbot.knowledge.update'), $this->completeKnowledgePayload([
                'description' => 'Updated description after approval',
            ]))
            ->assertRedirect(route('chatbot.knowledge.edit'));

        $knowledge = BusinessKnowledge::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertNull($knowledge->knowledge_approved_at);
        $this->assertNull($knowledge->knowledge_approved_by_user_id);
        $this->assertNull($knowledge->knowledge_approved_fingerprint);

        $evaluation = app(BusinessKnowledgeGateService::class)->evaluate($business);
        $this->assertSame(BusinessKnowledgeGateService::STATUS_AWAITING_APPROVAL, $evaluation['status']);
        $this->assertFalse($evaluation['can_activate']);
    }

    public function test_catalog_change_makes_approval_stale(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        $this->seedCompleteKnowledge($business);
        $product = $this->seedPricedProduct($business, 'SKU-1', '100.00');
        app(BusinessKnowledgeGateService::class)->approve($business, $user);

        $product->variants->first()->update(['price' => '250.00']);

        $evaluation = app(BusinessKnowledgeGateService::class)->evaluate($business);
        $this->assertSame(BusinessKnowledgeGateService::STATUS_STALE, $evaluation['status']);
        $this->assertFalse($evaluation['can_activate']);
        $this->assertSame('catalog_or_identity_changed', $evaluation['stale_reasons'][0]['id']);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.activate'))
            ->assertRedirect(route('chatbot.index'))
            ->assertSessionHasErrors('chatbot');
    }

    public function test_activation_is_rejected_when_approval_becomes_stale_before_write(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        $this->seedCompleteKnowledge($business);
        $this->seedPricedProduct($business, 'SKU-STALE-ACTIVATE', '100.00');
        app(BusinessKnowledgeGateService::class)->approve($business, $user);

        $this->assertTrue(app(BusinessKnowledgeGateService::class)->evaluate($business)['can_activate']);

        // Simulate the race loser: approval cleared after an earlier optimistic check.
        app(BusinessKnowledgeService::class)->upsert($business, $this->completeKnowledgePayload([
            'description' => 'Mutated after optimistic activate check',
        ]));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/approval|incomplete|awaiting|blocked/i');

        app(ChatbotControlCenterService::class)->activate($business);
    }

    public function test_product_deactivation_and_deletion_make_approval_stale(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        $this->seedCompleteKnowledge($business);
        $product = $this->seedPricedProduct($business, 'SKU-DEACT', '100.00');
        app(BusinessKnowledgeGateService::class)->approve($business, $user);

        $product->is_active = false;
        $product->save();

        $evaluation = app(BusinessKnowledgeGateService::class)->evaluate($business);
        $this->assertFalse($evaluation['can_activate']);
        $this->assertContains(
            $evaluation['status'],
            [
                BusinessKnowledgeGateService::STATUS_STALE,
                BusinessKnowledgeGateService::STATUS_INCOMPLETE,
            ]
        );

        // Restore and re-approve, then hard-delete (edge case for gate fingerprint).
        $product->is_active = true;
        $product->save();
        app(BusinessKnowledgeGateService::class)->approve($business, $user);
        $this->assertTrue(app(BusinessKnowledgeGateService::class)->evaluate($business)['can_activate']);

        $product->variants()->delete();
        $product->delete();

        $afterDelete = app(BusinessKnowledgeGateService::class)->evaluate($business);
        $this->assertFalse($afterDelete['can_activate']);
        $this->assertSame(BusinessKnowledgeGateService::STATUS_INCOMPLETE, $afterDelete['status']);
    }

    public function test_variant_availability_change_makes_approval_stale(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        $this->seedCompleteKnowledge($business);
        $product = $this->seedPricedProduct($business, 'SKU-AVAIL', '100.00');
        app(BusinessKnowledgeGateService::class)->approve($business, $user);

        $product->variants->first()->update(['is_available' => false]);

        $evaluation = app(BusinessKnowledgeGateService::class)->evaluate($business);
        $this->assertSame(BusinessKnowledgeGateService::STATUS_STALE, $evaluation['status']);
        $this->assertFalse($evaluation['can_activate']);
        $this->assertSame('catalog_or_identity_changed', $evaluation['stale_reasons'][0]['id']);
    }

    public function test_business_identity_change_makes_approval_stale(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        $this->seedCompleteKnowledge($business);
        $this->seedPricedProduct($business, 'SKU-NAME', '100.00');
        app(BusinessKnowledgeGateService::class)->approve($business, $user);

        app(BusinessService::class)->updateName($business, 'Shop A Renamed');

        $evaluation = app(BusinessKnowledgeGateService::class)->evaluate($business->fresh());
        $this->assertSame(BusinessKnowledgeGateService::STATUS_STALE, $evaluation['status']);
        $this->assertFalse($evaluation['can_activate']);
        $this->assertSame('catalog_or_identity_changed', $evaluation['stale_reasons'][0]['id']);

        $this->expectException(\InvalidArgumentException::class);
        app(ChatbotControlCenterService::class)->activate($business->fresh());
    }

    public function test_malformed_faq_data_fails_closed_with_domain_error(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        $this->seedCompleteKnowledge($business);
        $this->seedPricedProduct($business, 'SKU-FAQ', '100.00');

        // Bypass the upsert normalizer to simulate corrupt stored FAQ JSON shape.
        DB::table('business_knowledge')
            ->where('business_id', $business->id)
            ->update([
                'faqs' => json_encode(['not-a-valid-faq-entry'], JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);

        $knowledge = BusinessKnowledge::query()->where('business_id', $business->id)->firstOrFail();
        $knowledge->unsetRelation('business');

        $evaluation = app(BusinessKnowledgeGateService::class)->evaluate($business);
        $this->assertFalse($evaluation['can_activate']);
        $this->assertFalse($evaluation['can_approve']);
        $this->assertSame(BusinessKnowledgeGateService::STATUS_INCOMPLETE, $evaluation['status']);
        $this->assertNotNull($evaluation['blocked_reason']);
        $this->assertStringContainsString('malformed', strtolower((string) $evaluation['blocked_reason']));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/malformed/i');
        app(ChatbotControlCenterService::class)->activate($business);
    }

    public function test_activation_lock_helper_requires_open_transaction(): void
    {
        // RefreshDatabase wraps each test in a transaction, so the defensive
        // transactionLevel guard cannot be exercised here without nested APIs.
        if (DB::transactionLevel() > 0) {
            $this->markTestSkipped(
                'RefreshDatabase already opens a transaction; assertCanActivateUnderLock transaction guard is enforced in application activate().'
            );
        }

        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        unset($user);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/transaction/i');
        app(BusinessKnowledgeGateService::class)->assertCanActivateUnderLock($business);
    }

    public function test_new_product_insert_via_catalog_makes_approval_stale_and_blocks_activation(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        $this->seedCompleteKnowledge($business);
        $this->seedPricedProduct($business, 'SKU-EXISTING', '100.00');
        app(BusinessKnowledgeGateService::class)->approve($business, $user);
        $this->assertTrue(app(BusinessKnowledgeGateService::class)->evaluate($business)['can_activate']);

        // Application write path (locks parent businesses row before INSERT).
        app(ProductCatalogService::class)->create($business, [
            'name' => 'Inserted After Approval',
            'sku' => 'SKU-INSERTED-AFTER-APPROVAL',
            'is_active' => true,
            'variant_name' => 'Default',
            'variant_sku' => 'SKU-INSERTED-AFTER-APPROVAL-V1',
            'selling_price' => '199.00',
        ]);

        $evaluation = app(BusinessKnowledgeGateService::class)->evaluate($business);
        $this->assertSame(BusinessKnowledgeGateService::STATUS_STALE, $evaluation['status']);
        $this->assertFalse($evaluation['can_activate']);
        $this->assertSame('catalog_or_identity_changed', $evaluation['stale_reasons'][0]['id']);

        $this->expectException(\InvalidArgumentException::class);
        app(ChatbotControlCenterService::class)->activate($business);
    }

    /**
     * Multi-connection INSERT-vs-activate stress requires a server DB (e.g. Postgres)
     * with two real connections. SQLite :memory: cannot prove that race; sequential
     * coverage is in test_new_product_insert_via_catalog_makes_approval_stale_and_blocks_activation
     * and test_activation_is_rejected_when_approval_becomes_stale_before_write.
     *
     * Intended Postgres check: connection A begins activate (holds businesses FOR UPDATE),
     * connection B blocks on ProductCatalogService::create for the same business until A
     * commits; afterward evaluate() must be stale or activation must have seen the insert.
     */
    public function test_concurrent_product_insert_versus_activation_requires_server_database(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped(
                'Concurrent INSERT-vs-activation is not verifiable on SQLite :memory:; '
                .'requires a multi-connection Postgres (or MySQL) race harness. '
                .'Sequential catalog INSERT stale/block coverage is asserted separately. '
                .'Application writers lock businesses first to serialize inserts with activation.'
            );
        }

        $this->markTestSkipped(
            'Multi-connection INSERT-vs-activation harness is not implemented in this suite yet; '
            .'run manually against Postgres with two connections sharing one business id.'
        );
    }

    public function test_unauthorized_user_cannot_approve_or_activate_another_business_chatbot(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        [$userB, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-gate');
        $this->seedCompleteKnowledge($businessB);
        $this->seedPricedProduct($businessB, 'GATE-B-SKU-1');

        // Forged business_id is rejected by BusinessContext membership checks (403).
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('chatbot.knowledge.approve'), [
                'business_id' => $businessB->id,
            ])
            ->assertForbidden();

        $this->assertNull(
            BusinessKnowledge::query()->where('business_id', $businessB->id)->value('knowledge_approved_at')
        );

        // Context remains business A — approving does not retarget to B.
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('chatbot.knowledge.approve'))
            ->assertRedirect(route('chatbot.knowledge.edit'))
            ->assertSessionHasErrors('knowledge');

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('chatbot.activate'))
            ->assertRedirect(route('chatbot.index'))
            ->assertSessionHasErrors('chatbot');

        $this->assertNull(ChatbotSetting::query()->where('business_id', $businessB->id)->first());
        $this->assertNull(ChatbotSetting::query()->where('business_id', $businessA->id)->first());
        unset($userB);
    }

    public function test_client_supplied_business_id_cannot_retarget_approval(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a-gate');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b-gate');
        $this->seedCompleteKnowledge($businessA);
        $this->seedPricedProduct($businessA, 'GATE-A-SKU-1');
        $this->seedCompleteKnowledge($businessB);
        $this->seedPricedProduct($businessB, 'GATE-B-SKU-2');

        // Forged business_id cannot retarget approval (BusinessContext 403).
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('chatbot.knowledge.approve'), [
                'business_id' => $businessB->id,
                'knowledge_approved_by_user_id' => 999999,
            ])
            ->assertForbidden();

        $this->assertNull(
            BusinessKnowledge::query()->where('business_id', $businessB->id)->value('knowledge_approved_at')
        );
        $this->assertNull(
            BusinessKnowledge::query()->where('business_id', $businessA->id)->value('knowledge_approved_at')
        );

        // Client-supplied approver id is prohibited even when business context is valid.
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->from(route('chatbot.knowledge.edit'))
            ->post(route('chatbot.knowledge.approve'), [
                'knowledge_approved_by_user_id' => 999999,
            ])
            ->assertRedirect(route('chatbot.knowledge.edit'))
            ->assertSessionHasErrors('knowledge_approved_by_user_id');

        // Legitimate approval still uses active BusinessContext + authenticated user only.
        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->post(route('chatbot.knowledge.approve'))
            ->assertRedirect(route('chatbot.knowledge.edit'))
            ->assertSessionHas('success');

        $approvedA = BusinessKnowledge::query()->where('business_id', $businessA->id)->firstOrFail();
        $this->assertNotNull($approvedA->knowledge_approved_at);
        $this->assertSame((int) $userA->id, (int) $approvedA->knowledge_approved_by_user_id);
        $this->assertNull(
            BusinessKnowledge::query()->where('business_id', $businessB->id)->value('knowledge_approved_at')
        );
    }

    public function test_deactivation_remains_available_when_knowledge_is_incomplete(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');

        ChatbotSetting::query()->create([
            'business_id' => $business->id,
            'status' => ChatbotStatus::Active,
        ]);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->post(route('chatbot.pause'))
            ->assertRedirect(route('chatbot.index'))
            ->assertSessionHas('success');

        $this->assertSame(
            ChatbotStatus::Paused,
            ChatbotSetting::query()->where('business_id', $business->id)->firstOrFail()->status
        );
    }

    public function test_knowledge_and_control_center_ui_show_checklist_and_blocked_reason(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a-gate');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.knowledge.edit'))
            ->assertOk()
            ->assertSee('Activation readiness', false)
            ->assertSee('Incomplete', false)
            ->assertSee('Business description', false)
            ->assertSee('At least one active product with a selling price', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.index'))
            ->assertOk()
            ->assertSee('Business knowledge gate', false)
            ->assertSee('Incomplete', false)
            ->assertSee('required business knowledge is incomplete', false);
    }

    public function test_legacy_businesses_are_not_silently_auto_approved(): void
    {
        [, $business] = $this->memberWithBusiness('Legacy Shop', 'legacy-shop-gate');
        $this->seedCompleteKnowledge($business);
        $this->seedPricedProduct($business);

        $knowledge = BusinessKnowledge::query()->where('business_id', $business->id)->firstOrFail();
        $this->assertNull($knowledge->knowledge_approved_at);
        $this->assertNull($knowledge->knowledge_approved_by_user_id);
        $this->assertNull($knowledge->knowledge_approved_fingerprint);

        $evaluation = app(BusinessKnowledgeGateService::class)->evaluate($business);
        $this->assertSame(BusinessKnowledgeGateService::STATUS_AWAITING_APPROVAL, $evaluation['status']);
        $this->assertFalse($evaluation['is_approved']);

        $this->expectException(\InvalidArgumentException::class);
        app(ChatbotControlCenterService::class)->activate($business);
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
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        return [$user, $business];
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function seedCompleteKnowledge(Business $business, array $overrides = []): BusinessKnowledge
    {
        return app(BusinessKnowledgeService::class)->upsert(
            $business,
            $this->completeKnowledgePayload($overrides)
        );
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function completeKnowledgePayload(array $overrides = []): array
    {
        return array_merge([
            'description' => 'We sell linen fashion across Colombo.',
            'opening_hours' => 'Mon-Sat 10:00-18:00',
            'delivery_areas' => 'Colombo and suburbs',
            'delivery_fees_rules' => 'Flat fee inside Colombo',
            'delivery_fee_amount' => '350.00',
            'cod_available' => '1',
            'return_exchange_policy' => '7-day exchange for unused items',
            'assistant_instructions' => 'Reply in English or Sinhala. Collect name, phone, and address for orders. Escalate refund disputes to a human.',
            'faqs' => [
                ['question' => 'Do you deliver to Kandy?', 'answer' => 'Not yet.'],
            ],
        ], $overrides);
    }

    private function seedPricedProduct(
        Business $business,
        string $sku = 'GATE-SKU-1',
        string $price = '1500.00',
    ): Product {
        $product = Product::query()->create([
            'business_id' => $business->id,
            'sku' => $sku,
            'name' => 'Gate Product '.$sku,
            'description' => 'Priced active product',
            'is_active' => true,
        ]);

        ProductVariant::query()->create([
            'product_id' => $product->id,
            'sku' => $sku.'-V1',
            'name' => 'Default',
            'attributes' => ['colour' => 'blue', 'size' => 'M'],
            'price' => $price,
            'cost_price' => '50.00',
            'is_available' => true,
        ]);

        return $product->fresh(['variants']);
    }

    /**
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}

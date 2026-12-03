<?php

namespace Tests\Feature\Chatbot;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Chatbot\Services\BusinessKnowledgeService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Tests\TestCase;

class BusinessKnowledgeTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_member_can_view_and_save_business_knowledge(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->get(route('chatbot.knowledge.edit'))
            ->assertOk()
            ->assertSee('Business knowledge', false)
            ->assertSee('Shop A', false)
            ->assertSee('Activation readiness', false)
            ->assertSee('Incomplete', false);

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->put(route('chatbot.knowledge.update'), [
                'description' => 'We sell linen fashion.',
                'opening_hours' => 'Mon-Sat 10:00-18:00',
                'delivery_areas' => 'Colombo and suburbs',
                'delivery_fees_rules' => 'Flat fee inside Colombo',
                'delivery_fee_amount' => '350.00',
                'cod_available' => '1',
                'return_exchange_policy' => '7-day exchange for unused items',
                'assistant_instructions' => 'Prefer Sinhala greetings.',
                'faqs' => [
                    ['question' => 'Do you deliver to Kandy?', 'answer' => 'Not yet.'],
                    ['question' => '', 'answer' => ''],
                ],
            ])
            ->assertRedirect(route('chatbot.knowledge.edit'));

        $knowledge = BusinessKnowledge::query()->where('business_id', $business->id)->first();
        $this->assertNotNull($knowledge);
        $this->assertSame('We sell linen fashion.', $knowledge->description);
        $this->assertSame('350.00', $knowledge->delivery_fee_amount);
        $this->assertTrue($knowledge->cod_available);
        $this->assertCount(1, $knowledge->faqs);
        $this->assertSame('Do you deliver to Kandy?', $knowledge->faqs[0]['question']);
    }

    public function test_validation_rejects_oversized_and_partial_faq_entries(): void
    {
        [$user, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $this->actingAs($user)
            ->withSession($this->businessSession($business))
            ->from(route('chatbot.knowledge.edit'))
            ->put(route('chatbot.knowledge.update'), [
                'description' => str_repeat('x', BusinessKnowledgeService::MAX_DESCRIPTION + 1),
                'faqs' => [
                    ['question' => 'Only question', 'answer' => ''],
                ],
            ])
            ->assertRedirect(route('chatbot.knowledge.edit'))
            ->assertSessionHasErrors(['description', 'faqs.0.question']);

        $this->assertSame(0, BusinessKnowledge::query()->where('business_id', $business->id)->count());
    }

    public function test_tenant_cannot_view_or_update_another_tenants_business_knowledge(): void
    {
        [$userA, $businessA] = $this->memberWithBusiness('Shop A', 'shop-a');
        [, $businessB] = $this->memberWithBusiness('Shop B', 'shop-b');

        app(BusinessKnowledgeService::class)->upsert($businessB, [
            'description' => 'Secret shop B knowledge',
            'opening_hours' => 'Hidden hours',
            'faqs' => [
                ['question' => 'Secret Q', 'answer' => 'Secret A'],
            ],
        ]);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->get(route('chatbot.knowledge.edit'))
            ->assertOk()
            ->assertDontSee('Secret shop B knowledge', false)
            ->assertDontSee('Secret Q', false);

        $this->actingAs($userA)
            ->withSession($this->businessSession($businessA))
            ->put(route('chatbot.knowledge.update'), [
                'description' => 'Shop A description only',
                'cod_available' => 'unknown',
            ])
            ->assertRedirect(route('chatbot.knowledge.edit'));

        $this->assertSame(
            'Secret shop B knowledge',
            BusinessKnowledge::query()->where('business_id', $businessB->id)->value('description')
        );
        $this->assertSame(
            'Shop A description only',
            BusinessKnowledge::query()->where('business_id', $businessA->id)->value('description')
        );
    }

    public function test_unauthenticated_users_are_redirected(): void
    {
        $this->get(route('chatbot.knowledge.edit'))
            ->assertRedirect(route('sign-in'));
    }

    public function test_service_normalizes_money_without_floats(): void
    {
        [, $business] = $this->memberWithBusiness('Shop A', 'shop-a');

        $knowledge = app(BusinessKnowledgeService::class)->upsert($business, [
            'delivery_fee_amount' => '99.999',
        ]);

        $this->assertSame('100.00', $knowledge->delivery_fee_amount);

        $this->expectException(InvalidArgumentException::class);
        app(BusinessKnowledgeService::class)->upsert($business, [
            'delivery_fee_amount' => 'not-a-number',
        ]);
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
     * @return array<string, int>
     */
    private function businessSession(Business $business): array
    {
        return [BusinessContext::SESSION_KEY => $business->id];
    }
}

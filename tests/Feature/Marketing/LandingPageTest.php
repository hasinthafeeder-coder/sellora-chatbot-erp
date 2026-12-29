<?php

namespace Tests\Feature\Marketing;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LandingPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_landing_page_shows_bizbot_brand_and_real_routes(): void
    {
        $this->get(route('home'))
            ->assertOk()
            ->assertSee('BizBot by FeederGlobal', false)
            ->assertSee('Your next customer is already', false)
            ->assertSee('messaging you.', false)
            ->assertSee('Turn every conversation into a sales opportunity.', false)
            ->assertSee(route('register'), false)
            ->assertSee(route('sign-in'), false)
            ->assertSee(route('privacy-policy'), false)
            ->assertSee(route('terms-of-service'), false)
            ->assertSee('2990.00', false)
            ->assertSee('WhatsApp Business Platform', false)
            ->assertSee('Simulated product preview', false)
            ->assertSee('Start for your business', false)
            ->assertSee('Everything your sales workflow needs.', false)
            ->assertDontSee('unlimited AI processing free forever', false);

        $this->assertGuest();
    }

    public function test_landing_pricing_cta_preserves_subscribe_intent_on_register(): void
    {
        $this->get(route('register', ['intent' => 'subscribe']))
            ->assertOk()
            ->assertSee('Create your BizBot account', false)
            ->assertSee('subscribe', false);
    }

    public function test_authenticated_user_can_open_landing_and_see_dashboard_link(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('home'))
            ->assertOk()
            ->assertSee(route('dashboard'), false)
            ->assertSee('BizBot by FeederGlobal', false);
    }

    public function test_credit_packs_are_hidden_until_configured(): void
    {
        config([
            'stripe.enabled' => false,
            'stripe.credit_packs' => [],
        ]);

        $this->get(route('home'))
            ->assertOk()
            ->assertSee('Self-serve prepaid credit packs are not offered on this deployment yet', false)
            ->assertDontSee('Stripe Price IDs', false);
    }
}

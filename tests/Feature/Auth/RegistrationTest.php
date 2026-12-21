<?php

namespace Tests\Feature\Auth;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBER_ROLE = 'member';

    public function test_register_page_is_shown_to_guests(): void
    {
        $this->get(route('register'))
            ->assertOk()
            ->assertSee('Create your BizBot account', false)
            ->assertSee(route('sign-in'), false);
    }

    public function test_guest_can_register_and_is_guided_to_create_business(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Hasintha Tenant',
            'email' => 'new-tenant@example.com',
            'password' => 'password-secret-1',
            'password_confirmation' => 'password-secret-1',
        ])
            ->assertRedirect(route('businesses.create'));

        $this->assertAuthenticated();

        $user = User::query()->where('email', 'new-tenant@example.com')->first();
        $this->assertNotNull($user);
        $this->assertFalse($user->isPlatformAdmin());

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No business membership', false)
            ->assertSee('Create business', false)
            ->assertSee('No business yet', false)
            ->assertDontSee('href="/products"', false)
            ->assertDontSee('Search products, customers, orders, conversations', false);

        $registered = SecurityAuditEvent::query()
            ->where('event_type', 'auth.registered')
            ->where('user_id', $user->id)
            ->first();

        $this->assertNotNull($registered);
        $this->assertArrayNotHasKey('email', $registered->metadata ?? []);
        $this->assertArrayNotHasKey('password', $registered->metadata ?? []);
    }

    public function test_register_zero_business_then_create_business_enforces_tenant_isolation(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Onboarding Tenant',
            'email' => 'onboarding@example.com',
            'password' => 'password-secret-1',
            'password_confirmation' => 'password-secret-1',
        ])->assertRedirect(route('businesses.create'));

        $user = User::query()->where('email', 'onboarding@example.com')->firstOrFail();

        $this->get(route('products.index'))->assertForbidden();
        $this->get(route('chatbot.index'))->assertForbidden();

        $this->post(route('businesses.store'), [
            'name' => 'Onboarding Shop',
        ])->assertRedirect(route('dashboard'));

        $business = Business::query()->where('slug', 'onboarding-shop')->first();
        $this->assertNotNull($business);
        $this->assertSame($business->id, session(BusinessContext::SESSION_KEY));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('No business membership', false)
            ->assertSee('Onboarding Shop', false)
            ->assertSee('href="/products"', false)
            ->assertSee('href="/orders"', false)
            ->assertSee('href="/inventory"', false);

        $foreignOwner = User::factory()->create();
        $foreign = app(BusinessService::class)->create([
            'name' => 'Foreign Isolation',
            'slug' => 'foreign-isolation',
        ]);
        app(BusinessService::class)->addMembership($foreign, $foreignOwner, self::MEMBER_ROLE);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $foreign->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame($business->id, session(BusinessContext::SESSION_KEY));

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $foreign->id])
            ->get(route('products.index'))
            ->assertForbidden();
    }

    public function test_register_rejects_platform_admin_self_elevation(): void
    {
        $this->from(route('register'))
            ->post(route('register.store'), [
                'name' => 'Attacker',
                'email' => 'attacker@example.com',
                'password' => 'password-secret-1',
                'password_confirmation' => 'password-secret-1',
                'is_platform_admin' => true,
            ])
            ->assertRedirect(route('register'))
            ->assertSessionHasErrors('is_platform_admin');

        $this->assertGuest();
        $this->assertDatabaseMissing('users', ['email' => 'attacker@example.com']);
    }
}

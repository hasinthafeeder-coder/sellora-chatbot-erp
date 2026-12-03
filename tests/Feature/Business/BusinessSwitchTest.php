<?php

namespace Tests\Feature\Business;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Products\Models\Product;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Functional business switcher + membership-gated context activation.
 *
 * Platform-admin flags and membership.role labels never bypass tenant checks.
 */
class BusinessSwitchTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    /** Misleading label used only to prove role strings are not authorization. */
    private const MISLEADING_ROLE_LABEL = 'platform-admin';

    public function test_member_of_two_businesses_can_switch_from_a_to_b(): void
    {
        $user = User::factory()->create();
        $businessA = $this->makeBusiness('Alpha Shop', 'alpha-shop');
        $businessB = $this->makeBusiness('Beta Shop', 'beta-shop');
        $this->attach($user, $businessA);
        $this->attach($user, $businessB);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->post(route('business.switch'), ['business_id' => $businessB->id])
            ->assertRedirect(route('dashboard'));

        $this->assertSame($businessB->id, session(BusinessContext::SESSION_KEY));
    }

    public function test_session_and_workspace_use_switched_business(): void
    {
        $user = User::factory()->create();
        $businessA = $this->makeBusiness('Alpha Shop', 'alpha-shop');
        $businessB = $this->makeBusiness('Beta Shop', 'beta-shop');
        $this->attach($user, $businessA);
        $this->attach($user, $businessB);

        Product::query()->create([
            'business_id' => $businessA->id,
            'name' => 'Alpha Only Product',
            'sku' => 'ALPHA-ONLY',
            'description' => null,
            'is_active' => true,
        ]);
        Product::query()->create([
            'business_id' => $businessB->id,
            'name' => 'Beta Only Product',
            'sku' => 'BETA-ONLY',
            'description' => null,
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->post(route('business.switch'), ['business_id' => $businessB->id])
            ->assertRedirect(route('dashboard'));

        $this->assertSame($businessB->id, session(BusinessContext::SESSION_KEY));

        $this->get(route('products.index'))
            ->assertOk()
            ->assertSee('Beta Only Product', false)
            ->assertDontSee('Alpha Only Product', false);

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Beta Shop', false);
    }

    public function test_user_who_belongs_only_to_a_cannot_switch_to_b(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $businessA = $this->makeBusiness('Alpha Shop', 'alpha-shop');
        $businessB = $this->makeBusiness('Beta Shop', 'beta-shop');
        $this->attach($user, $businessA);
        $this->attach($other, $businessB);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $businessB->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame($businessA->id, session(BusinessContext::SESSION_KEY));
    }

    public function test_cannot_switch_to_inactive_business(): void
    {
        $user = User::factory()->create();
        $businessA = $this->makeBusiness('Alpha Shop', 'alpha-shop');
        $businessB = $this->makeBusiness('Beta Shop', 'beta-shop');
        $this->attach($user, $businessA);
        $this->attach($user, $businessB);
        $businessB->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $businessB->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame($businessA->id, session(BusinessContext::SESSION_KEY));
    }

    public function test_cannot_switch_through_inactive_membership(): void
    {
        $user = User::factory()->create();
        $businessA = $this->makeBusiness('Alpha Shop', 'alpha-shop');
        $businessB = $this->makeBusiness('Beta Shop', 'beta-shop');
        $this->attach($user, $businessA);
        $membershipB = $this->attach($user, $businessB);
        $membershipB->update(['is_active' => false]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $businessB->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame($businessA->id, session(BusinessContext::SESSION_KEY));
    }

    public function test_failed_switch_preserves_previous_valid_active_business(): void
    {
        $user = User::factory()->create();
        $stranger = User::factory()->create();
        $businessA = $this->makeBusiness('Alpha Shop', 'alpha-shop');
        $businessB = $this->makeBusiness('Beta Shop', 'beta-shop');
        $this->attach($user, $businessA);
        $this->attach($stranger, $businessB);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $businessB->id])
            ->assertSessionHasErrors('business_id');

        $this->assertSame($businessA->id, session(BusinessContext::SESSION_KEY));

        $this->get(route('products.index'))
            ->assertOk();
    }

    public function test_platform_admin_without_membership_cannot_switch_into_business(): void
    {
        $admin = User::factory()->platformAdmin()->create();
        $member = User::factory()->create();
        $business = $this->makeBusiness('Tenant Shop', 'tenant-shop');
        $this->attach($member, $business);

        $this->assertTrue($admin->isPlatformAdmin());

        $this->actingAs($admin)
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $business->id])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertNull(session(BusinessContext::SESSION_KEY));
    }

    public function test_misleading_membership_role_label_cannot_bypass_membership_validation(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $businessA = $this->makeBusiness('Alpha Shop', 'alpha-shop');
        $businessB = $this->makeBusiness('Beta Shop', 'beta-shop');
        $this->attach($user, $businessA, self::MISLEADING_ROLE_LABEL);
        $this->attach($other, $businessB, self::MISLEADING_ROLE_LABEL);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => $businessB->id])
            ->assertSessionHasErrors('business_id');

        $this->assertSame($businessA->id, session(BusinessContext::SESSION_KEY));
    }

    public function test_guests_cannot_invoke_switch_action(): void
    {
        $business = $this->makeBusiness('Solo', 'solo');

        $this->post(route('business.switch'), ['business_id' => $business->id])
            ->assertRedirect(route('sign-in'));

        $this->assertNull(session(BusinessContext::SESSION_KEY));
    }

    public function test_forged_and_malformed_switch_input_fails_safely(): void
    {
        $user = User::factory()->create();
        $businessA = $this->makeBusiness('Alpha Shop', 'alpha-shop');
        $this->attach($user, $businessA);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => 999999])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame($businessA->id, session(BusinessContext::SESSION_KEY));

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), ['business_id' => 'not-an-id'])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame($businessA->id, session(BusinessContext::SESSION_KEY));

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $businessA->id])
            ->from(route('dashboard'))
            ->post(route('business.switch'), [])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHasErrors('business_id');

        $this->assertSame($businessA->id, session(BusinessContext::SESSION_KEY));
    }

    public function test_switcher_lists_only_active_membership_businesses(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $activeA = $this->makeBusiness('Active Alpha', 'active-alpha');
        $activeB = $this->makeBusiness('Active Beta', 'active-beta');
        $inactiveBusiness = $this->makeBusiness('Inactive Co', 'inactive-co');
        $inactiveMembershipBusiness = $this->makeBusiness('Inactive Membership Co', 'inactive-membership-co');
        $foreign = $this->makeBusiness('Foreign Co', 'foreign-co');

        $this->attach($user, $activeA);
        $this->attach($user, $activeB);
        $this->attach($user, $inactiveBusiness);
        $inactiveBusiness->update(['is_active' => false]);
        $inactiveMembership = $this->attach($user, $inactiveMembershipBusiness);
        $inactiveMembership->update(['is_active' => false]);
        $this->attach($other, $foreign);

        $response = $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $activeA->id])
            ->get(route('dashboard'));

        $response->assertOk()
            ->assertSee('Active Alpha', false)
            ->assertSee('Active Beta', false)
            ->assertSee(route('business.switch'), false)
            ->assertDontSee('Inactive Co', false)
            ->assertDontSee('Inactive Membership Co', false)
            ->assertDontSee('Foreign Co', false);
    }

    public function test_single_business_user_sees_name_without_switch_controls(): void
    {
        $user = User::factory()->create();
        $business = $this->makeBusiness('Only Shop', 'only-shop');
        $this->attach($user, $business);

        $response = $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Only Shop', false)
            ->assertDontSee(route('business.switch'), false);

        // Single-business users must not get the business switcher listbox.
        // Workspace search also uses aria-haspopup="listbox" — scope this check to the switcher.
        $this->assertStringNotContainsString('aria-label="Select business"', $response->getContent());
        $this->assertStringNotContainsString('chevrons-up-down', $response->getContent());
    }

    private function makeBusiness(string $name, string $slug): Business
    {
        return app(BusinessService::class)->create([
            'name' => $name,
            'slug' => $slug,
        ]);
    }

    private function attach(User $user, Business $business, string $role = self::TEST_ROLE): BusinessMembership
    {
        return app(BusinessService::class)->addMembership($business, $user, $role);
    }
}

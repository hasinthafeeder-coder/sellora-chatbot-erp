<?php

namespace Tests\Feature\Privacy;

use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Public Terms of Service page for visitor transparency and Meta publishing.
 *
 * Must remain reachable without authentication or tenant membership and must
 * not depend on BusinessContext.
 */
class TermsOfServicePageTest extends TestCase
{
    use RefreshDatabase;

    public function test_terms_of_service_is_publicly_accessible_without_authentication(): void
    {
        $this->get('/terms-of-service')
            ->assertOk()
            ->assertSee('Terms of Service', false)
            ->assertSee('The BizBot service', false)
            ->assertSee('Accounts and access', false)
            ->assertSee('Your responsibilities', false)
            ->assertSee('Prohibited use', false)
            ->assertSee('Business and customer data responsibilities', false)
            ->assertSee('Third-party integrations', false)
            ->assertSee('deauthorize and data-deletion callbacks', false)
            ->assertSee('AI-assisted features', false)
            ->assertSee('Plans, metering, and payment', false)
            ->assertSee('Disclaimers and liability limitations', false)
            ->assertSee('Effective date', false)
            ->assertSee('Privacy Policy', false)
            ->assertSee('<meta name="description"', false);

        $this->assertGuest();
    }

    public function test_terms_of_service_named_route_resolves_without_tenant_membership(): void
    {
        $this->get(route('terms-of-service'))
            ->assertOk()
            ->assertSee('BizBot', false)
            ->assertSee('FeederGlobal', false)
            ->assertDontSee('Dashboard', false)
            ->assertDontSee('No business membership', false);
    }

    public function test_authenticated_user_without_membership_can_open_terms_of_service(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('terms-of-service'))
            ->assertOk()
            ->assertSee('Terms of Service', false)
            ->assertSee('AI-assisted features', false);
    }

    public function test_authenticated_member_can_open_terms_without_workspace_shell_dependency(): void
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Terms Shop',
            'slug' => 'terms-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, 'owner');

        $this->actingAs($user)
            ->get('/terms-of-service')
            ->assertOk()
            ->assertSee('Terms of Service', false)
            ->assertDontSee('aria-label="Workspace"', false)
            ->assertDontSee('Sign out', false);
    }

    public function test_sign_in_page_links_to_privacy_and_terms(): void
    {
        $this->get(route('sign-in'))
            ->assertOk()
            ->assertSee(route('privacy-policy'), false)
            ->assertSee(route('terms-of-service'), false);
    }
}

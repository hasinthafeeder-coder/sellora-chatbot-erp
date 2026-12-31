<?php

namespace Tests\Feature\Privacy;

use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Public Privacy Policy page for Meta publishing and visitor transparency.
 *
 * Must remain reachable without authentication or tenant membership and must
 * not depend on BusinessContext.
 */
class PrivacyPolicyPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_privacy_policy_is_publicly_accessible_without_authentication(): void
    {
        $this->get('/privacy-policy')
            ->assertOk()
            ->assertSee('Privacy Policy', false)
            ->assertSee('Information we collect', false)
            ->assertSee('Customer messages, WhatsApp media, and AI processing', false)
            ->assertSee('Inbound messaging media', false)
            ->assertSee('leadgen_id', false)
            ->assertSee('ctwa_clid', false)
            ->assertSee('Sharing and third-party service providers', false)
            ->assertSee('Retention and security', false)
            ->assertSee('Your privacy rights', false)
            ->assertSee('Data deletion request procedure', false)
            ->assertSee('data-deletion callbacks', false)
            ->assertSee('Contact for privacy inquiries', false)
            ->assertSee('Policy updates', false)
            ->assertSee('Effective date', false)
            ->assertSee('Terms of Service', false)
            ->assertSee('<meta name="description"', false);

        $this->assertGuest();
    }

    public function test_privacy_policy_named_route_resolves_without_tenant_membership(): void
    {
        $this->get(route('privacy-policy'))
            ->assertOk()
            ->assertSee('BizBot', false)
            ->assertSee('FeederGlobal', false)
            ->assertDontSee('Dashboard', false)
            ->assertDontSee('No business membership', false);
    }

    public function test_authenticated_user_without_membership_can_open_privacy_policy(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('privacy-policy'))
            ->assertOk()
            ->assertSee('Privacy Policy', false)
            ->assertSee('Data deletion request procedure', false);
    }

    public function test_authenticated_member_can_open_privacy_policy_without_workspace_shell_dependency(): void
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Privacy Shop',
            'slug' => 'privacy-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, 'owner');

        $this->actingAs($user)
            ->get('/privacy-policy')
            ->assertOk()
            ->assertSee('Privacy Policy', false)
            ->assertDontSee('aria-label="Workspace"', false)
            ->assertDontSee('Sign out', false);
    }
}

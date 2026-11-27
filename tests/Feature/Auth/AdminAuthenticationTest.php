<?php

namespace Tests\Feature\Auth;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Models\User;
use Database\Seeders\DevPlatformAdminSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class AdminAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const TENANT_ROLE = 'member';

    private const OWNER_LABEL_THAT_MUST_NOT_GRANT_PLATFORM = 'owner';

    public function test_admin_sign_in_page_is_shown_to_guests(): void
    {
        $this->get(route('admin.sign-in'))
            ->assertOk()
            ->assertSee('System Admin sign in', false)
            ->assertSee('name="email"', false)
            ->assertSee('name="password"', false)
            ->assertSee(route('sign-in'), false);
    }

    public function test_successful_platform_admin_login_redirects_to_admin_landing(): void
    {
        $admin = User::factory()->platformAdmin()->create([
            'email' => 'ops@example.com',
            'password' => Hash::make('secret-password'),
        ]);

        $this->post(route('admin.sign-in.store'), [
            'email' => 'ops@example.com',
            'password' => 'secret-password',
        ])
            ->assertRedirect(route('admin.landing'));

        $this->assertAuthenticatedAs($admin);
        $this->assertSame(
            AuthenticatedSessionController::PORTAL_ADMIN,
            session(AuthenticatedSessionController::PORTAL_SESSION_KEY)
        );
        $this->assertNull(session(BusinessContext::SESSION_KEY));

        $this->get(route('admin.landing'))
            ->assertOk()
            ->assertSee('Sellora System Administration', false);
    }

    public function test_invalid_admin_credentials_show_generic_error(): void
    {
        User::factory()->platformAdmin()->create([
            'email' => 'ops@example.com',
            'password' => Hash::make('secret-password'),
        ]);

        $this->from(route('admin.sign-in'))
            ->post(route('admin.sign-in.store'), [
                'email' => 'ops@example.com',
                'password' => 'wrong-password',
            ])
            ->assertRedirect(route('admin.sign-in'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_tenant_member_cannot_use_admin_login_even_with_valid_password(): void
    {
        $user = User::factory()->create([
            'email' => 'tenant@example.com',
            'password' => Hash::make('secret-password'),
            'is_platform_admin' => false,
        ]);
        $business = app(BusinessService::class)->create([
            'name' => 'Tenant Shop',
            'slug' => 'tenant-shop-admin-login',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TENANT_ROLE);

        $this->from(route('admin.sign-in'))
            ->post(route('admin.sign-in.store'), [
                'email' => 'tenant@example.com',
                'password' => 'secret-password',
            ])
            ->assertRedirect(route('admin.sign-in'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_membership_owner_label_cannot_use_admin_login(): void
    {
        $user = User::factory()->create([
            'email' => 'owner-label@example.com',
            'password' => Hash::make('secret-password'),
            'is_platform_admin' => false,
        ]);
        $business = app(BusinessService::class)->create([
            'name' => 'Owner Label Shop',
            'slug' => 'owner-label-shop',
        ]);
        app(BusinessService::class)->addMembership(
            $business,
            $user,
            self::OWNER_LABEL_THAT_MUST_NOT_GRANT_PLATFORM,
        );

        $this->from(route('admin.sign-in'))
            ->post(route('admin.sign-in.store'), [
                'email' => 'owner-label@example.com',
                'password' => 'secret-password',
            ])
            ->assertRedirect(route('admin.sign-in'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
        $this->assertFalse($user->fresh()->isPlatformAdmin());
    }

    public function test_guest_accessing_admin_is_redirected_to_admin_sign_in(): void
    {
        $this->get('/admin')
            ->assertRedirect(route('admin.sign-in'));

        $this->get(route('admin.landing'))
            ->assertRedirect(route('admin.sign-in'));

        $this->get(route('admin.businesses.index'))
            ->assertRedirect(route('admin.sign-in'));
    }

    public function test_tenant_owner_login_cannot_reach_admin_routes(): void
    {
        $user = User::factory()->create([
            'email' => 'workspace@example.com',
            'password' => Hash::make('secret-password'),
        ]);
        $business = app(BusinessService::class)->create([
            'name' => 'Workspace Shop',
            'slug' => 'workspace-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TENANT_ROLE);

        $this->post(route('sign-in.store'), [
            'email' => 'workspace@example.com',
            'password' => 'secret-password',
        ])->assertRedirect(route('dashboard'));

        $this->get(route('admin.landing'))->assertForbidden();
        $this->get(route('admin.businesses.index'))->assertForbidden();
        $this->post(route('admin.businesses.deactivate', $business))->assertForbidden();
    }

    public function test_unauthorized_user_cannot_perform_platform_admin_actions(): void
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->create([
            'name' => 'Action Target',
            'slug' => 'action-target',
        ]);

        $this->actingAs($user)
            ->post(route('admin.businesses.deactivate', $business))
            ->assertForbidden();

        $this->assertTrue($business->fresh()->is_active);
    }

    public function test_admin_logout_invalidates_session_and_returns_to_admin_sign_in(): void
    {
        $admin = User::factory()->platformAdmin()->create([
            'email' => 'logout-admin@example.com',
            'password' => Hash::make('secret-password'),
        ]);

        $this->post(route('admin.sign-in.store'), [
            'email' => 'logout-admin@example.com',
            'password' => 'secret-password',
        ])->assertRedirect(route('admin.landing'));

        $this->assertAuthenticatedAs($admin);

        $this->post(route('sign-out'))
            ->assertRedirect(route('admin.sign-in'));

        $this->assertGuest();
        $this->get(route('admin.landing'))
            ->assertRedirect(route('admin.sign-in'));
    }

    public function test_authenticated_platform_admin_is_redirected_away_from_admin_sign_in(): void
    {
        $admin = User::factory()->platformAdmin()->create();

        $this->actingAs($admin)
            ->get(route('admin.sign-in'))
            ->assertRedirect(route('admin.landing'));
    }

    public function test_create_platform_admin_command_grants_explicit_capability(): void
    {
        $exit = Artisan::call('sellora:create-platform-admin', [
            'email' => 'provisioned@example.com',
            '--name' => 'Provisioned Admin',
            '--password' => 'Secret-password-1',
        ]);

        $this->assertSame(0, $exit);

        $user = User::query()->where('email', 'provisioned@example.com')->first();
        $this->assertNotNull($user);
        $this->assertTrue($user->isPlatformAdmin());
        $this->assertTrue(Hash::check('Secret-password-1', $user->password));

        $this->post(route('admin.sign-in.store'), [
            'email' => 'provisioned@example.com',
            'password' => 'Secret-password-1',
        ])->assertRedirect(route('admin.landing'));
    }

    public function test_dev_platform_admin_seeder_is_disabled_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DevPlatformAdminSeeder refuses to run in production.');

        app(DevPlatformAdminSeeder::class)->run();
    }

    public function test_dev_platform_admin_seeder_creates_local_account_outside_production(): void
    {
        $this->seed(DevPlatformAdminSeeder::class);

        $user = User::query()->where('email', DevPlatformAdminSeeder::EMAIL)->first();
        $this->assertNotNull($user);
        $this->assertTrue($user->isPlatformAdmin());
        $this->assertTrue(Hash::check(DevPlatformAdminSeeder::PASSWORD, $user->password));
        $this->assertFalse($user->businessMemberships()->exists());
    }
}

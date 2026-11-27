<?php

namespace Tests\Feature\Auth;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Database\Seeders\DevWorkspaceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use RuntimeException;
use Tests\TestCase;

class AuthenticationTest extends TestCase
{
    use RefreshDatabase;

    private const TEST_ROLE = 'member';

    public function test_sign_in_page_is_shown_to_guests(): void
    {
        $this->get(route('sign-in'))
            ->assertOk()
            ->assertSee('Tenant Owner sign in', false)
            ->assertSee('name="email"', false)
            ->assertSee('name="password"', false)
            ->assertSee(route('admin.sign-in'), false)
            ->assertDontSee('does not accept credentials', false);
    }

    public function test_successful_login_regenerates_session_and_redirects_to_dashboard(): void
    {
        $user = User::factory()->create([
            'email' => 'member@example.com',
            'password' => Hash::make('secret-password'),
        ]);
        $business = app(BusinessService::class)->create([
            'name' => 'Member Shop',
            'slug' => 'member-shop',
        ]);
        app(BusinessService::class)->addMembership($business, $user, self::TEST_ROLE);

        $this->post(route('sign-in.store'), [
            'email' => 'member@example.com',
            'password' => 'secret-password',
        ])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);
        $this->assertSame($business->id, session(BusinessContext::SESSION_KEY));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Dashboard', false)
            ->assertDontSee('No business membership', false);
    }

    public function test_invalid_credentials_show_generic_error(): void
    {
        User::factory()->create([
            'email' => 'member@example.com',
            'password' => Hash::make('secret-password'),
        ]);

        $this->from(route('sign-in'))
            ->post(route('sign-in.store'), [
                'email' => 'member@example.com',
                'password' => 'wrong-password',
            ])
            ->assertRedirect(route('sign-in'))
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_logout_invalidates_session(): void
    {
        $user = User::factory()->create([
            'email' => 'logout@example.com',
            'password' => Hash::make('secret-password'),
        ]);

        $this->post(route('sign-in.store'), [
            'email' => 'logout@example.com',
            'password' => 'secret-password',
        ])->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user);

        $this->post(route('sign-out'))
            ->assertRedirect(route('sign-in'));

        $this->assertGuest();
        $this->get(route('dashboard'))
            ->assertRedirect(route('sign-in'));
    }

    public function test_authenticated_user_is_redirected_away_from_sign_in(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->get(route('sign-in'))
            ->assertRedirect(route('dashboard'));
    }

    public function test_user_without_membership_sees_empty_state_and_cannot_open_business_routes(): void
    {
        $user = User::factory()->create([
            'email' => 'orphan@example.com',
            'password' => Hash::make('secret-password'),
        ]);

        $this->post(route('sign-in.store'), [
            'email' => 'orphan@example.com',
            'password' => 'secret-password',
        ])->assertRedirect(route('dashboard'));

        $this->assertNull(session(BusinessContext::SESSION_KEY));

        $this->get(route('dashboard'))
            ->assertOk()
            ->assertSee('No business membership', false)
            ->assertSee('Create business', false)
            ->assertSee(route('businesses.create'), false);

        $this->get(route('conversations'))->assertForbidden();
        $this->get(route('products.index'))->assertForbidden();
        $this->get(route('inventory.index'))->assertForbidden();
        $this->get(route('orders.index'))->assertForbidden();
    }

    public function test_cross_business_access_remains_blocked_after_login(): void
    {
        $userA = User::factory()->create([
            'email' => 'a@example.com',
            'password' => Hash::make('secret-password'),
        ]);
        $userB = User::factory()->create();
        $businessA = app(BusinessService::class)->create([
            'name' => 'Shop A',
            'slug' => 'shop-a',
        ]);
        $businessB = app(BusinessService::class)->create([
            'name' => 'Shop B',
            'slug' => 'shop-b',
        ]);
        app(BusinessService::class)->addMembership($businessA, $userA, self::TEST_ROLE);
        app(BusinessService::class)->addMembership($businessB, $userB, self::TEST_ROLE);

        $this->post(route('sign-in.store'), [
            'email' => 'a@example.com',
            'password' => 'secret-password',
        ])->assertRedirect(route('dashboard'));

        $this->withSession([BusinessContext::SESSION_KEY => $businessB->id])
            ->get(route('products.index'))
            ->assertForbidden();

        $this->withHeaders([BusinessContext::HEADER_NAME => (string) $businessB->id])
            ->get(route('products.index'))
            ->assertForbidden();
    }

    public function test_dev_workspace_seeder_is_disabled_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('DevWorkspaceSeeder refuses to run in production.');

        // Call the seeder directly so Laravel's production SeedCommand confirm prompt
        // does not mask the seeder's own production guard.
        app(DevWorkspaceSeeder::class)->run();
    }

    public function test_dev_workspace_seeder_creates_local_account_outside_production(): void
    {
        $this->seed(DevWorkspaceSeeder::class);

        $this->assertDatabaseHas('users', [
            'email' => DevWorkspaceSeeder::EMAIL,
        ]);

        $user = User::query()->where('email', DevWorkspaceSeeder::EMAIL)->first();
        $this->assertNotNull($user);
        $this->assertTrue(Hash::check(DevWorkspaceSeeder::PASSWORD, $user->password));
        $this->assertTrue(
            $user->businessMemberships()->where('is_active', true)->exists()
        );
    }
}

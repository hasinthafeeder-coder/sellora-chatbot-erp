<?php

namespace Tests\Feature\Auth;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Domain\Users\Jobs\SendPasswordResetLink;
use App\Domain\Users\Mail\PasswordResetMail;
use App\Domain\Users\Models\BusinessMembership;
use App\Domain\Users\Services\PasswordResetService;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use RuntimeException;
use Tests\TestCase;

class PasswordResetTest extends TestCase
{
    use RefreshDatabase;

    private const NEW_PASSWORD = 'brand-new-password';

    protected function setUp(): void
    {
        parent::setUp();

        // Failed resets are padded to a minimum duration; do not really wait.
        Sleep::fake();
    }

    public function test_sign_in_page_links_to_forgot_password(): void
    {
        $this->get(route('sign-in'))
            ->assertOk()
            ->assertSee(route('password.request'), false);

        $this->get(route('password.request'))->assertOk();
    }

    public function test_full_reset_flow_changes_the_password(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $oldRememberToken = $user->remember_token;

        $url = $this->requestLinkFor('owner@example.com');

        $this->get($url)
            ->assertOk()
            ->assertSee('owner@example.com')
            ->assertHeader('Referrer-Policy', 'same-origin');

        $this->submitReset('owner@example.com', $this->tokenFrom($url))
            ->assertRedirect(route('sign-in'))
            ->assertSessionHasNoErrors();

        $this->assertGuest();
        $user->refresh();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->password));
        $this->assertNotSame($oldRememberToken, $user->remember_token);

        $this->post(route('sign-in.store'), [
            'email' => 'owner@example.com',
            'password' => self::NEW_PASSWORD,
        ])->assertRedirect(route('dashboard'));
        $this->assertAuthenticatedAs($user);
    }

    public function test_known_and_unknown_emails_get_the_same_response_and_the_same_job(): void
    {
        Queue::fake();
        User::factory()->create(['email' => 'known@example.com']);

        foreach (['known@example.com', 'unknown@example.com'] as $email) {
            $this->post(route('password.email'), ['email' => $email])
                ->assertRedirect(route('password.request'))
                ->assertSessionHasNoErrors()
                ->assertSessionHas('reset_link_requested', PasswordResetController::LINK_REQUESTED_MESSAGE);

            Queue::assertPushed(SendPasswordResetLink::class, fn ($job) => $job->email === $email);
        }

        // Nothing account-specific may happen inside the request itself.
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_unknown_email_sends_nothing(): void
    {
        Mail::fake();

        $this->post(route('password.email'), ['email' => 'nobody@example.com'])
            ->assertSessionHasNoErrors();

        Mail::assertNothingOutgoing();
        $this->assertDatabaseCount('password_reset_tokens', 0);
    }

    public function test_reset_errors_do_not_reveal_whether_the_account_exists(): void
    {
        User::factory()->create(['email' => 'known@example.com']);
        $this->requestLinkFor('known@example.com');

        foreach (['known@example.com', 'unknown@example.com'] as $email) {
            $this->submitReset($email, 'wrong-token')
                ->assertSessionHasErrors(['email' => PasswordResetController::RESET_FAILED_MESSAGE]);
        }

        // Both failures were padded to the longer minimum duration.
        Sleep::assertSlept(fn ($duration) => $duration->totalMilliseconds > 500, 2);
    }

    public function test_token_works_only_once(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $token = $this->tokenFrom($this->requestLinkFor('owner@example.com'));

        $this->submitReset('owner@example.com', $token)->assertSessionHasNoErrors();
        $this->assertDatabaseCount('password_reset_tokens', 0);

        $this->submitReset('owner@example.com', $token, 'another-password')
            ->assertSessionHasErrors('email');

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));
    }

    public function test_expired_token_is_rejected(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $token = $this->tokenFrom($this->requestLinkFor('owner@example.com'));

        $this->travel(61)->minutes();

        $this->submitReset('owner@example.com', $token)->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_a_newer_link_replaces_the_older_one(): void
    {
        User::factory()->create(['email' => 'owner@example.com']);
        $first = $this->tokenFrom($this->requestLinkFor('owner@example.com'));

        $this->travel(2)->minutes();
        $second = $this->tokenFrom($this->requestLinkFor('owner@example.com'));

        $this->submitReset('owner@example.com', $first)->assertSessionHasErrors('email');
        $this->submitReset('owner@example.com', $second)->assertSessionHasNoErrors();
    }

    public function test_tenant_a_token_cannot_reset_tenant_b_user(): void
    {
        [$userA] = $this->tenant('Tenant A', 'a@example.com');
        [$userB, $businessB] = $this->tenant('Tenant B', 'b@example.com');
        $membershipsBefore = BusinessMembership::query()->orderBy('id')->get()->toArray();

        $tokenA = $this->tokenFrom($this->requestLinkFor('a@example.com'));

        $this->submitReset('b@example.com', $tokenA)->assertSessionHasErrors('email');
        $this->assertTrue(Hash::check('password', $userB->fresh()->password));

        // Extra client-supplied identifiers are ignored.
        $this->post(route('password.update'), [
            'token' => $tokenA,
            'email' => 'a@example.com',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
            'user_id' => $userB->id,
            'business_id' => $businessB->id,
        ])->assertSessionHasNoErrors();

        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $userA->fresh()->password));
        $this->assertTrue(Hash::check('password', $userB->fresh()->password));
        $this->assertSame(
            $membershipsBefore,
            BusinessMembership::query()->orderBy('id')->get()->toArray(),
        );
    }

    public function test_platform_admin_is_excluded_without_revealing_it(): void
    {
        Mail::fake();
        $admin = User::factory()->platformAdmin()->create(['email' => 'admin@example.com']);

        $this->post(route('password.email'), ['email' => 'admin@example.com'])
            ->assertSessionHas('reset_link_requested', PasswordResetController::LINK_REQUESTED_MESSAGE);
        Mail::assertNothingOutgoing();

        // Even a valid token (for example, issued before promotion) must not work.
        $token = Password::createToken($admin);
        $this->submitReset('admin@example.com', $token)
            ->assertSessionHasErrors(['email' => PasswordResetController::RESET_FAILED_MESSAGE]);
        $this->assertTrue(Hash::check('password', $admin->fresh()->password));
    }

    public function test_email_case_does_not_matter_unless_it_is_ambiguous(): void
    {
        $user = User::factory()->create(['email' => 'Mixed.Case@Example.com']);

        $token = $this->tokenFrom($this->requestLinkFor('mixed.case@example.com'));
        $this->submitReset('MIXED.CASE@example.com', $token)->assertSessionHasNoErrors();
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $user->fresh()->password));

        User::factory()->create(['email' => 'TWIN@example.com']);
        User::factory()->create(['email' => 'Twin@example.com']);
        Mail::fake();
        app(PasswordResetService::class)->sendLink('twin@example.com');
        Mail::assertNothingOutgoing();
    }

    public function test_reset_signs_out_existing_sessions(): void
    {
        [$user] = $this->tenant('Tenant A', 'owner@example.com');

        $this->post(route('sign-in.store'), [
            'email' => 'owner@example.com',
            'password' => 'password',
        ])->assertRedirect(route('dashboard'));

        // Reload the user from the session, as a new HTTP request would.
        Auth::forgetGuards();
        $this->get(route('dashboard'))->assertOk();

        // The reset happens on another device.
        $this->assertTrue(app(PasswordResetService::class)->reset(
            'owner@example.com',
            Password::createToken($user),
            self::NEW_PASSWORD,
            request(),
        ));

        Auth::forgetGuards();
        $this->get(route('dashboard'))->assertRedirect(route('sign-in'));
        $this->assertGuest();
    }

    public function test_link_uses_app_url_and_not_the_request_host(): void
    {
        config(['app.url' => 'https://app.example.test']);
        User::factory()->create(['email' => 'owner@example.com']);
        Mail::fake();

        $this->post('http://evil.example/forgot-password', ['email' => 'owner@example.com']);

        Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $mail): bool {
            $mail->assertSeeInText('expires in 60 minutes');

            return $mail->hasTo('owner@example.com')
                && str_starts_with($mail->resetUrl, 'https://app.example.test/reset-password/');
        });
    }

    public function test_token_is_stored_hashed_and_the_job_payload_is_encrypted(): void
    {
        User::factory()->create(['email' => 'owner@example.com']);
        $token = $this->tokenFrom($this->requestLinkFor('owner@example.com'));

        $stored = DB::table('password_reset_tokens')->where('email', 'owner@example.com')->value('token');
        $this->assertNotSame($token, $stored);
        $this->assertTrue(Hash::check($token, $stored));

        $this->assertInstanceOf(ShouldBeEncrypted::class, new SendPasswordResetLink('owner@example.com'));
    }

    public function test_failed_email_can_be_retried_immediately(): void
    {
        User::factory()->create(['email' => 'owner@example.com']);

        $realMailer = Mail::getFacadeRoot();
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('smtp down'));

        try {
            app(PasswordResetService::class)->sendLink('owner@example.com');
            $this->fail('The job must fail so the queue retries it.');
        } catch (RuntimeException $e) {
            $this->assertSame('smtp down', $e->getMessage());
        }

        $this->assertDatabaseCount('password_reset_tokens', 0);

        Mail::swap($realMailer);
        $this->requestLinkFor('owner@example.com');
        $this->assertDatabaseCount('password_reset_tokens', 1);
    }

    public function test_requests_are_limited_per_ip(): void
    {
        Queue::fake();

        for ($i = 0; $i < 5; $i++) {
            $this->post(route('password.email'), ['email' => "user{$i}@example.com"])->assertRedirect();
        }

        $this->post(route('password.email'), ['email' => 'user5@example.com'])->assertStatus(429);
    }

    public function test_requests_are_limited_per_email_across_ips(): void
    {
        Queue::fake();

        for ($i = 1; $i <= 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => "203.0.113.{$i}"])
                ->post(route('password.email'), ['email' => 'target@example.com'])
                ->assertRedirect();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.6'])
            ->post(route('password.email'), ['email' => 'TARGET@example.com'])
            ->assertStatus(429);

        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.6'])
            ->post(route('password.email'), ['email' => 'other@example.com'])
            ->assertRedirect();
    }

    public function test_reset_submissions_are_limited_per_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->submitReset('owner@example.com', 'guess-'.$i)->assertSessionHasErrors('email');
        }

        $this->submitReset('owner@example.com', 'guess-5')->assertStatus(429);
    }

    public function test_password_rules_are_enforced(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $token = $this->tokenFrom($this->requestLinkFor('owner@example.com'));

        $this->submitReset('owner@example.com', $token, 'short')->assertSessionHasErrors('password');

        $this->post(route('password.update'), [
            'token' => $token,
            'email' => 'owner@example.com',
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => 'different-password',
        ])->assertSessionHasErrors('password');

        $this->assertTrue(Hash::check('password', $user->fresh()->password));
    }

    public function test_audit_events_contain_no_email_or_token(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.com']);
        $token = $this->tokenFrom($this->requestLinkFor('owner@example.com'));
        $this->submitReset('owner@example.com', $token)->assertSessionHasNoErrors();

        $events = SecurityAuditEvent::query()->where('event_type', 'like', 'auth.password_reset%')->get();

        $this->assertEqualsCanonicalizing([
            'auth.password_reset_requested',
            'auth.password_reset_link_sent',
            'auth.password_reset_completed',
        ], $events->pluck('event_type')->all());
        $this->assertSame(
            $user->id,
            $events->firstWhere('event_type', 'auth.password_reset_completed')->user_id,
        );
        $this->assertStringNotContainsString('owner@example.com', $events->toJson());
        $this->assertStringNotContainsString($token, $events->toJson());
    }

    /**
     * Submits the public form and returns the emailed link.
     */
    private function requestLinkFor(string $email): string
    {
        Mail::fake();

        $this->post(route('password.email'), ['email' => $email])->assertSessionHasNoErrors();

        $url = null;
        Mail::assertSent(PasswordResetMail::class, function (PasswordResetMail $mail) use (&$url): bool {
            $url = $mail->resetUrl;

            return true;
        });

        return (string) $url;
    }

    private function tokenFrom(string $url): string
    {
        return basename((string) parse_url($url, PHP_URL_PATH));
    }

    private function submitReset(string $email, string $token, string $password = self::NEW_PASSWORD)
    {
        return $this->post(route('password.update'), [
            'token' => $token,
            'email' => $email,
            'password' => $password,
            'password_confirmation' => $password,
        ]);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    private function tenant(string $name, string $email): array
    {
        $user = User::factory()->create(['email' => $email]);
        $business = app(BusinessService::class)->create(['name' => $name]);
        app(BusinessService::class)->addMembership($business, $user, 'member');

        return [$user, $business];
    }
}

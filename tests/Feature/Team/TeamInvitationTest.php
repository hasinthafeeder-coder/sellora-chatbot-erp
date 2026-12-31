<?php

namespace Tests\Feature\Team;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Security\Models\SecurityAuditEvent;
use App\Domain\Users\Enums\BusinessRole;
use App\Domain\Users\Jobs\SendTeamInvitation;
use App\Domain\Users\Mail\TeamInvitationMail;
use App\Domain\Users\Models\BusinessInvitation;
use App\Domain\Users\Models\BusinessMembership;
use App\Domain\Users\Services\TeamInvitationService;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use InvalidArgumentException;
use RuntimeException;
use Tests\TestCase;

class TeamInvitationTest extends TestCase
{
    use CreatesTeams;
    use RefreshDatabase;

    private const EMAIL = 'nimal@example.com';

    private Business $business;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        $this->business = $this->makeBusiness();
        $this->owner = $this->addMember($this->business, 'owner');
    }

    public function test_an_invited_person_joins_with_the_invited_role(): void
    {
        $this->actingIn($this->business, $this->owner)
            ->post(route('team.invitations.store'), ['email' => ' Nimal@Example.com ', 'role' => 'manager'])
            ->assertRedirect(route('team.index'))
            ->assertSessionHasNoErrors();

        Mail::assertSent(TeamInvitationMail::class, fn (TeamInvitationMail $mail): bool => $mail->hasTo(self::EMAIL));
        $url = $this->lastUrl();
        $user = User::factory()->create(['email' => self::EMAIL]);

        // Opening the link changes nothing: mail scanners open links too.
        $this->actingAs($user)->get($url)->assertOk()->assertSee('Accept invitation')->assertSee($this->business->name);
        $this->assertDatabaseMissing('business_memberships', ['user_id' => $user->id]);

        $this->actingAs($user)->post($url)
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas(BusinessContext::SESSION_KEY, $this->business->id);

        $membership = $this->membershipOf($user, $this->business);
        $this->assertSame('manager', $membership->role);
        $this->assertTrue((bool) $membership->is_active);
        $this->assertSame(1, SecurityAuditEvent::query()->where('event_type', 'team.invitation_created')->count());
        $this->assertSame(1, SecurityAuditEvent::query()->where('event_type', 'team.invitation_accepted')->count());
    }

    public function test_the_token_is_stored_only_as_a_hash_and_never_queued(): void
    {
        $token = $this->tokenFrom($this->invite());
        $invitation = BusinessInvitation::query()->sole();

        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
        $this->assertArrayNotHasKey('token_hash', $invitation->toArray());
        $this->assertStringNotContainsString($token, serialize(new SendTeamInvitation($invitation->id)));
        $this->assertStringNotContainsString($token, SecurityAuditEvent::query()->get()->toJson());

        Queue::fake();
        app(TeamInvitationService::class)->invite($this->business, $this->owner, 'other@example.com', BusinessRole::Agent);
        Queue::assertPushed(SendTeamInvitation::class, 1);
        $this->assertNull(BusinessInvitation::query()->where('email', 'other@example.com')->sole()->token_hash);
    }

    public function test_only_the_invited_email_can_accept(): void
    {
        $url = $this->invite();
        $other = User::factory()->create(['email' => 'someone-else@example.com']);

        $this->actingAs($other)->get($url)
            ->assertOk()
            ->assertSee('Signed in with a different email')
            ->assertDontSee('Accept invitation');
        $this->actingAs($other)->post($url)->assertRedirect($url);

        $this->assertDatabaseMissing('business_memberships', ['user_id' => $other->id]);
        $this->assertNull(BusinessInvitation::query()->sole()->accepted_at);
    }

    public function test_a_link_works_once(): void
    {
        $url = $this->invite();
        $user = User::factory()->create(['email' => self::EMAIL]);
        $this->actingAs($user)->post($url)->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()->assertSee('You joined '.$this->business->name);
        $this->membershipOf($user, $this->business)->update(['is_active' => false]);

        // The used link must not let a removed member back in.
        $this->assertLinkIsUnusable($url, $user);
        $this->assertFalse((bool) $this->membershipOf($user, $this->business)->is_active);
    }

    public function test_expired_and_unknown_links_are_unusable(): void
    {
        $url = $this->invite();
        $user = User::factory()->create(['email' => self::EMAIL]);
        $this->assertLinkIsUnusable(route('team-invitations.show', ['token' => str_repeat('a', 64)]), $user);

        $this->travel(TeamInvitationService::EXPIRES_IN_DAYS)->days();
        $this->travel(1)->minutes();

        $this->assertLinkIsUnusable($url, $user);
        $this->assertDatabaseMissing('business_memberships', ['user_id' => $user->id]);
    }

    public function test_a_cancelled_link_is_unusable(): void
    {
        $url = $this->invite();
        $user = User::factory()->create(['email' => self::EMAIL]);

        $this->actingIn($this->business, $this->owner)
            ->post(route('team.invitations.revoke', BusinessInvitation::query()->sole()->id))
            ->assertRedirect(route('team.index'));

        $this->assertLinkIsUnusable($url, $user);
        $this->assertDatabaseMissing('business_memberships', ['user_id' => $user->id]);
    }

    public function test_inviting_again_replaces_the_link_and_the_role(): void
    {
        $firstUrl = $this->invite(BusinessRole::Manager);
        $secondUrl = $this->invite(BusinessRole::Agent);
        $user = User::factory()->create(['email' => self::EMAIL]);

        $this->assertNotSame($firstUrl, $secondUrl);
        $this->assertSame(1, BusinessInvitation::query()->count());
        $this->assertLinkIsUnusable($firstUrl, $user);

        $this->actingAs($user)->post($secondUrl)->assertRedirect(route('dashboard'));
        $this->assertSame('agent', $this->membershipOf($user, $this->business)->role);
    }

    public function test_a_link_to_a_deactivated_business_is_unusable(): void
    {
        $url = $this->invite();
        $user = User::factory()->create(['email' => self::EMAIL]);
        app(BusinessService::class)->deactivate($this->business);

        $this->assertLinkIsUnusable($url, $user);
        $this->assertDatabaseMissing('business_memberships', ['user_id' => $user->id]);
    }

    public function test_the_owner_role_and_unknown_roles_cannot_be_offered(): void
    {
        foreach (['owner', 'member', 'superuser'] as $role) {
            $this->actingIn($this->business, $this->owner)
                ->post(route('team.invitations.store'), ['email' => self::EMAIL, 'role' => $role])
                ->assertSessionHasErrors('role');
        }

        $this->assertSame(0, BusinessInvitation::query()->count());
        Mail::assertNothingSent();

        $this->expectException(InvalidArgumentException::class);
        app(TeamInvitationService::class)->invite($this->business, $this->owner, self::EMAIL, BusinessRole::Owner);
    }

    public function test_active_members_are_not_invited_again(): void
    {
        $this->addMember($this->business, 'agent', User::factory()->create(['email' => self::EMAIL]));

        $this->actingIn($this->business, $this->owner)
            ->post(route('team.invitations.store'), ['email' => 'NIMAL@example.com', 'role' => 'manager'])
            ->assertSessionHasErrors('email');

        Mail::assertNothingSent();
    }

    public function test_accepting_never_changes_the_role_of_an_active_member(): void
    {
        $url = $this->invite(BusinessRole::Manager);
        $user = $this->addMember($this->business, 'agent', User::factory()->create(['email' => self::EMAIL]));

        $this->actingAs($user)->post($url)->assertRedirect(route('dashboard'));

        $this->assertSame('agent', $this->membershipOf($user, $this->business)->role);
    }

    public function test_a_removed_member_can_be_invited_back_with_a_new_role(): void
    {
        $user = $this->addMember($this->business, 'manager', User::factory()->create(['email' => self::EMAIL]));
        $membership = $this->membershipOf($user, $this->business);
        $membership->update(['is_active' => false]);

        $this->actingAs($user)->post($this->invite(BusinessRole::Agent))->assertRedirect(route('dashboard'));

        $membership->refresh();
        $this->assertTrue((bool) $membership->is_active);
        $this->assertSame('agent', $membership->role);
        $this->assertSame(1, BusinessMembership::query()->where('user_id', $user->id)->count());
    }

    public function test_managers_and_agents_cannot_invite_or_cancel(): void
    {
        $this->invite();
        $invitation = BusinessInvitation::query()->sole();

        foreach (['manager', 'agent'] as $role) {
            $user = $this->addMember($this->business, $role);

            $this->actingIn($this->business, $user)
                ->post(route('team.invitations.store'), ['email' => 'friend@example.com', 'role' => 'agent'])
                ->assertForbidden();
            $this->actingIn($this->business, $user)
                ->post(route('team.invitations.revoke', $invitation->id))
                ->assertForbidden();
        }

        $this->assertSame(1, BusinessInvitation::query()->open()->count());
    }

    public function test_an_owner_cannot_see_or_cancel_invitations_of_another_business(): void
    {
        $this->invite();
        $invitation = BusinessInvitation::query()->sole();
        $businessB = $this->makeBusiness('shop-b');
        $ownerB = $this->addMember($businessB, 'owner');

        $this->actingIn($businessB, $ownerB)->get(route('team.index'))->assertOk()->assertDontSee(self::EMAIL);
        $this->actingIn($businessB, $ownerB)
            ->post(route('team.invitations.revoke', $invitation->id))
            ->assertNotFound();
        // A business id sent by the client does not choose where people are invited.
        $this->actingIn($businessB, $ownerB)
            ->post(route('team.invitations.store'), [
                'email' => 'x@example.com', 'role' => 'agent', 'business_id' => $this->business->id,
            ])
            ->assertForbidden();

        $this->assertNull($invitation->fresh()->revoked_at);
        $this->assertSame(1, BusinessInvitation::query()->count());
    }

    public function test_an_invitation_gives_access_only_to_the_inviting_business(): void
    {
        $businessB = $this->makeBusiness('shop-b');
        $this->addMember($businessB, 'owner');
        $user = User::factory()->create(['email' => self::EMAIL]);
        $url = $this->invite(BusinessRole::Manager);

        $this->actingAs($user)->post($url, ['business_id' => $businessB->id])->assertRedirect(route('dashboard'));

        $this->assertSame([$this->business->id], BusinessMembership::query()->where('user_id', $user->id)->pluck('business_id')->all());
    }

    public function test_a_failed_email_leaves_no_usable_link(): void
    {
        Queue::fake();
        $invitation = app(TeamInvitationService::class)->invite($this->business, $this->owner, self::EMAIL, BusinessRole::Agent);
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('Mail server is down'));

        try {
            app(TeamInvitationService::class)->sendLink($invitation->id);
            $this->fail('The job must fail so that the queue retries it.');
        } catch (RuntimeException $exception) {
            $this->assertSame('Mail server is down', $exception->getMessage());
        }

        $this->assertNull($invitation->fresh()->token_hash);
        $this->actingIn($this->business, $this->owner)->get(route('team.index'))->assertSee('Email not sent yet');
    }

    public function test_a_queued_email_is_skipped_after_the_invitation_is_cancelled(): void
    {
        Queue::fake();
        $service = app(TeamInvitationService::class);
        $invitation = $service->invite($this->business, $this->owner, self::EMAIL, BusinessRole::Agent);
        $service->revoke($this->business, $invitation->id, $this->owner);

        $service->sendLink($invitation->id);

        Mail::assertNothingSent();
        $this->assertNull($invitation->fresh()->token_hash);
    }

    public function test_a_guest_can_register_and_then_accept(): void
    {
        $url = $this->invite();

        $this->get($url)->assertOk()->assertSee('Create an account')->assertHeader('Referrer-Policy', 'same-origin');
        $this->post($url)->assertRedirect(route('sign-in'));
        $this->get(route('register'))->assertOk()->assertSee(self::EMAIL);

        $this->post(route('register.store'), [
            'name' => 'Nimal',
            'email' => self::EMAIL,
            'password' => 'Str0ng-Passw0rd!',
            'password_confirmation' => 'Str0ng-Passw0rd!',
        ])->assertSessionHasNoErrors()->assertRedirect($url);

        $this->get($url)->assertOk()->assertSee('Accept invitation');
        $this->post($url)->assertRedirect(route('dashboard'));

        $this->assertSame('agent', $this->membershipOf(User::query()->where('email', self::EMAIL)->sole(), $this->business)->role);
    }

    public function test_a_guest_with_an_account_returns_to_the_invitation_after_sign_in(): void
    {
        User::factory()->create(['email' => self::EMAIL, 'password' => 'Str0ng-Passw0rd!']);
        $url = $this->invite();

        $this->get($url)->assertOk();
        $this->post(route('sign-in.store'), ['email' => self::EMAIL, 'password' => 'Str0ng-Passw0rd!'])
            ->assertRedirect($url);
    }

    public function test_sending_invitations_is_rate_limited_per_email(): void
    {
        for ($attempt = 1; $attempt <= 5; $attempt++) {
            $this->actingIn($this->business, $this->owner)
                ->post(route('team.invitations.store'), ['email' => self::EMAIL, 'role' => 'agent'])
                ->assertRedirect(route('team.index'));
        }

        $this->actingIn($this->business, $this->owner)
            ->post(route('team.invitations.store'), ['email' => strtoupper(self::EMAIL), 'role' => 'agent'])
            ->assertTooManyRequests();
    }

    public function test_the_email_names_the_business_and_role(): void
    {
        $url = $this->invite(BusinessRole::Manager);

        $mail = Mail::sent(TeamInvitationMail::class)->last();
        $mail->assertSeeInText($url);
        $mail->assertSeeInText($this->business->name);
        $mail->assertSeeInText('Manager');
    }

    private function invite(BusinessRole $role = BusinessRole::Agent): string
    {
        app(TeamInvitationService::class)->invite($this->business, $this->owner, self::EMAIL, $role);

        return $this->lastUrl();
    }

    private function lastUrl(): string
    {
        return Mail::sent(TeamInvitationMail::class)->last()->invitationUrl;
    }

    private function tokenFrom(string $url): string
    {
        return basename((string) parse_url($url, PHP_URL_PATH));
    }

    private function assertLinkIsUnusable(string $url, User $user): void
    {
        $this->actingAs($user)->get($url)
            ->assertNotFound()
            ->assertSee('This invitation is not valid')
            ->assertDontSee($this->business->name);
        $this->actingAs($user)->post($url)->assertRedirect($url);
    }
}

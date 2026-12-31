<?php

namespace App\Domain\Users\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Security\Services\SecurityAuditLogger;
use App\Domain\Users\Enums\BusinessRole;
use App\Domain\Users\Jobs\SendTeamInvitation;
use App\Domain\Users\Mail\TeamInvitationMail;
use App\Domain\Users\Models\BusinessInvitation;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Team invitations: single-use emailed links bound to one business, email and role.
 *
 * Callers authorize first (team.manage). Accepting needs both the link and an
 * account with the invited email address.
 */
class TeamInvitationService
{
    public const EXPIRES_IN_DAYS = 7;

    public function __construct(
        private readonly BusinessService $businesses,
        private readonly SecurityAuditLogger $securityAudit,
    ) {}

    /**
     * Inviting an email that already has an open invitation replaces it: the role and
     * expiry are updated and a new link is sent, which ends the old one.
     */
    public function invite(Business $business, User $inviter, string $email, BusinessRole $role): BusinessInvitation
    {
        $this->assertAssignable($role);
        $email = $this->normalizeEmail($email);

        $invitation = DB::transaction(function () use ($business, $inviter, $email, $role): BusinessInvitation {
            $this->businesses->lockForUpdate($business);

            $alreadyMember = BusinessMembership::query()
                ->where('business_id', $business->id)
                ->where('is_active', true)
                ->whereHas('user', fn ($query) => $query->whereRaw('lower(email) = ?', [$email]))
                ->exists();

            if ($alreadyMember) {
                throw new InvalidArgumentException('This person is already in your team.');
            }

            $invitation = BusinessInvitation::query()
                ->open()
                ->where('business_id', $business->id)
                ->where('email', $email)
                ->first() ?? new BusinessInvitation([
                    'business_id' => $business->id,
                    'email' => $email,
                ]);

            $invitation->fill([
                'role' => $role,
                'token_hash' => null,
                'invited_by_user_id' => $inviter->id,
                'expires_at' => now()->addDays(self::EXPIRES_IN_DAYS),
            ])->save();

            return $invitation;
        });

        SendTeamInvitation::dispatch((int) $invitation->id)->afterCommit();

        $this->securityAudit->record('team.invitation_created', $inviter, $business, [
            'invitation_id' => $invitation->id,
            'role' => $role->value,
        ]);

        return $invitation;
    }

    /**
     * Runs on the queue. Skips invitations that were revoked, used or expired since.
     */
    public function sendLink(int $invitationId): void
    {
        $invitation = BusinessInvitation::query()->open()->with('business')->find($invitationId);

        if ($invitation === null || $invitation->isExpired() || ! $invitation->business?->is_active) {
            return;
        }

        $token = Str::random(64);
        $invitation->update(['token_hash' => $this->hash($token)]);

        try {
            Mail::to($invitation->email)->send(new TeamInvitationMail(
                invitationUrl: $this->invitationUrl($token),
                businessName: Str::squish($invitation->business->name),
                roleLabel: $invitation->role->label(),
                expiresInDays: self::EXPIRES_IN_DAYS,
            ));
        } catch (Throwable $e) {
            // Keeps the team page honest: a null hash is shown as "not sent yet".
            $invitation->update(['token_hash' => null]);

            throw $e;
        }
    }

    /**
     * The invitation behind a link, or null for any unusable link. The reason is
     * deliberately not exposed.
     */
    public function findUsable(#[\SensitiveParameter] string $token): ?BusinessInvitation
    {
        $invitation = BusinessInvitation::query()
            ->open()
            ->where('token_hash', $this->hash($token))
            ->with('business')
            ->first();

        return $invitation !== null && ! $invitation->isExpired() && $invitation->business?->is_active
            ? $invitation
            : null;
    }

    public function isFor(BusinessInvitation $invitation, User $user): bool
    {
        return $this->normalizeEmail($user->email) === $invitation->email;
    }

    /**
     * @return Business|null null when the link is unusable or belongs to another email
     */
    public function accept(#[\SensitiveParameter] string $token, User $user): ?Business
    {
        $invitation = $this->findUsable($token);

        if ($invitation === null || ! $this->isFor($invitation, $user)) {
            return null;
        }

        $accepted = DB::transaction(function () use ($invitation, $token, $user): ?BusinessInvitation {
            // Same lock order as invite(), revoke() and TeamMemberService.
            $this->businesses->lockForUpdate($invitation->business);
            $current = $this->findUsable($token);

            if ($current === null) {
                return null;
            }

            $membership = BusinessMembership::query()
                ->where('business_id', $current->business_id)
                ->where('user_id', $user->id)
                ->first();

            if ($membership === null) {
                $this->businesses->addMembership($current->business, $user, $current->role->value);
            } elseif (! $membership->is_active) {
                $membership->update(['role' => $current->role->value, 'is_active' => true]);
            }

            $current->update(['accepted_at' => now(), 'accepted_by_user_id' => $user->id]);

            return $current;
        });

        if ($accepted === null) {
            return null;
        }

        $this->securityAudit->record('team.invitation_accepted', $user, $accepted->business, [
            'invitation_id' => $accepted->id,
            'role' => $accepted->role->value,
        ]);

        return $accepted->business;
    }

    public function revoke(Business $business, int $invitationId, User $actor): void
    {
        DB::transaction(function () use ($business, $invitationId): void {
            $this->businesses->lockForUpdate($business);

            BusinessInvitation::query()
                ->open()
                ->where('business_id', $business->id)
                ->findOrFail($invitationId)
                ->update(['revoked_at' => now()]);
        });

        $this->securityAudit->record('team.invitation_revoked', $actor, $business, [
            'invitation_id' => $invitationId,
        ]);
    }

    /**
     * @return Collection<int, BusinessInvitation>
     */
    public function openForBusiness(Business $business): Collection
    {
        return BusinessInvitation::query()
            ->open()
            ->where('business_id', $business->id)
            ->orderByDesc('id')
            ->get();
    }

    private function assertAssignable(BusinessRole $role): void
    {
        if (! in_array($role, BusinessRole::assignable(), true)) {
            throw new InvalidArgumentException('Choose the manager or agent role.');
        }
    }

    private function normalizeEmail(string $email): string
    {
        return Str::lower(trim($email));
    }

    private function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * Built from APP_URL, never from a request's Host header.
     */
    private function invitationUrl(#[\SensitiveParameter] string $token): string
    {
        return rtrim((string) config('app.url'), '/')
            .route('team-invitations.show', ['token' => $token], absolute: false);
    }
}

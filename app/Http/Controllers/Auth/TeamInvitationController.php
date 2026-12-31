<?php

namespace App\Http\Controllers\Auth;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Users\Services\TeamInvitationService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Landing page of an emailed team invitation. Opening the link changes nothing;
 * joining needs a signed-in account with the invited email and a POST.
 */
class TeamInvitationController extends Controller
{
    /** Set for guests so that registration returns to the invitation. */
    public const SESSION_KEY = 'team_invitation';

    public function __construct(
        private readonly TeamInvitationService $invitations,
        private readonly BusinessContext $businessContext,
    ) {}

    public function show(Request $request, string $token): Response
    {
        $invitation = $this->invitations->findUsable($token);
        /** @var User|null $user */
        $user = $request->user();

        if ($invitation !== null && $user === null) {
            $url = route('team-invitations.show', ['token' => $token]);
            redirect()->setIntendedUrl($url);
            $request->session()->put(self::SESSION_KEY, ['url' => $url, 'email' => $invitation->email]);
        }

        return response()
            ->view('pages.team-invitation', [
                'invitation' => $invitation,
                'token' => $token,
                'user' => $user,
                'canAccept' => $invitation !== null
                    && $user !== null
                    && $this->invitations->isFor($invitation, $user),
            ], $invitation === null ? 404 : 200)
            // The URL contains the token: keep it out of caches and external referrers.
            ->withHeaders([
                'Cache-Control' => 'no-store, private',
                'Referrer-Policy' => 'same-origin',
            ]);
    }

    public function accept(Request $request, string $token): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $business = $this->invitations->accept($token, $user);

        if ($business === null) {
            // The page explains whether the link or the signed-in account is the problem.
            return redirect()->route('team-invitations.show', ['token' => $token]);
        }

        $request->session()->forget(self::SESSION_KEY);
        $this->businessContext->activate($user, $business->id, $request);

        return redirect()->route('dashboard')->with('success', 'You joined '.$business->name.'.');
    }
}

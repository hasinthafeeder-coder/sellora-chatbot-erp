<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Users\Enums\BusinessPermission;
use App\Domain\Users\Enums\BusinessRole;
use App\Domain\Users\Services\TeamInvitationService;
use App\Domain\Users\Services\TeamMemberService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\InviteTeamMemberRequest;
use App\Http\Requests\Workspace\UpdateTeamMemberRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Team page of the active business. Members and invitations are always looked up
 * inside that business, so ids from another business return 404.
 */
class TeamController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly TeamMemberService $members,
        private readonly TeamInvitationService $invitations,
    ) {}

    public function index(): View
    {
        $this->authorize(BusinessPermission::TeamManage->value);

        $business = $this->businessContext->business();

        return view('team.index', [
            'members' => $this->members->activeForBusiness($business),
            'invitations' => $this->invitations->openForBusiness($business),
            'roles' => BusinessRole::cases(),
            'roleOptions' => array_map(
                fn (BusinessRole $role): array => ['value' => $role->value, 'label' => $role->label()],
                BusinessRole::assignable(),
            ),
        ]);
    }

    public function invite(InviteTeamMemberRequest $request): RedirectResponse
    {
        try {
            $this->invitations->invite(
                $this->businessContext->business(),
                $request->user(),
                $request->validated('email'),
                BusinessRole::from($request->validated('role')),
            );
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->withErrors(['email' => $exception->getMessage()]);
        }

        return redirect()->route('team.index')
            ->with('success', 'Invitation created. The email is on its way.');
    }

    public function revokeInvitation(Request $request, int $invitation): RedirectResponse
    {
        $this->authorize(BusinessPermission::TeamManage->value);

        $this->invitations->revoke($this->businessContext->business(), $invitation, $request->user());

        return redirect()->route('team.index')->with('success', 'Invitation cancelled.');
    }

    public function updateMember(UpdateTeamMemberRequest $request, int $membership): RedirectResponse
    {
        try {
            $this->members->changeRole(
                $this->businessContext->business(),
                $membership,
                BusinessRole::from($request->validated('role')),
                $request->user(),
            );
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['team' => $exception->getMessage()]);
        }

        return redirect()->route('team.index')->with('success', 'Role updated.');
    }

    public function removeMember(Request $request, int $membership): RedirectResponse
    {
        $this->authorize(BusinessPermission::TeamManage->value);

        try {
            $this->members->remove($this->businessContext->business(), $membership, $request->user());
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['team' => $exception->getMessage()]);
        }

        return redirect()->route('team.index')->with('success', 'Member removed.');
    }
}

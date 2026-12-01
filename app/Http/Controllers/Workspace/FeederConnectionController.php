<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Integrations\Feeder\Services\FeederConnectionService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Integrations\ConnectFeederRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Tenant Feeder company connection (Phase 2B surface only).
 *
 * Does not sync catalog, mutate stock, or invent package entitlement.
 */
class FeederConnectionController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly FeederConnectionService $connections,
    ) {}

    public function show(): View
    {
        $this->authorize('viewAny', FeederConnection::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $status = $this->connections->status($business, refreshRemote: true);
        $active = $this->connections->findActiveForBusiness($business);

        return view('integrations.feeder', [
            'business' => $business,
            'status' => $status,
            'activeConnection' => $active,
            'expectedExternalTenantId' => FeederConnectionService::externalTenantIdFor($business),
        ]);
    }

    public function connect(ConnectFeederRequest $request): RedirectResponse
    {
        $this->authorize('connect', FeederConnection::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        try {
            $this->connections->connect($business, (string) $request->validated('grant_token'));
        } catch (InvalidArgumentException $e) {
            return redirect()
                ->route('integrations.feeder.show')
                ->withErrors(['grant_token' => $e->getMessage()]);
        }

        return redirect()
            ->route('integrations.feeder.show')
            ->with('success', 'Feeder company connected. Eligibility is shown separately and does not activate a package.');
    }

    public function revoke(Request $request): RedirectResponse
    {
        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $active = $this->connections->findActiveForBusiness($business);
        abort_unless($active !== null, 404);

        $this->authorize('revoke', $active);

        $reason = $request->validate([
            'reason' => ['nullable', 'string', 'max:255'],
        ])['reason'] ?? null;

        try {
            $this->connections->revoke($business, $reason);
        } catch (InvalidArgumentException $e) {
            return redirect()
                ->route('integrations.feeder.show')
                ->withErrors(['revoke' => $e->getMessage()]);
        }

        return redirect()
            ->route('integrations.feeder.show')
            ->with('success', 'Feeder connection revoked for this business.');
    }
}

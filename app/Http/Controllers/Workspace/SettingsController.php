<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Workspace\UpdateBusinessSettingsRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use InvalidArgumentException;

/**
 * Workspace business settings (Task 20A).
 *
 * Resolves the business exclusively from server-side BusinessContext.
 * Only the display name is mutable; slug, currency, timezone, and is_active are read-only.
 */
class SettingsController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly BusinessService $businesses,
    ) {}

    public function edit(): View
    {
        $business = $this->businessContext->business();

        abort_unless($business !== null, 403);

        $this->authorize('update', $business);

        return view('settings.edit', [
            'business' => $business,
        ]);
    }

    public function update(UpdateBusinessSettingsRequest $request): RedirectResponse
    {
        $business = $this->businessContext->business();

        abort_unless($business !== null, 403);

        try {
            $this->businesses->updateName($business, $request->validated('name'));
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['name' => $exception->getMessage()]);
        }

        return redirect()
            ->route('settings')
            ->with('success', 'Business name updated.');
    }
}

<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\UpdateBusinessModulesRequest;
use Illuminate\Http\RedirectResponse;

/**
 * Platform-admin module access for one tenant business. Disabling a module never
 * deletes tenant data or disconnects external accounts.
 */
class BusinessModuleAccessController extends Controller
{
    public function __construct(
        private readonly ModuleEntitlementService $entitlements,
    ) {}

    public function update(UpdateBusinessModulesRequest $request, Business $business): RedirectResponse
    {
        $changes = $this->entitlements->update($business, $request->desiredModules(), $request->user());

        return redirect()
            ->route('admin.businesses.show', $business)
            ->with('success', $changes === []
                ? 'No module access changes.'
                : 'Module access updated ('.count($changes).' '.str('change')->plural(count($changes)).').');
    }
}

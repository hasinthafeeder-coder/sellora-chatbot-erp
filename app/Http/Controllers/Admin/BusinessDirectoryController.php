<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * System Admin tenant business directory and account status actions.
 *
 * Authorization: web session auth + platform.admin middleware (route group).
 * Does not resolve BusinessContext and must not expose tenant operational data.
 */
class BusinessDirectoryController extends Controller
{
    public function __construct(
        private readonly BusinessService $businesses,
    ) {}

    public function index(Request $request): View
    {
        $search = $request->string('q')->toString();

        return view('admin.businesses.index', [
            'businesses' => $this->businesses->paginateForAdminDirectory(
                $search !== '' ? $search : null,
            ),
            'search' => $search,
        ]);
    }

    public function activate(Business $business): RedirectResponse
    {
        $this->businesses->activate($business);

        return redirect()
            ->route('admin.businesses.index')
            ->with('success', 'Business account activated.');
    }

    public function deactivate(Business $business): RedirectResponse
    {
        $this->businesses->deactivate($business);

        return redirect()
            ->route('admin.businesses.index')
            ->with('success', 'Business account deactivated.');
    }
}

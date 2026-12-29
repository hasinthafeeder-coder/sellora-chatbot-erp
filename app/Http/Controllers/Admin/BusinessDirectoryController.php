<?php

namespace App\Http\Controllers\Admin;

use App\Domain\Attribution\Models\MetaMarketingConnection;
use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Integrations\Feeder\Enums\FeederConnectionStatus;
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
        private readonly ModuleEntitlementService $entitlements,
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

    /**
     * Account status and module access only — connection presence is shown as
     * counts, never credentials or tenant records.
     */
    public function show(Business $business): View
    {
        $effective = $this->entitlements->forBusiness($business);

        return view('admin.businesses.show', [
            'business' => $business,
            'modules' => collect(BusinessModule::cases())->map(fn (BusinessModule $module): array => [
                'module' => $module,
                'enabled' => $effective[$module->value],
            ])->all(),
            'overrides' => $business->moduleEntitlements()->get()->keyBy(fn ($row) => $row->module->value),
            'connections' => [
                'messaging' => $business->platformConnections()
                    ->where('status', PlatformConnectionStatus::Connected->value)
                    ->count(),
                'meta_ads' => MetaMarketingConnection::query()
                    ->where('business_id', $business->getKey())
                    ->where('status', 'connected')
                    ->count(),
                'feeder' => $business->feederConnections()
                    ->where('status', FeederConnectionStatus::Connected->value)
                    ->whereNull('revoked_at')
                    ->count(),
            ],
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

<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Attribution\Jobs\SyncMetaAdsSpend;
use App\Domain\Attribution\Services\MetaAdsSpendSyncService;
use App\Domain\Attribution\Services\MetaConversionsSettingsService;
use App\Domain\Attribution\Services\MetaMarketingConnectionService;
use App\Domain\Attribution\Services\RoasReportingService;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Users\Enums\BusinessPermission;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class MetaMarketingController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly MetaMarketingConnectionService $connections,
        private readonly MetaAdsSpendSyncService $sync,
        private readonly RoasReportingService $roas,
        private readonly MetaConversionsSettingsService $conversions,
    ) {}

    public function show(Request $request): View
    {
        $this->authorize(BusinessPermission::IntegrationsView->value);

        $business = $this->businessContext->business();
        $filters = [
            'from' => $request->string('from')->toString() ?: null,
            'to' => $request->string('to')->toString() ?: null,
        ];

        return view('integrations.meta-ads.show', [
            'connection' => $this->connections->forBusiness($business),
            'conversions' => $this->conversions->diagnostics($business),
            'roasReport' => $this->roas->report($business, $filters),
            'filters' => $filters,
            'currency' => $business->currency ?: 'LKR',
        ]);
    }

    public function connect(Request $request): RedirectResponse
    {
        $this->authorize(BusinessPermission::IntegrationsManage->value);

        $validated = $request->validate([
            'access_token' => ['required', 'string', 'max:2000'],
            'ad_account_id' => ['required', 'string', 'max:64'],
            'ad_account_name' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $this->connections->connect($this->businessContext->business(), $validated);
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->withErrors(['ad_account_id' => $exception->getMessage()]);
        }

        return redirect()
            ->route('integrations.meta-ads.show')
            ->with('success', 'Meta Marketing connected. Run sync to import spend — ROAS stays unavailable until spend exists.');
    }

    public function disconnect(): RedirectResponse
    {
        $this->authorize(BusinessPermission::IntegrationsManage->value);

        try {
            $this->connections->disconnect($this->businessContext->business());
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['provider' => $exception->getMessage()]);
        }

        return redirect()
            ->route('integrations.meta-ads.show')
            ->with('success', 'Meta Marketing disconnected. Tokens cleared.');
    }

    public function sync(): RedirectResponse
    {
        $this->authorize(BusinessPermission::IntegrationsManage->value);

        $business = $this->businessContext->business();
        $result = $this->sync->syncBusiness($business);

        if ($result['error'] !== null) {
            return redirect()
                ->route('integrations.meta-ads.show')
                ->withErrors(['provider' => $result['error']]);
        }

        SyncMetaAdsSpend::dispatch($business->id);

        return redirect()
            ->route('integrations.meta-ads.show')
            ->with('success', sprintf(
                'Sync finished: %d entities, %d insight days.',
                $result['entities'],
                $result['insight_days'],
            ));
    }
}

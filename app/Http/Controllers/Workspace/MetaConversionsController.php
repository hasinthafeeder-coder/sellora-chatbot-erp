<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Attribution\Services\MetaConversionsSettingsService;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Users\Enums\BusinessPermission;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use InvalidArgumentException;

/**
 * Conversions API settings for the active business only. No route accepts a
 * business, connection or WABA id: all of them are resolved server-side.
 */
class MetaConversionsController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly MetaConversionsSettingsService $settings,
    ) {}

    public function saveDataset(Request $request): RedirectResponse
    {
        $this->authorize(BusinessPermission::IntegrationsManage->value);

        $validated = $request->validate([
            'capi_dataset_id' => ['required', 'string', 'max:30'],
        ]);

        try {
            $this->settings->saveDataset($this->businessContext->business(), $validated['capi_dataset_id']);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['capi_dataset_id' => $e->getMessage()]);
        }

        return redirect()->route('integrations.meta-ads.show')
            ->with('success', 'Dataset saved. Verify it before turning on conversion events.');
    }

    public function verify(): RedirectResponse
    {
        $this->authorize(BusinessPermission::IntegrationsManage->value);

        try {
            $connection = $this->settings->verifyDataset($this->businessContext->business());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['capi' => $e->getMessage()]);
        }

        if ($connection->capi_dataset_verified_at === null) {
            return back()->withErrors(['capi' => $connection->capi_last_error ?: 'Dataset could not be verified.']);
        }

        return redirect()->route('integrations.meta-ads.show')
            ->with('success', 'Dataset verified against your WhatsApp Business Account.');
    }

    public function enable(Request $request): RedirectResponse
    {
        $this->authorize(BusinessPermission::IntegrationsManage->value);

        $request->validate([
            'capi_attestation' => ['accepted'],
        ], [
            'capi_attestation.accepted' => 'Confirm that your privacy notice covers sharing order conversions with Meta.',
        ]);

        try {
            $this->settings->enable($this->businessContext->business(), $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['capi' => $e->getMessage()]);
        }

        return redirect()->route('integrations.meta-ads.show')
            ->with('success', 'Delivered-order conversion events are on for this business.');
    }

    public function disable(Request $request): RedirectResponse
    {
        $this->authorize(BusinessPermission::IntegrationsManage->value);

        try {
            $cancelled = $this->settings->disable($this->businessContext->business(), $request->user());
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['capi' => $e->getMessage()]);
        }

        return redirect()->route('integrations.meta-ads.show')
            ->with('success', "Conversion events turned off. {$cancelled} unsent event(s) cancelled; history is kept.");
    }
}

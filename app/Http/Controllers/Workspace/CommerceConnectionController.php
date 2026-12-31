<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Commerce\Enums\CommerceProvider;
use App\Domain\Commerce\Services\CommerceConnectionService;
use App\Domain\Commerce\Services\CommerceProductSyncService;
use App\Domain\Users\Enums\BusinessPermission;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class CommerceConnectionController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly CommerceConnectionService $connections,
        private readonly CommerceProductSyncService $sync,
    ) {}

    public function index(): View
    {
        $this->authorize(BusinessPermission::IntegrationsView->value);

        $business = $this->businessContext->business();

        return view('integrations.commerce.index', [
            'shopify' => $this->connections->find($business, CommerceProvider::Shopify),
            'woocommerce' => $this->connections->find($business, CommerceProvider::WooCommerce),
        ]);
    }

    public function connect(Request $request): RedirectResponse
    {
        $this->authorize(BusinessPermission::IntegrationsManage->value);

        $validated = $request->validate([
            'provider' => ['required', 'in:shopify,woocommerce'],
            'shop_domain' => ['required', 'string', 'max:255'],
            'access_token' => ['nullable', 'string', 'max:500'],
            'consumer_key' => ['nullable', 'string', 'max:255'],
            'consumer_secret' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $this->connections->connect(
                $this->businessContext->business(),
                CommerceProvider::from($validated['provider']),
                $validated,
            );
        } catch (InvalidArgumentException $exception) {
            return back()->withInput()->withErrors(['shop_domain' => $exception->getMessage()]);
        }

        return redirect()
            ->route('integrations.commerce.index')
            ->with('success', 'Store connected. Product sync requires a successful pull or verified webhook.');
    }

    public function disconnect(Request $request): RedirectResponse
    {
        $this->authorize(BusinessPermission::IntegrationsManage->value);

        $validated = $request->validate([
            'provider' => ['required', 'in:shopify,woocommerce'],
        ]);

        try {
            $this->connections->disconnect(
                $this->businessContext->business(),
                CommerceProvider::from($validated['provider']),
            );
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['provider' => $exception->getMessage()]);
        }

        return redirect()
            ->route('integrations.commerce.index')
            ->with('success', 'Store disconnected. Credentials cleared.');
    }

    public function pull(Request $request): RedirectResponse
    {
        $this->authorize(BusinessPermission::IntegrationsManage->value);

        $validated = $request->validate([
            'provider' => ['required', 'in:shopify,woocommerce'],
        ]);

        $result = $this->sync->pullProducts(
            $this->businessContext->business(),
            CommerceProvider::from($validated['provider']),
        );

        if ($result['error'] !== null) {
            return redirect()
                ->route('integrations.commerce.index')
                ->withErrors(['provider' => $result['error']]);
        }

        return redirect()
            ->route('integrations.commerce.index')
            ->with('success', sprintf(
                'Import finished: %d products imported, %d skipped.',
                $result['imported'],
                $result['skipped'],
            ));
    }
}

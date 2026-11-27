<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Purchases\Exceptions\PurchaseException;
use App\Domain\Purchases\Models\Purchase;
use App\Domain\Purchases\Services\PurchaseService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Purchases\StorePurchaseRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class PurchaseController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly PurchaseService $purchases,
    ) {}

    public function index(): View
    {
        $this->authorize('viewAny', Purchase::class);

        $business = $this->businessContext->business();

        return view('purchases.index', [
            'purchases' => $this->purchases->paginateForBusiness($business),
            'currency' => $business->currency,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Purchase::class);

        $business = $this->businessContext->business();

        return view('purchases.create', [
            'variants' => $this->purchases->purchasableVariantsForBusiness($business),
            'suppliers' => $this->purchases->activeSuppliersForBusiness($business),
            'currency' => $business->currency,
        ]);
    }

    public function store(StorePurchaseRequest $request): RedirectResponse
    {
        $business = $this->businessContext->business();
        $data = $request->validated();

        try {
            $purchase = $this->purchases->createDraft($business, [
                'items' => $data['items'],
                'supplier_id' => $data['supplier_id'] ?? null,
                'notes' => $data['notes'] ?? null,
                'user' => $request->user(),
            ]);
        } catch (PurchaseException $exception) {
            return back()
                ->withInput()
                ->withErrors(['items' => $exception->getMessage()]);
        }

        return redirect()
            ->route('purchases.show', $purchase)
            ->with('success', 'Draft purchase created.');
    }

    public function show(Purchase $purchase): View
    {
        $this->authorize('view', $purchase);

        $business = $this->businessContext->business();
        $this->purchases->assertBelongsToBusiness($business, $purchase);

        $purchase->load(['items', 'supplier', 'createdByUser']);

        return view('purchases.show', [
            'purchase' => $purchase,
            'currency' => $purchase->currency ?: $business->currency,
        ]);
    }

    public function receive(Purchase $purchase): RedirectResponse
    {
        $this->authorize('receive', $purchase);

        $business = $this->businessContext->business();

        try {
            $this->purchases->receive($business, $purchase, request()->user());
        } catch (PurchaseException $exception) {
            return redirect()
                ->route('purchases.show', $purchase)
                ->withErrors(['receive' => $exception->getMessage()]);
        }

        return redirect()
            ->route('purchases.show', $purchase)
            ->with('success', 'Purchase received. Stock updated.');
    }
}

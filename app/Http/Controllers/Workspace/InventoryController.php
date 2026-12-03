<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Inventory\Enums\StockMovementType;
use App\Domain\Inventory\Exceptions\InventoryException;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Inventory\Services\StockMovementService;
use App\Domain\Products\Models\ProductVariant;
use App\Http\Controllers\Controller;
use App\Http\Requests\Inventory\StoreStockMovementRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

class InventoryController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly StockMovementService $stockMovements,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', StockMovement::class);

        $business = $this->businessContext->business();

        return view('inventory.index', [
            'variants' => $this->stockMovements->paginateStockForBusiness(
                $business,
                $request->string('q')->toString() ?: null,
            ),
            'search' => $request->string('q')->toString(),
        ]);
    }

    public function show(ProductVariant $variant): View
    {
        $this->authorizeVariant($variant, 'viewAny');

        $business = $this->businessContext->business();
        $variant->load('product');

        return view('inventory.show', [
            'variant' => $variant,
            'movements' => $this->stockMovements->paginateMovementsForVariant($business, $variant),
            'movementTypes' => StockMovementType::cases(),
        ]);
    }

    public function store(StoreStockMovementRequest $request, ProductVariant $variant): RedirectResponse
    {
        $this->authorizeVariant($variant, 'create');

        $business = $this->businessContext->business();
        $data = $request->validated();
        $type = StockMovementType::from($data['movement_type']);
        $options = [
            'reason' => $data['reason'] ?? null,
            'reference' => $data['reference'] ?? null,
            'idempotency_key' => $data['idempotency_key'] ?? null,
            'user' => $request->user(),
        ];

        try {
            match ($type) {
                StockMovementType::OpeningBalance => $this->stockMovements->openingBalance(
                    $business,
                    $variant,
                    [...$options, 'quantity' => (int) $data['quantity']],
                ),
                StockMovementType::Receipt => $this->stockMovements->receive(
                    $business,
                    $variant,
                    [...$options, 'quantity' => (int) $data['quantity']],
                ),
                StockMovementType::Issue => $this->stockMovements->issue(
                    $business,
                    $variant,
                    [...$options, 'quantity' => (int) $data['quantity']],
                ),
                StockMovementType::Adjustment => $this->stockMovements->adjust(
                    $business,
                    $variant,
                    [
                        ...$options,
                        'quantity_delta' => (int) $data['quantity_delta'],
                        'reason' => (string) $data['reason'],
                    ],
                ),
            };
        } catch (InventoryException $exception) {
            $errorKey = match ($type) {
                StockMovementType::Adjustment => str_contains($exception->getMessage(), 'reason')
                    ? 'reason'
                    : 'quantity_delta',
                default => 'quantity',
            };

            return back()
                ->withInput()
                ->withErrors([$errorKey => $exception->getMessage()]);
        }

        return $this->redirectAfterStore($request, $variant);
    }

    private function redirectAfterStore(Request $request, ProductVariant $variant): RedirectResponse
    {
        if ($request->input('ui_context') === 'modal') {
            return redirect()
                ->route('inventory.index')
                ->with('success', 'Stock movement recorded.');
        }

        return redirect()
            ->route('inventory.show', $variant)
            ->with('success', 'Stock movement recorded.');
    }

    private function authorizeVariant(ProductVariant $variant, string $ability): void
    {
        $this->authorize($ability, StockMovement::class);

        try {
            $this->stockMovements->assertVariantBelongsToBusiness(
                $this->businessContext->business(),
                $variant,
            );
        } catch (InventoryException) {
            abort(Response::HTTP_FORBIDDEN);
        }
    }
}

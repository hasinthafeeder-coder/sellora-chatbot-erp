<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Products\Models\Product;
use App\Domain\Products\Services\CategoryService;
use App\Domain\Products\Services\ProductCatalogService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\StoreProductRequest;
use App\Http\Requests\Catalog\UpdateProductRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class ProductController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly ProductCatalogService $products,
        private readonly CategoryService $categories,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Product::class);

        $business = $this->businessContext->business();

        return view('catalog.products.index', [
            'products' => $this->products->paginateForBusiness(
                $business,
                $request->string('q')->toString() ?: null,
            ),
            'categories' => $this->categories->activeForBusiness($business),
            'search' => $request->string('q')->toString(),
            'currency' => $business->currency,
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Product::class);

        $business = $this->businessContext->business();

        return view('catalog.products.create', [
            'categories' => $this->categories->activeForBusiness($business),
            'currency' => $business->currency,
        ]);
    }

    public function store(StoreProductRequest $request): RedirectResponse
    {
        $business = $this->businessContext->business();

        try {
            $product = $this->products->create($business, $request->validated());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['sku' => $exception->getMessage()]);
        }

        return $this->redirectAfterSave($request, $product, 'Product created.');
    }

    /**
     * Members who may only view the catalog get a read-only page without cost prices.
     */
    public function edit(Request $request, Product $product): View
    {
        $this->authorize('view', $product);

        $business = $this->businessContext->business();
        $product->load(['category', 'variants']);

        if ($request->user()->cannot('update', $product)) {
            return view('catalog.products.show', [
                'product' => $product,
                'currency' => $business->currency,
            ]);
        }

        return view('catalog.products.edit', [
            'product' => $product,
            'categories' => $this->categories->activeForBusiness($business),
            'currency' => $business->currency,
        ]);
    }

    public function update(UpdateProductRequest $request, Product $product): RedirectResponse
    {
        try {
            $this->products->update($product, $request->validated());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['sku' => $exception->getMessage()]);
        }

        return $this->redirectAfterSave($request, $product, 'Product updated.');
    }

    public function deactivate(Product $product): RedirectResponse
    {
        $this->authorize('deactivate', $product);

        $this->products->deactivate($product);

        return redirect()
            ->route('products.index')
            ->with('success', 'Product deactivated.');
    }

    private function redirectAfterSave(Request $request, Product $product, string $message): RedirectResponse
    {
        if ($request->input('ui_context') === 'modal') {
            return redirect()
                ->route('products.index')
                ->with('success', $message);
        }

        return redirect()
            ->route('products.edit', $product)
            ->with('success', $message);
    }
}

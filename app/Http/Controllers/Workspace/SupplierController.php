<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Suppliers\Models\Supplier;
use App\Domain\Suppliers\Services\SupplierService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Suppliers\StoreSupplierRequest;
use App\Http\Requests\Suppliers\UpdateSupplierRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class SupplierController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly SupplierService $suppliers,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Supplier::class);

        $business = $this->businessContext->business();

        return view('suppliers.index', [
            'suppliers' => $this->suppliers->paginateForBusiness(
                $business,
                $request->string('q')->toString() ?: null,
            ),
            'search' => $request->string('q')->toString(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Supplier::class);

        return view('suppliers.create');
    }

    public function store(StoreSupplierRequest $request): RedirectResponse
    {
        $business = $this->businessContext->business();

        try {
            $supplier = $this->suppliers->create($business, $request->validated());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['name' => $exception->getMessage()]);
        }

        return redirect()
            ->route('suppliers.edit', $supplier)
            ->with('success', 'Supplier created.');
    }

    public function edit(Supplier $supplier): View
    {
        $this->authorize('view', $supplier);

        return view('suppliers.edit', [
            'supplier' => $supplier,
        ]);
    }

    public function update(UpdateSupplierRequest $request, Supplier $supplier): RedirectResponse
    {
        try {
            $this->suppliers->update($supplier, $request->validated());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['name' => $exception->getMessage()]);
        }

        return redirect()
            ->route('suppliers.edit', $supplier)
            ->with('success', 'Supplier updated.');
    }

    public function deactivate(Supplier $supplier): RedirectResponse
    {
        $this->authorize('deactivate', $supplier);

        $this->suppliers->deactivate($supplier);

        return redirect()
            ->route('suppliers.index')
            ->with('success', 'Supplier deactivated.');
    }
}

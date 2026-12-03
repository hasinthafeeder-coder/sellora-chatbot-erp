<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Customers\Models\Customer;
use App\Domain\Customers\Services\CustomerService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customers\StoreCustomerRequest;
use App\Http\Requests\Customers\UpdateCustomerRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class CustomerController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly CustomerService $customers,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Customer::class);

        $business = $this->businessContext->business();

        return view('customers.index', [
            'customers' => $this->customers->paginateForBusiness(
                $business,
                $request->string('q')->toString() ?: null,
            ),
            'search' => $request->string('q')->toString(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Customer::class);

        return view('customers.create');
    }

    public function store(StoreCustomerRequest $request): RedirectResponse
    {
        $business = $this->businessContext->business();

        try {
            $customer = $this->customers->create($business, $request->validated());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['name' => $exception->getMessage()]);
        }

        return $this->redirectAfterSave($request, $customer, 'Customer created.');
    }

    public function edit(Customer $customer): View
    {
        $this->authorize('view', $customer);

        return view('customers.edit', [
            'customer' => $customer,
        ]);
    }

    public function update(UpdateCustomerRequest $request, Customer $customer): RedirectResponse
    {
        try {
            $this->customers->update($customer, $request->validated());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['name' => $exception->getMessage()]);
        }

        return $this->redirectAfterSave($request, $customer, 'Customer updated.');
    }

    private function redirectAfterSave(Request $request, Customer $customer, string $message): RedirectResponse
    {
        if ($request->input('ui_context') === 'modal') {
            return redirect()
                ->route('customers.index')
                ->with('success', $message);
        }

        return redirect()
            ->route('customers.edit', $customer)
            ->with('success', $message);
    }

    public function deactivate(Customer $customer): RedirectResponse
    {
        $this->authorize('deactivate', $customer);

        $this->customers->deactivate($customer);

        return redirect()
            ->route('customers.index')
            ->with('success', 'Customer deactivated.');
    }
}

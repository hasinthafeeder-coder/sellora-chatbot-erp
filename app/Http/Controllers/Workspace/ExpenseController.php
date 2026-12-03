<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Expenses\Services\ExpenseService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Expenses\StoreExpenseRequest;
use App\Http\Requests\Expenses\UpdateExpenseRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class ExpenseController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly ExpenseService $expenses,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Expense::class);

        $business = $this->businessContext->business();
        $timezone = $business->timezone ?: 'Asia/Colombo';

        return view('expenses.index', [
            'expenses' => $this->expenses->paginateForBusiness(
                $business,
                $request->string('q')->toString() ?: null,
            ),
            'search' => $request->string('q')->toString(),
            'currency' => $business->currency,
            'timezone' => $timezone,
            'defaultOccurredOn' => now($timezone)->toDateString(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Expense::class);

        $business = $this->businessContext->business();

        return view('expenses.create', [
            'currency' => $business->currency,
            'timezone' => $business->timezone ?: 'Asia/Colombo',
            'defaultOccurredOn' => now($business->timezone ?: 'Asia/Colombo')->toDateString(),
        ]);
    }

    public function store(StoreExpenseRequest $request): RedirectResponse
    {
        $business = $this->businessContext->business();
        $data = $request->validated();

        try {
            $expense = $this->expenses->create($business, [
                'description' => $data['description'],
                'amount' => $data['amount'],
                'occurred_on' => $data['occurred_on'],
                'is_active' => $data['is_active'] ?? true,
                'user' => $request->user(),
            ]);
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['amount' => $exception->getMessage()]);
        }

        return $this->redirectAfterSave($request, $expense, 'Expense recorded.');
    }

    public function edit(Expense $expense): View
    {
        $this->authorize('view', $expense);

        $business = $this->businessContext->business();

        return view('expenses.edit', [
            'expense' => $expense,
            'currency' => $expense->currency ?: $business->currency,
            'timezone' => $business->timezone ?: 'Asia/Colombo',
        ]);
    }

    public function update(UpdateExpenseRequest $request, Expense $expense): RedirectResponse
    {
        try {
            $this->expenses->update($expense, $request->validated());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['amount' => $exception->getMessage()]);
        }

        return $this->redirectAfterSave($request, $expense, 'Expense updated.');
    }

    private function redirectAfterSave(Request $request, Expense $expense, string $message): RedirectResponse
    {
        if ($request->input('ui_context') === 'modal') {
            return redirect()
                ->route('expenses.index')
                ->with('success', $message);
        }

        return redirect()
            ->route('expenses.edit', $expense)
            ->with('success', $message);
    }

    public function deactivate(Expense $expense): RedirectResponse
    {
        $this->authorize('deactivate', $expense);

        $this->expenses->deactivate($expense);

        return redirect()
            ->route('expenses.index')
            ->with('success', 'Expense deactivated.');
    }
}

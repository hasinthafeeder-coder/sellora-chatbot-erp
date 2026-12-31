<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Products\Models\Category;
use App\Domain\Products\Services\CategoryService;
use App\Http\Controllers\Controller;
use App\Http\Requests\Catalog\StoreCategoryRequest;
use App\Http\Requests\Catalog\UpdateCategoryRequest;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class CategoryController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly CategoryService $categories,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Category::class);

        $business = $this->businessContext->business();

        return view('catalog.categories.index', [
            'categories' => $this->categories->paginateForBusiness(
                $business,
                $request->string('q')->toString() ?: null,
            ),
            'search' => $request->string('q')->toString(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', Category::class);

        return view('catalog.categories.create');
    }

    public function store(StoreCategoryRequest $request): RedirectResponse
    {
        $business = $this->businessContext->business();

        try {
            $category = $this->categories->create($business, $request->validated());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['name' => $exception->getMessage()]);
        }

        return redirect()
            ->route('categories.edit', $category)
            ->with('success', 'Category created.');
    }

    public function edit(Category $category): View
    {
        $this->authorize('update', $category);

        return view('catalog.categories.edit', [
            'category' => $category,
        ]);
    }

    public function update(UpdateCategoryRequest $request, Category $category): RedirectResponse
    {
        try {
            $this->categories->update($category, $request->validated());
        } catch (InvalidArgumentException $exception) {
            return back()
                ->withInput()
                ->withErrors(['name' => $exception->getMessage()]);
        }

        return redirect()
            ->route('categories.edit', $category)
            ->with('success', 'Category updated.');
    }

    public function deactivate(Category $category): RedirectResponse
    {
        $this->authorize('deactivate', $category);

        $this->categories->deactivate($category);

        return redirect()
            ->route('categories.index')
            ->with('success', 'Category deactivated.');
    }
}

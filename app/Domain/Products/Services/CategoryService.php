<?php

namespace App\Domain\Products\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Products\Models\Category;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CategoryService
{
    /**
     * @return LengthAwarePaginator<int, Category>
     */
    public function paginateForBusiness(Business $business, ?string $search = null, int $perPage = 15): LengthAwarePaginator
    {
        return Category::query()
            ->where('business_id', $business->id)
            ->when($search !== null && trim($search) !== '', function ($query) use ($search) {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($search)).'%';
                $query->where('name', 'like', $term);
            })
            ->withCount('products')
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * Active categories for product form selects within one business.
     *
     * @return Collection<int, Category>
     */
    public function activeForBusiness(Business $business)
    {
        return Category::query()
            ->where('business_id', $business->id)
            ->where('is_active', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * @param  array{name: string, is_active?: bool}  $attributes
     */
    public function create(Business $business, array $attributes): Category
    {
        $name = $this->normalizeName($attributes['name'] ?? null);

        $this->assertUniqueName($business, $name);

        return Category::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'is_active' => (bool) ($attributes['is_active'] ?? true),
        ]);
    }

    /**
     * @param  array{name?: string, is_active?: bool}  $attributes
     */
    public function update(Category $category, array $attributes): Category
    {
        $business = $category->business;

        if ($business === null) {
            throw new InvalidArgumentException('Category must belong to a business.');
        }

        if (array_key_exists('name', $attributes)) {
            $name = $this->normalizeName($attributes['name']);
            $this->assertUniqueName($business, $name, $category->id);
            $category->name = $name;
        }

        if (array_key_exists('is_active', $attributes)) {
            $category->is_active = (bool) $attributes['is_active'];
        }

        $category->save();

        return $category->refresh();
    }

    /**
     * Soft-deactivate a category. Does not hard-delete historically referenced records.
     */
    public function deactivate(Category $category): Category
    {
        return DB::transaction(function () use ($category): Category {
            $category->is_active = false;
            $category->save();

            return $category->refresh();
        });
    }

    public function belongsToBusiness(Category $category, Business $business): bool
    {
        return (int) $category->business_id === (int) $business->id;
    }

    private function normalizeName(mixed $name): string
    {
        $normalized = trim((string) $name);

        if ($normalized === '') {
            throw new InvalidArgumentException('Category name is required.');
        }

        return $normalized;
    }

    private function assertUniqueName(Business $business, string $name, ?int $ignoreId = null): void
    {
        $exists = Category::query()
            ->where('business_id', $business->id)
            ->where('name', $name)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();

        if ($exists) {
            throw new InvalidArgumentException('A category with this name already exists for this business.');
        }
    }
}

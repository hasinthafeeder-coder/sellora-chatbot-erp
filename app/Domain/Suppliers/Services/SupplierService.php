<?php

namespace App\Domain\Suppliers\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Suppliers\Models\Supplier;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class SupplierService
{
    /**
     * @return LengthAwarePaginator<int, Supplier>
     */
    public function paginateForBusiness(Business $business, ?string $search = null, int $perPage = 15): LengthAwarePaginator
    {
        return Supplier::query()
            ->where('business_id', $business->id)
            ->when($search !== null && trim($search) !== '', function ($query) use ($search) {
                $term = '%'.str_replace(['%', '_'], ['\\%', '\\_'], trim($search)).'%';
                $query->where(function ($inner) use ($term) {
                    $inner->where('name', 'like', $term)
                        ->orWhere('phone', 'like', $term);
                });
            })
            ->orderBy('name')
            ->paginate($perPage)
            ->withQueryString();
    }

    /**
     * @param  array{name: string, phone?: string|null, is_active?: bool}  $attributes
     */
    public function create(Business $business, array $attributes): Supplier
    {
        $name = $this->normalizeName($attributes['name'] ?? null);
        $phone = $this->normalizePhone($attributes['phone'] ?? null);

        return Supplier::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'phone' => $phone,
            'is_active' => (bool) ($attributes['is_active'] ?? true),
        ]);
    }

    /**
     * @param  array{name?: string, phone?: string|null, is_active?: bool}  $attributes
     */
    public function update(Supplier $supplier, array $attributes): Supplier
    {
        if ($supplier->business_id === null) {
            throw new InvalidArgumentException('Supplier must belong to a business.');
        }

        if (array_key_exists('name', $attributes)) {
            $supplier->name = $this->normalizeName($attributes['name']);
        }

        if (array_key_exists('phone', $attributes)) {
            $supplier->phone = $this->normalizePhone($attributes['phone']);
        }

        if (array_key_exists('is_active', $attributes)) {
            $supplier->is_active = (bool) $attributes['is_active'];
        }

        $supplier->save();

        return $supplier->refresh();
    }

    /**
     * Soft-deactivate a supplier. Does not hard-delete historically referenced records.
     */
    public function deactivate(Supplier $supplier): Supplier
    {
        return DB::transaction(function () use ($supplier): Supplier {
            $supplier->is_active = false;
            $supplier->save();

            return $supplier->refresh();
        });
    }

    public function belongsToBusiness(Supplier $supplier, Business $business): bool
    {
        return (int) $supplier->business_id === (int) $business->id;
    }

    private function normalizeName(mixed $name): string
    {
        $normalized = trim((string) $name);

        if ($normalized === '') {
            throw new InvalidArgumentException('Supplier name is required.');
        }

        return $normalized;
    }

    private function normalizePhone(mixed $phone): ?string
    {
        if ($phone === null) {
            return null;
        }

        $normalized = trim((string) $phone);

        return $normalized === '' ? null : $normalized;
    }
}

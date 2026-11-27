<?php

namespace App\Domain\Customers\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Customers\Models\Customer;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class CustomerService
{
    /**
     * @return LengthAwarePaginator<int, Customer>
     */
    public function paginateForBusiness(Business $business, ?string $search = null, int $perPage = 15): LengthAwarePaginator
    {
        return Customer::query()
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
    public function create(Business $business, array $attributes): Customer
    {
        $name = $this->normalizeName($attributes['name'] ?? null);
        $phone = $this->normalizePhone($attributes['phone'] ?? null);

        return Customer::query()->create([
            'business_id' => $business->id,
            'name' => $name,
            'phone' => $phone,
            'is_active' => (bool) ($attributes['is_active'] ?? true),
        ]);
    }

    /**
     * @param  array{name?: string, phone?: string|null, is_active?: bool}  $attributes
     */
    public function update(Customer $customer, array $attributes): Customer
    {
        if ($customer->business_id === null) {
            throw new InvalidArgumentException('Customer must belong to a business.');
        }

        if (array_key_exists('name', $attributes)) {
            $customer->name = $this->normalizeName($attributes['name']);
        }

        if (array_key_exists('phone', $attributes)) {
            $customer->phone = $this->normalizePhone($attributes['phone']);
        }

        if (array_key_exists('is_active', $attributes)) {
            $customer->is_active = (bool) $attributes['is_active'];
        }

        $customer->save();

        return $customer->refresh();
    }

    /**
     * Soft-deactivate a customer. Does not hard-delete historically referenced records.
     */
    public function deactivate(Customer $customer): Customer
    {
        return DB::transaction(function () use ($customer): Customer {
            $customer->is_active = false;
            $customer->save();

            return $customer->refresh();
        });
    }

    public function belongsToBusiness(Customer $customer, Business $business): bool
    {
        return (int) $customer->business_id === (int) $business->id;
    }

    private function normalizeName(mixed $name): string
    {
        $normalized = trim((string) $name);

        if ($normalized === '') {
            throw new InvalidArgumentException('Customer name is required.');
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

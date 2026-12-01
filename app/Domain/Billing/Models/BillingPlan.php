<?php

namespace App\Domain\Billing\Models;

use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Billing\Enums\BillingUnit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BillingPlan extends Model
{
    protected $fillable = [
        'code',
        'name',
        'is_active',
        'billing_period_kind',
        'billing_unit',
        'included_units',
        'extra_unit_rate',
        'currency',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'billing_period_kind' => BillingPeriodKind::class,
            'billing_unit' => BillingUnit::class,
            'included_units' => 'integer',
            'extra_unit_rate' => 'string',
            'metadata' => 'array',
        ];
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(BusinessBillingPlanAssignment::class);
    }
}

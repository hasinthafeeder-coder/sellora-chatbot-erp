<?php

namespace App\Domain\Billing\Models;

use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessBillingPlanAssignment extends Model
{
    protected $fillable = [
        'business_id',
        'billing_plan_id',
        'effective_from',
        'effective_until',
        'assigned_by_user_id',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(BillingPlan::class, 'billing_plan_id');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by_user_id');
    }

    public function isCurrentAt(\DateTimeInterface $moment): bool
    {
        $from = $this->effective_from;
        $until = $this->effective_until;

        if ($from === null || $from->gt($moment)) {
            return false;
        }

        return $until === null || $until->gt($moment);
    }
}

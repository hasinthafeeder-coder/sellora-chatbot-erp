<?php

namespace App\Domain\Chatbot\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Support\BankAccountMask;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessKnowledge extends Model
{
    protected $table = 'business_knowledge';

    protected $fillable = [
        'business_id',
        'description',
        'opening_hours',
        'delivery_areas',
        'delivery_fees_rules',
        'delivery_fee_amount',
        'cod_available',
        'return_exchange_policy',
        'faqs',
        'assistant_instructions',
        'bank_name',
        'account_name',
        'account_number',
        'branch',
        'bank_transfer_instructions',
    ];

    /**
     * Never serialise the full account number into logs/JSON by accident.
     *
     * @var list<string>
     */
    protected $hidden = [
        'account_number',
    ];

    /**
     * True when at least one customer-facing bank-transfer field is configured.
     */
    public function hasBankDetails(): bool
    {
        foreach (['bank_name', 'account_name', 'account_number', 'branch', 'bank_transfer_instructions'] as $field) {
            $value = $this->getAttribute($field);
            if (is_string($value) && trim($value) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Account number masked for logs / metadata (last 4 characters only).
     */
    public function maskedAccountNumber(): ?string
    {
        return BankAccountMask::mask($this->getAttribute('account_number'));
    }

    protected function casts(): array
    {
        return [
            'delivery_fee_amount' => 'decimal:2',
            'cod_available' => 'boolean',
            'faqs' => 'array',
            'knowledge_approved_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'knowledge_approved_by_user_id');
    }
}

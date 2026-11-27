<?php

namespace App\Domain\Chatbot\Models;

use App\Domain\Businesses\Models\Business;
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
    ];

    protected function casts(): array
    {
        return [
            'delivery_fee_amount' => 'decimal:2',
            'cod_available' => 'boolean',
            'faqs' => 'array',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}

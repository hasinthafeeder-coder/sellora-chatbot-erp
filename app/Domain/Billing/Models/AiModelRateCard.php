<?php

namespace App\Domain\Billing\Models;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AiModelRateCard extends Model
{
    protected $fillable = [
        'version',
        'provider',
        'model',
        'currency',
        'input_token_rate',
        'output_token_rate',
        'thinking_token_rate',
        'image_unit_rate',
        'audio_unit_rate',
        'safe_reservation_input_tokens',
        'safe_reservation_output_tokens',
        'is_active',
        'effective_from',
        'effective_until',
        'created_by_user_id',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'input_token_rate' => 'decimal:10',
            'output_token_rate' => 'decimal:10',
            'thinking_token_rate' => 'decimal:10',
            'image_unit_rate' => 'decimal:10',
            'audio_unit_rate' => 'decimal:10',
            'is_active' => 'boolean',
            'effective_from' => 'datetime',
            'effective_until' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }
}

<?php

namespace App\Domain\AI\Models;

use App\Domain\Businesses\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Persisted AI gateway request telemetry (operational reliability only).
 *
 * Never stores prompts, customer message bodies, API keys, or full provider payloads.
 * Distinct from successful_ai_reply billing ledger rows.
 */
class AiRequestEvent extends Model
{
    public $timestamps = false;

    protected $table = 'ai_request_events';

    protected $fillable = [
        'business_id',
        'conversation_id',
        'request_id',
        'outcome',
        'provider',
        'model',
        'attempt_count',
        'duration_ms',
        'retryable',
        'http_status',
        'token_usage_source',
        'input_tokens',
        'output_tokens',
        'total_tokens',
        'reply_key',
        'purpose',
        'cached_input_tokens',
        'audio_input_tokens',
        'thinking_tokens',
        'cost_usd',
        'price_version',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'business_id' => 'integer',
            'conversation_id' => 'integer',
            'attempt_count' => 'integer',
            'duration_ms' => 'integer',
            'retryable' => 'boolean',
            'http_status' => 'integer',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'total_tokens' => 'integer',
            'cached_input_tokens' => 'integer',
            'audio_input_tokens' => 'integer',
            'thinking_tokens' => 'integer',
            'cost_usd' => 'decimal:10',
            'created_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }
}

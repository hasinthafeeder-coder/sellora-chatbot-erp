<?php

namespace App\Domain\Chatbot\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Public confirmation record for a Meta data-deletion callback.
 *
 * Stores the Meta app-scoped user ID for matching retries. Never stores tokens.
 */
class MetaDataDeletionRequest extends Model
{
    public const STATUS_COMPLETED = 'completed';

    protected $table = 'meta_data_deletion_requests';

    protected $fillable = [
        'confirmation_code',
        'meta_user_id',
        'status',
        'connections_cleared',
        'pending_selections_cleared',
        'status_detail',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'connections_cleared' => 'integer',
            'pending_selections_cleared' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}

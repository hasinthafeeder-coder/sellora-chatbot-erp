<?php

namespace App\Domain\FollowUps\Models;

use App\Domain\Businesses\Models\Business;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConversationFollowUpSetting extends Model
{
    protected $fillable = [
        'business_id',
        'is_enabled',
        'delay_minutes',
        'max_follow_ups',
        'message_template',
        'working_hours_start',
        'working_hours_end',
        'cancel_on_order',
    ];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'delay_minutes' => 'integer',
            'max_follow_ups' => 'integer',
            'cancel_on_order' => 'boolean',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function resolvedTemplate(): string
    {
        $template = trim((string) $this->message_template);

        if ($template !== '') {
            return $template;
        }

        return 'Hi — just checking if you still need help with your order. Reply anytime and we will assist.';
    }
}

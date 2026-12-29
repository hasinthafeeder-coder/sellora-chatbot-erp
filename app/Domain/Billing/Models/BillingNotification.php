<?php

namespace App\Domain\Billing\Models;

use App\Domain\Businesses\Models\Business;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BillingNotification extends Model
{
    public const STATUS_PENDING = 'pending';

    /** Accepted by the configured mail transport (not proof of delivery). */
    public const STATUS_SENT = 'sent';

    public const STATUS_FAILED = 'failed';

    /** Billing email disabled: requires manual follow-up. */
    public const STATUS_NOT_SENT = 'not_sent';

    public const AUDIENCE_ADMIN = 'admin';

    public const AUDIENCE_CUSTOMER = 'customer';

    protected $fillable = [
        'dedupe_key',
        'type',
        'audience',
        'recipient_email',
        'recipient_user_id',
        'business_id',
        'billing_owner_id',
        'subject',
        'context',
        'status',
        'mailer',
        'attempts',
        'last_error',
        'sent_at',
        'failed_at',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recipient_user_id');
    }

    public function needsManualFollowUp(): bool
    {
        return in_array($this->status, [self::STATUS_FAILED, self::STATUS_NOT_SENT], true);
    }

    public function statusLabel(): string
    {
        return match ($this->status) {
            self::STATUS_PENDING => 'Queued',
            self::STATUS_SENT => 'Accepted by mail transport'.($this->mailer ? ' ('.$this->mailer.')' : ''),
            self::STATUS_FAILED => 'Delivery failed',
            self::STATUS_NOT_SENT => 'Not sent — email disabled, follow up manually',
            default => $this->status,
        };
    }
}

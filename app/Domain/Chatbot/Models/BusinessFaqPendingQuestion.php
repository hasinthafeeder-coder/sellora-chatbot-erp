<?php

namespace App\Domain\Chatbot\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PendingFaqQuestionStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BusinessFaqPendingQuestion extends Model
{
    protected $table = 'business_faq_pending_questions';

    protected $fillable = [
        'business_id',
        'conversation_id',
        'source_message_id',
        'original_question',
        'normalized_question',
        'normalized_question_key',
        'pending_dedupe_key',
        'status',
        'occurrence_count',
        'first_seen_at',
        'last_seen_at',
        'reviewed_by_user_id',
        'reviewed_at',
        'linked_faq_id',
        'capture_reason',
    ];

    protected function casts(): array
    {
        return [
            'status' => PendingFaqQuestionStatus::class,
            'occurrence_count' => 'integer',
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sourceMessage(): BelongsTo
    {
        return $this->belongsTo(Message::class, 'source_message_id');
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }

    public function linkedFaq(): BelongsTo
    {
        return $this->belongsTo(BusinessFaq::class, 'linked_faq_id');
    }

    public function isPending(): bool
    {
        return $this->status === PendingFaqQuestionStatus::Pending;
    }
}

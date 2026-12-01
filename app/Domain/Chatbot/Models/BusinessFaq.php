<?php

namespace App\Domain\Chatbot\Models;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\BusinessFaqStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BusinessFaq extends Model
{
    protected $table = 'business_faqs';

    protected $fillable = [
        'business_id',
        'canonical_question',
        'normalized_question_key',
        'answer',
        'alternative_phrasings',
        'status',
        'created_by_user_id',
        'approved_by_user_id',
        'approved_at',
        'usage_count',
        'last_used_at',
        'revision',
    ];

    protected function casts(): array
    {
        return [
            'status' => BusinessFaqStatus::class,
            'alternative_phrasings' => 'array',
            'approved_at' => 'datetime',
            'last_used_at' => 'datetime',
            'usage_count' => 'integer',
            'revision' => 'integer',
        ];
    }

    public function business(): BelongsTo
    {
        return $this->belongsTo(Business::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function approvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by_user_id');
    }

    public function pendingQuestions(): HasMany
    {
        return $this->hasMany(BusinessFaqPendingQuestion::class, 'linked_faq_id');
    }

    public function isActive(): bool
    {
        return $this->status === BusinessFaqStatus::Active;
    }
}

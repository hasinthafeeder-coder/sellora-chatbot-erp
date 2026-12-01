<?php

namespace App\Domain\Chatbot\Enums;

/**
 * Review lifecycle for unanswered customer questions captured for FAQ learning.
 */
enum PendingFaqQuestionStatus: string
{
    case Pending = 'pending';
    case Answered = 'answered';
    case Dismissed = 'dismissed';

    public function label(): string
    {
        return match ($this) {
            self::Pending => 'Pending review',
            self::Answered => 'Answered',
            self::Dismissed => 'Dismissed',
        };
    }
}

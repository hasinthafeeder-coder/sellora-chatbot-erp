<?php

namespace App\Domain\Conversations\Enums;

enum ConversationStatus: string
{
    case AiHandling = 'ai_handling';
    case NeedsHuman = 'needs_human';
    case Assigned = 'assigned';
    case Resolved = 'resolved';

    public function label(): string
    {
        return match ($this) {
            self::AiHandling => 'AI handling',
            self::NeedsHuman => 'Needs human',
            self::Assigned => 'Assigned',
            self::Resolved => 'Resolved',
        };
    }

    public function allowsAutomaticAiReplies(): bool
    {
        return $this === self::AiHandling;
    }

    public function needsHumanAttention(): bool
    {
        return $this === self::NeedsHuman || $this === self::Assigned;
    }
}

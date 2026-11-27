<?php

namespace App\Domain\Chatbot\Enums;

/**
 * Persisted chatbot operational status for a business.
 *
 * Absence of a chatbot_settings row is represented as NotConfigured in the UI
 * and is not stored as a database value.
 */
enum ChatbotStatus: string
{
    case Active = 'active';
    case Paused = 'paused';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Active',
            self::Paused => 'Paused',
        };
    }
}

<?php

namespace App\Domain\Chatbot\Enums;

/**
 * Lifecycle for tenant-approved FAQ answers.
 *
 * Only `active` FAQs may be used for customer-facing replies.
 */
enum BusinessFaqStatus: string
{
    case Draft = 'draft';
    case Active = 'active';
    case Archived = 'archived';

    public function label(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Active => 'Active',
            self::Archived => 'Archived',
        };
    }

    public function isCustomerUsable(): bool
    {
        return $this === self::Active;
    }
}

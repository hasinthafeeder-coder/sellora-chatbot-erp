<?php

namespace App\Domain\Chatbot\Enums;

/**
 * Official messaging platform identifiers for the integration registry.
 */
enum PlatformIdentifier: string
{
    case WhatsappBusiness = 'whatsapp_business';
    case FacebookMessenger = 'facebook_messenger';
    case Instagram = 'instagram';

    public function label(): string
    {
        return match ($this) {
            self::WhatsappBusiness => 'WhatsApp Business Platform',
            self::FacebookMessenger => 'Facebook Pages / Messenger',
            self::Instagram => 'Instagram messaging',
        };
    }
}

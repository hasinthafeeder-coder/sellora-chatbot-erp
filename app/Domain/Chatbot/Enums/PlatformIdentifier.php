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

    /**
     * The Meta webhook `object` value that carries this platform's messaging events.
     */
    public function metaWebhookObject(): string
    {
        return match ($this) {
            self::WhatsappBusiness => 'whatsapp_business_account',
            self::FacebookMessenger => 'page',
            self::Instagram => 'instagram',
        };
    }

    public static function fromMetaWebhookObject(string $object): ?self
    {
        foreach (self::cases() as $case) {
            if ($case->metaWebhookObject() === $object) {
                return $case;
            }
        }

        return null;
    }
}

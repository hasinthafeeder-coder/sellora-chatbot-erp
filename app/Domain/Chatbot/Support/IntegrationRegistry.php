<?php

namespace App\Domain\Chatbot\Support;

use App\Domain\Chatbot\Enums\PlatformIdentifier;

/**
 * Maintainable registry of official messaging integrations.
 *
 * OAuth/webhook readiness is explicit — never imply a live connection from this registry alone.
 * WhatsApp oauth_ready is true only when Meta app credentials + redirect URI are configured.
 */
final class IntegrationRegistry
{
    /**
     * @return list<array{id: PlatformIdentifier, label: string, oauth_ready: bool, setup_note: string}>
     */
    public static function platforms(): array
    {
        $metaConfigured = self::metaAppConfigured();

        return [
            [
                'id' => PlatformIdentifier::WhatsappBusiness,
                'label' => PlatformIdentifier::WhatsappBusiness->label(),
                'oauth_ready' => $metaConfigured,
                'setup_note' => $metaConfigured
                    ? 'WhatsApp Cloud API OAuth is configured on this server. Complete Meta authorization to link a phone number.'
                    : 'WhatsApp Business Platform OAuth is not configured yet. Set META_APP_ID, META_APP_SECRET, and META_OAUTH_REDIRECT_URI.',
            ],
            [
                'id' => PlatformIdentifier::FacebookMessenger,
                'label' => PlatformIdentifier::FacebookMessenger->label(),
                'oauth_ready' => false,
                'setup_note' => 'Facebook Pages / Messenger OAuth asset selection is not enabled yet. Shared Meta webhook plumbing is prepared.',
            ],
            [
                'id' => PlatformIdentifier::Instagram,
                'label' => PlatformIdentifier::Instagram->label(),
                'oauth_ready' => false,
                'setup_note' => 'Instagram messaging OAuth is not enabled yet. Authorization requirements differ from WhatsApp.',
            ],
        ];
    }

    public static function find(PlatformIdentifier|string $platform): ?array
    {
        $value = $platform instanceof PlatformIdentifier ? $platform : PlatformIdentifier::tryFrom($platform);

        if ($value === null) {
            return null;
        }

        foreach (self::platforms() as $entry) {
            if ($entry['id'] === $value) {
                return $entry;
            }
        }

        return null;
    }

    public static function isKnown(PlatformIdentifier|string $platform): bool
    {
        return self::find($platform) !== null;
    }

    public static function metaAppConfigured(): bool
    {
        return filled(config('meta.app_id'))
            && filled(config('meta.app_secret'))
            && filled(config('meta.oauth_redirect_uri'));
    }
}

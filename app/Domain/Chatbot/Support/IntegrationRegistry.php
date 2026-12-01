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
                    ? 'WhatsApp Cloud API OAuth is configured on this server. You can also connect manually with a WABA ID, Phone Number ID, and access token.'
                    : 'WhatsApp Cloud API OAuth is not configured on this server. Tenants can still connect manually with a WABA ID, Phone Number ID, and access token from Meta.',
            ],
            [
                'id' => PlatformIdentifier::FacebookMessenger,
                'label' => PlatformIdentifier::FacebookMessenger->label(),
                'oauth_ready' => false,
                'setup_note' => 'Messenger inbound/outbound text adapters are implemented when a Page connection exists. OAuth Page asset selection UI is not enabled yet — live binding still requires Meta Page credentials + pages_messaging.',
            ],
            [
                'id' => PlatformIdentifier::Instagram,
                'label' => PlatformIdentifier::Instagram->label(),
                'oauth_ready' => false,
                'setup_note' => 'Instagram Page Messaging text adapters are implemented when a connection exists. OAuth asset binding UI is not enabled yet; Instagram Login vs Page-linked flows still require product decision + Meta permissions.',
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

    /**
     * Server-side Meta webhook verification readiness (no secret values).
     *
     * Distinct from OAuth readiness and from tenant WABA subscribed_apps.
     *
     * @return array{
     *     ready: bool,
     *     app_secret_configured: bool,
     *     verify_token_configured: bool,
     *     callback_path: string
     * }
     */
    public static function webhookInboundConfigured(): array
    {
        $secretConfigured = filled(config('meta.app_secret'));
        $verifyConfigured = filled(config('meta.webhook_verify_token'));

        return [
            'ready' => $secretConfigured && $verifyConfigured,
            'app_secret_configured' => $secretConfigured,
            'verify_token_configured' => $verifyConfigured,
            'callback_path' => '/integrations/meta/webhook',
        ];
    }
}

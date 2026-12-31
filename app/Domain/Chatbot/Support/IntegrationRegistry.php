<?php

namespace App\Domain\Chatbot\Support;

use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\Support\MetaFacebookLogin;

/**
 * Maintainable registry of official messaging integrations.
 *
 * OAuth/webhook readiness is explicit — never imply a live connection from this registry alone.
 * oauth_ready requires Meta credentials, the live OAuth flag, and any per-platform flag.
 */
final class IntegrationRegistry
{
    /**
     * @return list<array{id: PlatformIdentifier, label: string, oauth_ready: bool, setup_note: string}>
     */
    public static function platforms(): array
    {
        return [
            [
                'id' => PlatformIdentifier::WhatsappBusiness,
                'label' => PlatformIdentifier::WhatsappBusiness->label(),
                'oauth_ready' => self::whatsappOAuthReady(),
                'setup_note' => self::whatsappOAuthReady()
                    ? 'WhatsApp Cloud API OAuth is enabled. You can also connect manually with a WABA ID, Phone Number ID, and access token.'
                    : 'WhatsApp Cloud API OAuth is not live on this server (credentials and/or META_OAUTH_LIVE_ENABLED). Tenants can still connect manually with a WABA ID, Phone Number ID, and access token from Meta.',
            ],
            [
                'id' => PlatformIdentifier::FacebookMessenger,
                'label' => PlatformIdentifier::FacebookMessenger->label(),
                'oauth_ready' => self::messengerOAuthReady(),
                'setup_note' => self::messengerOAuthReady()
                    ? 'Messenger Page OAuth is enabled. After authorization Sellora stores a long-lived Page token and installs the app on the selected Page.'
                    : 'Messenger inbound/outbound text adapters exist when a Page connection is present. Enable META_OAUTH_LIVE_ENABLED and META_MESSENGER_OAUTH_ENABLED with Meta app credentials to allow tenant Page authorization.',
            ],
            [
                'id' => PlatformIdentifier::Instagram,
                'label' => PlatformIdentifier::Instagram->label(),
                'oauth_ready' => self::instagramOAuthReady(),
                'setup_note' => self::instagramOAuthReady()
                    ? 'Instagram Page-linked OAuth is enabled. After authorization Sellora stores a long-lived Page token and installs the app on the linked Page. Instagram webhook fields stay on the Meta App Dashboard.'
                    : 'Instagram Page Messaging adapters exist when a connection is present. Enable META_OAUTH_LIVE_ENABLED and META_INSTAGRAM_OAUTH_ENABLED with Meta app credentials for Page-linked Professional account authorization.',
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
        return MetaFacebookLogin::credentialsConfigured();
    }

    public static function whatsappOAuthReady(): bool
    {
        return MetaFacebookLogin::credentialsConfigured()
            && MetaFacebookLogin::oauthLiveEnabled();
    }

    public static function whatsappEmbeddedSignupReady(): bool
    {
        return (bool) config('meta.whatsapp.embedded_signup_enabled', false)
            && filled(config('meta.app_id'))
            && filled(config('meta.app_secret'))
            && filled(config('meta.whatsapp.embedded_signup_config_id'));
    }

    public static function messengerOAuthReady(): bool
    {
        return MetaFacebookLogin::credentialsConfigured()
            && MetaFacebookLogin::oauthLiveEnabled()
            && (bool) config('meta.messenger_oauth_enabled', false);
    }

    public static function instagramOAuthReady(): bool
    {
        return MetaFacebookLogin::credentialsConfigured()
            && MetaFacebookLogin::oauthLiveEnabled()
            && (bool) config('meta.instagram_oauth_enabled', false);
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

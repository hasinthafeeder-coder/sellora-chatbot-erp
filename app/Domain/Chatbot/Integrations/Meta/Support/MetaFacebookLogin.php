<?php

namespace App\Domain\Chatbot\Integrations\Meta\Support;

use App\Domain\Chatbot\Support\IntegrationRegistry;
use RuntimeException;

/**
 * Shared Facebook Login dialog URL builder for Meta messaging platforms.
 */
final class MetaFacebookLogin
{
    /**
     * @param  list<string>  $scopes
     */
    public static function authorizationUrl(array $scopes, string $state): string
    {
        $appId = (string) config('meta.app_id');
        $redirectUri = self::redirectUri();

        if ($appId === '' || $redirectUri === '') {
            throw new RuntimeException('Meta OAuth is not configured on this server.');
        }

        $version = (string) config('meta.graph_version', 'v21.0');
        $query = http_build_query([
            'client_id' => $appId,
            'redirect_uri' => $redirectUri,
            'state' => $state,
            'response_type' => 'code',
            'scope' => implode(',', $scopes),
        ], '', '&', PHP_QUERY_RFC3986);

        return "https://www.facebook.com/{$version}/dialog/oauth?{$query}";
    }

    public static function redirectUri(): string
    {
        $configured = config('meta.oauth_redirect_uri');

        if (filled($configured)) {
            return (string) $configured;
        }

        return route('integrations.meta.oauth.callback', [], absolute: true);
    }

    public static function credentialsConfigured(): bool
    {
        return filled(config('meta.app_id'))
            && filled(config('meta.app_secret'))
            && filled(config('meta.oauth_redirect_uri'));
    }

    public static function oauthLiveEnabled(): bool
    {
        return (bool) config('meta.oauth_live_enabled', false);
    }

    public static function embeddedSignupReady(): bool
    {
        return IntegrationRegistry::whatsappEmbeddedSignupReady();
    }
}

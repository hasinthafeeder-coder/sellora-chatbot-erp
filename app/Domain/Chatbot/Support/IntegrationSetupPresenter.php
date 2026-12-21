<?php

namespace App\Domain\Chatbot\Support;

use App\Domain\Chatbot\Enums\PlatformIdentifier;

/**
 * Derives tenant-facing integration status, setup progress and next action.
 *
 * Pure derivation from already-persisted evidence (public connection payloads)
 * and server configuration flags. Never calls Meta, never reads credentials, and
 * never reports a platform as connected/verified without durable evidence.
 */
final class IntegrationSetupPresenter
{
    public const NOT_CONNECTED = 'not_connected';

    public const NEEDS_SETUP = 'needs_setup';

    public const CONNECTING = 'connecting';

    public const CONNECTED = 'connected';

    public const VERIFICATION_REQUIRED = 'verification_required';

    public const REAUTHORIZATION_REQUIRED = 'reauthorization_required';

    public const ATTENTION_REQUIRED = 'attention_required';

    /**
     * @param  list<array<string, mixed>>  $payloads  Public connection payloads (no credentials).
     * @param  array{ready: bool, app_secret_configured: bool, verify_token_configured: bool, callback_path: string}  $webhook
     * @return array{
     *     state: string,
     *     state_label: string,
     *     tone: string,
     *     icon: string,
     *     summary: string,
     *     enables: string,
     *     steps: list<array{id: string, label: string, done: bool, missing: ?string}>,
     *     progress: array{done: int, total: int, percent: int},
     *     missing: list<string>,
     *     primary_action: array{label: string, variant: string, anchor: ?string}
     * }
     */
    public static function present(
        PlatformIdentifier $platform,
        bool $oauthReady,
        array $payloads,
        array $webhook,
        bool $connecting = false,
    ): array {
        $live = array_values(array_filter(
            $payloads,
            fn (array $row): bool => ($row['status'] ?? null) !== 'disconnected',
        ));

        $connected = array_values(array_filter(
            $live,
            fn (array $row): bool => (bool) ($row['is_successfully_connected'] ?? false),
        ));

        $operational = array_filter(
            $live,
            fn (array $row): bool => ($row['operational_state'] ?? null) === 'operational',
        ) !== [];

        $reauth = array_filter(
            $live,
            fn (array $row): bool => ($row['status'] ?? null) === 'expired'
                || ($row['verification_status'] ?? null) === 'reauthorization_required'
                || (($row['token_expired'] ?? false) === true),
        ) !== [];

        $attention = array_filter(
            $live,
            fn (array $row): bool => (bool) ($row['action_required'] ?? false)
                || in_array($row['status'] ?? null, ['error'], true)
                || ($row['operational_state'] ?? null) === 'action_required',
        ) !== [];

        $webhookSubscribed = array_filter(
            $connected,
            fn (array $row): bool => (bool) ($row['webhook_subscribed'] ?? false),
        ) !== [];

        $assetsValidated = array_filter(
            $connected,
            fn (array $row): bool => ($row['verification_status'] ?? null) === 'assets_validated'
                || ($row['last_verified_at'] ?? null) !== null,
        ) !== [];

        $state = match (true) {
            $connecting && $connected === [] => self::CONNECTING,
            $reauth => self::REAUTHORIZATION_REQUIRED,
            $attention => self::ATTENTION_REQUIRED,
            $operational => self::CONNECTED,
            $connected !== [] && $assetsValidated => self::VERIFICATION_REQUIRED,
            $connected !== [] => self::VERIFICATION_REQUIRED,
            $live !== [] => self::NEEDS_SETUP,
            ! $oauthReady && $platform !== PlatformIdentifier::WhatsappBusiness => self::NEEDS_SETUP,
            default => self::NOT_CONNECTED,
        };

        $steps = self::steps(
            $platform,
            $oauthReady,
            $webhook,
            $connected !== [],
            $webhookSubscribed,
            $operational,
            $assetsValidated,
        );

        $done = count(array_filter($steps, fn (array $step): bool => $step['done']));
        $total = count($steps);

        return [
            'state' => $state,
            'state_label' => self::stateLabel($state),
            'tone' => self::tone($state),
            'icon' => self::icon($platform),
            'summary' => self::summary($platform, $state, $oauthReady),
            'enables' => self::enables($platform),
            'steps' => $steps,
            'progress' => [
                'done' => $done,
                'total' => $total,
                'percent' => $total > 0 ? (int) round(($done / $total) * 100) : 0,
            ],
            'missing' => array_values(array_filter(array_map(
                fn (array $step): ?string => $step['done'] ? null : $step['missing'],
                $steps,
            ))),
            'primary_action' => self::primaryAction($platform, $state, $oauthReady),
        ];
    }

    public static function stateLabel(string $state): string
    {
        return match ($state) {
            self::CONNECTED => 'Connected and verified',
            self::CONNECTING => 'Connecting',
            self::VERIFICATION_REQUIRED => 'Connected — verification pending',
            self::REAUTHORIZATION_REQUIRED => 'Reauthorization required',
            self::ATTENTION_REQUIRED => 'Error / action required',
            self::NEEDS_SETUP => 'Setup required',
            default => 'Not connected',
        };
    }

    public static function tone(string $state): string
    {
        return match ($state) {
            self::CONNECTED => 'success',
            self::CONNECTING => 'info',
            self::VERIFICATION_REQUIRED => 'warning',
            self::REAUTHORIZATION_REQUIRED, self::ATTENTION_REQUIRED => 'danger',
            self::NEEDS_SETUP => 'info',
            default => 'neutral',
        };
    }

    public static function icon(PlatformIdentifier $platform): string
    {
        return match ($platform) {
            PlatformIdentifier::WhatsappBusiness => 'phone',
            PlatformIdentifier::FacebookMessenger => 'facebook',
            PlatformIdentifier::Instagram => 'instagram',
        };
    }

    public static function enables(PlatformIdentifier $platform): string
    {
        return match ($platform) {
            PlatformIdentifier::WhatsappBusiness => 'Let customers message your business on WhatsApp. Replies and order proposals stay staff-guided.',
            PlatformIdentifier::FacebookMessenger => 'Handle Facebook Page Messenger conversations alongside your other chats once Page authorization and webhooks are ready.',
            PlatformIdentifier::Instagram => 'Handle Instagram Professional direct messages alongside your other chats once account linking and webhooks are ready.',
        };
    }

    /**
     * @param  array{ready: bool, app_secret_configured: bool, verify_token_configured: bool, callback_path: string}  $webhook
     * @return list<array{id: string, label: string, done: bool, missing: ?string}>
     */
    private static function steps(
        PlatformIdentifier $platform,
        bool $oauthReady,
        array $webhook,
        bool $connected,
        bool $webhookSubscribed,
        bool $operational,
        bool $assetsValidated,
    ): array {
        $webhookStep = [
            'id' => 'server_webhook',
            'label' => 'Server webhook configured',
            'done' => (bool) ($webhook['ready'] ?? false),
            'missing' => 'Server webhook verification is not configured (platform operator).',
        ];

        if ($platform === PlatformIdentifier::WhatsappBusiness) {
            return [
                $webhookStep,
                [
                    'id' => 'account',
                    'label' => 'Account connected',
                    'done' => $connected,
                    'missing' => 'Connect a WhatsApp Business account.',
                ],
                [
                    'id' => 'assets',
                    'label' => 'Assets validated',
                    'done' => $assetsValidated,
                    'missing' => 'Provider assets have not been validated yet.',
                ],
                [
                    'id' => 'subscription',
                    'label' => 'Webhook subscribed',
                    'done' => $webhookSubscribed,
                    'missing' => 'Webhook subscription is not confirmed.',
                ],
                [
                    'id' => 'verified',
                    'label' => 'Messaging evidence recorded',
                    'done' => $operational,
                    'missing' => 'No verified inbound or outbound message yet.',
                ],
            ];
        }

        return [
            $webhookStep,
            [
                'id' => 'authorization',
                'label' => 'Authorization available',
                'done' => $oauthReady,
                'missing' => 'Account authorization is not enabled on this server yet.',
            ],
            [
                'id' => 'account',
                'label' => 'Account connected',
                'done' => $connected,
                'missing' => 'No account is connected.',
            ],
            [
                'id' => 'assets',
                'label' => 'Assets validated',
                'done' => $assetsValidated,
                'missing' => 'Provider assets have not been validated yet.',
            ],
            [
                'id' => 'subscription',
                'label' => 'Webhook subscribed',
                'done' => $webhookSubscribed,
                'missing' => 'Provider webhook subscription is not confirmed (separate Meta step).',
            ],
            [
                'id' => 'verified',
                'label' => 'Messaging evidence recorded',
                'done' => $operational,
                'missing' => 'Messaging for this platform is not verified with inbound/outbound evidence.',
            ],
        ];
    }

    private static function summary(
        PlatformIdentifier $platform,
        string $state,
        bool $oauthReady,
    ): string {
        return match ($state) {
            self::CONNECTED => 'Messaging evidence has been recorded for this platform.',
            self::CONNECTING => 'Authorization with Meta was started. Finish the Meta dialog or cancel and retry.',
            self::VERIFICATION_REQUIRED => 'Authorization and asset binding succeeded. Webhook readiness and messaging evidence are still incomplete.',
            self::REAUTHORIZATION_REQUIRED => 'Stored credentials expired or were revoked. Reconnect without losing history.',
            self::ATTENTION_REQUIRED => 'Credentials, webhook, or message delivery needs your attention.',
            self::NEEDS_SETUP => $oauthReady
                ? 'Setup is incomplete for '.$platform->label().'.'
                : ($platform === PlatformIdentifier::WhatsappBusiness
                    ? 'Setup is incomplete. Use manual WhatsApp connection or ask an operator to enable OAuth.'
                    : 'Sellora cannot complete '.$platform->label().' authorization from this screen until OAuth is enabled. Nothing is falsely marked connected.'),
            default => 'No account is connected yet.',
        };
    }

    /**
     * @return array{label: string, variant: string, anchor: ?string}
     */
    private static function primaryAction(PlatformIdentifier $platform, string $state, bool $oauthReady): array
    {
        if ($platform !== PlatformIdentifier::WhatsappBusiness && ! $oauthReady && $state !== self::VERIFICATION_REQUIRED && $state !== self::CONNECTED && $state !== self::REAUTHORIZATION_REQUIRED && $state !== self::ATTENTION_REQUIRED) {
            return ['label' => 'View setup status', 'variant' => 'secondary', 'anchor' => null];
        }

        return match ($state) {
            self::CONNECTED => [
                'label' => $platform === PlatformIdentifier::WhatsappBusiness
                    ? 'Connect another number'
                    : ($platform === PlatformIdentifier::FacebookMessenger
                        ? 'Connect another Page'
                        : 'Connect another account'),
                'variant' => 'secondary',
                'anchor' => 'authorize',
            ],
            self::CONNECTING => ['label' => 'Continue setup', 'variant' => 'primary', 'anchor' => 'authorize'],
            self::VERIFICATION_REQUIRED => ['label' => 'Verify connection', 'variant' => 'primary', 'anchor' => 'verify'],
            self::REAUTHORIZATION_REQUIRED => ['label' => 'Reauthorize', 'variant' => 'primary', 'anchor' => 'authorize'],
            self::ATTENTION_REQUIRED => ['label' => 'Fix issues', 'variant' => 'primary', 'anchor' => 'connection'],
            default => $platform === PlatformIdentifier::WhatsappBusiness
                ? ['label' => 'Connect WhatsApp', 'variant' => 'primary', 'anchor' => null]
                : ['label' => 'Connect '.$platform->label(), 'variant' => 'primary', 'anchor' => 'authorize'],
        };
    }
}

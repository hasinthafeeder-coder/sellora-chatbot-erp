<?php

namespace App\Domain\Chatbot\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphClient;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphException;
use App\Domain\Chatbot\Models\PlatformConnection;
use InvalidArgumentException;
use Throwable;

/**
 * Installs or removes the Meta app on a Facebook Page for Messenger / Instagram.
 *
 * Instagram webhook fields are configured on the Meta App Dashboard. The Page
 * must still install the app through subscribed_apps before events are delivered.
 *
 * @see https://developers.facebook.com/docs/graph-api/reference/page/subscribed_apps/
 */
class PageWebhookSubscriptionService
{
    public function __construct(
        private readonly MetaGraphClient $graph,
    ) {}

    /**
     * @return array{subscribed: bool, note: ?string}
     */
    public function subscribe(PlatformConnection $connection): array
    {
        $pageId = $this->pageId($connection);
        $token = $this->pageToken($connection);

        if ($pageId === '' || $token === '') {
            return [
                'subscribed' => false,
                'note' => 'Page webhook subscription needs a Page ID and Page access token.',
            ];
        }

        try {
            $this->graph->post($pageId.'/subscribed_apps', $token, [], [
                'subscribed_fields' => $this->subscribedFields($connection, includeLeadgen: true),
            ]);

            return ['subscribed' => true, 'note' => null];
        } catch (MetaGraphException $e) {
            try {
                $this->graph->post($pageId.'/subscribed_apps', $token, [], [
                    'subscribed_fields' => $this->subscribedFields($connection, includeLeadgen: false),
                ]);

                return [
                    'subscribed' => true,
                    'note' => $this->safeMessage(
                        'Page messaging subscription succeeded. Instant Form leadgen subscription did not: '.$e->getMessage()
                    ),
                ];
            } catch (MetaGraphException $retry) {
                return [
                    'subscribed' => false,
                    'note' => $this->safeMessage(
                        'Page webhook subscription failed: '.$retry->getMessage()
                        .' Confirm the Sellora callback URL, verify token, and Page messaging fields in Meta, then verify the connection again.'
                    ),
                ];
            }
        } catch (Throwable) {
            return [
                'subscribed' => false,
                'note' => 'Page webhook subscription failed due to an unexpected error. Subscribe the Page in Meta if inbound messages do not arrive.',
            ];
        }
    }

    /**
     * @return array{attempted: bool, unsubscribed: bool, note: ?string}
     */
    public function unsubscribeIfUnused(PlatformConnection $connection, Business $business): array
    {
        if ((int) $connection->business_id !== (int) $business->id) {
            throw new InvalidArgumentException('Platform connection does not belong to this business.');
        }

        if (! $this->isPageMessaging($connection)) {
            return ['attempted' => false, 'unsubscribed' => false, 'note' => null];
        }

        $pageId = $this->pageId($connection);
        $token = $this->pageToken($connection);

        if ($pageId === '' || $token === '') {
            return ['attempted' => false, 'unsubscribed' => false, 'note' => null];
        }

        if ($this->pageStillNeeded($connection, $pageId)) {
            return [
                'attempted' => false,
                'unsubscribed' => false,
                'note' => 'The Page webhook subscription was kept because another Messenger or Instagram connection still uses this Page.',
            ];
        }

        try {
            $this->graph->delete($pageId.'/subscribed_apps', $token);

            return ['attempted' => true, 'unsubscribed' => true, 'note' => null];
        } catch (MetaGraphException $e) {
            return [
                'attempted' => true,
                'unsubscribed' => false,
                'note' => $this->safeMessage(
                    'Meta Page webhook unsubscribe did not complete: '.$e->getMessage()
                ),
            ];
        } catch (Throwable) {
            return [
                'attempted' => true,
                'unsubscribed' => false,
                'note' => 'Meta Page webhook unsubscribe did not complete due to an unexpected error.',
            ];
        }
    }

    public function pageId(PlatformConnection $connection): string
    {
        $credentials = is_array($connection->credentials) ? $connection->credentials : [];
        $fromCredentials = trim((string) ($credentials['page_id'] ?? ''));
        if ($fromCredentials !== '') {
            return $fromCredentials;
        }

        $fromMetadata = trim((string) data_get($connection->provider_metadata, 'page_id', ''));
        if ($fromMetadata !== '') {
            return $fromMetadata;
        }

        if ($connection->platform === PlatformIdentifier::FacebookMessenger) {
            return trim((string) ($connection->external_account_id ?? ''));
        }

        return '';
    }

    private function pageToken(PlatformConnection $connection): string
    {
        $credentials = is_array($connection->credentials) ? $connection->credentials : [];

        return trim((string) ($credentials['page_access_token'] ?? $credentials['access_token'] ?? ''));
    }

    private function subscribedFields(PlatformConnection $connection, bool $includeLeadgen = true): string
    {
        if ($connection->platform === PlatformIdentifier::Instagram) {
            // Instagram webhook fields cannot be set with subscribed_fields.
            // Installing the app on the linked Page is still required.
            // leadgen is a Page field and is included so Instant Form ads on the
            // linked Page can be stored for this tenant.
            return $includeLeadgen ? 'messages,leadgen' : 'messages';
        }

        $fields = 'messages,message_echoes,message_deliveries,message_reads,messaging_referrals,messaging_postbacks';

        return $includeLeadgen ? $fields.',leadgen' : $fields;
    }

    private function pageStillNeeded(PlatformConnection $connection, string $pageId): bool
    {
        return PlatformConnection::query()
            ->whereKeyNot($connection->id)
            ->whereIn('platform', [
                PlatformIdentifier::FacebookMessenger->value,
                PlatformIdentifier::Instagram->value,
            ])
            ->whereNull('disconnected_at')
            ->where('status', '!=', PlatformConnectionStatus::Disconnected->value)
            ->where(function ($query) use ($pageId): void {
                $query->where(function ($messenger) use ($pageId): void {
                    $messenger->where('platform', PlatformIdentifier::FacebookMessenger->value)
                        ->where('external_account_id', $pageId);
                })->orWhere('provider_metadata->page_id', $pageId);
            })
            ->exists();
    }

    private function isPageMessaging(PlatformConnection $connection): bool
    {
        return in_array($connection->platform, [
            PlatformIdentifier::FacebookMessenger,
            PlatformIdentifier::Instagram,
        ], true);
    }

    private function safeMessage(string $message): string
    {
        $message = preg_replace('/\bEAAG[A-Za-z0-9]+/', '[redacted-token]', $message) ?? $message;
        $message = preg_replace('/access_token=[^&\s]+/i', 'access_token=[redacted]', $message) ?? $message;

        return mb_substr($message, 0, 300);
    }
}

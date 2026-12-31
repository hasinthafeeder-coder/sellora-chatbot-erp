<?php

namespace App\Domain\Chatbot\Integrations\Meta\PageMessaging;

use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\PlatformConnection;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * Messenger Platform / Instagram Page Messaging Send API client.
 *
 * POST /{PAGE_ID}/messages with a Page access token from platform_connections.
 *
 * @see https://developers.facebook.com/docs/messenger-platform/send-messages
 */
class MetaPageMessagingApiClient
{
    /**
     * @return array{provider_message_id: string, recipient_id: ?string}
     */
    public function sendText(PlatformConnection $connection, string $recipientId, string $body): array
    {
        $recipientId = trim($recipientId);
        $body = trim($body);

        if ($recipientId === '') {
            throw new InvalidArgumentException('Page messaging recipient id is required.');
        }

        if ($body === '') {
            throw new InvalidArgumentException('Page messaging text body cannot be empty.');
        }

        [$pageId, $accessToken] = $this->credentials($connection);
        $version = (string) config('meta.graph_version', 'v21.0');
        $timeout = max(5, (int) config('meta.http_timeout', 20));

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->withToken($accessToken)
                ->post("https://graph.facebook.com/{$version}/{$pageId}/messages", [
                    'recipient' => ['id' => $recipientId],
                    'messaging_type' => 'RESPONSE',
                    'message' => ['text' => $body],
                ]);
        } catch (ConnectionException $e) {
            throw new MetaPageMessagingApiException(
                'Meta Page Messaging network error.',
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new MetaPageMessagingApiException(
                'Meta Page Messaging request failed: '.$e->getMessage(),
                previous: $e,
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            $json = [];
        }

        if (! $response->successful()) {
            $message = (string) (data_get($json, 'error.message') ?? 'Meta Page Messaging HTTP '.$response->status());

            throw new MetaPageMessagingApiException($message, httpStatus: $response->status(), payload: $json);
        }

        $providerMessageId = data_get($json, 'message_id');
        if (! is_string($providerMessageId) || trim($providerMessageId) === '') {
            throw new MetaPageMessagingApiException(
                'Meta Page Messaging response missing message_id.',
                httpStatus: $response->status(),
                payload: $json,
            );
        }

        $recipient = data_get($json, 'recipient_id');

        return [
            'provider_message_id' => $providerMessageId,
            'recipient_id' => is_string($recipient) ? $recipient : null,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function credentials(PlatformConnection $connection): array
    {
        if (! $connection->allowsOutboundDispatch()) {
            throw new RuntimeException('Platform connection cannot send outbound Page messages.');
        }

        $credentials = is_array($connection->credentials) ? $connection->credentials : [];
        $accessToken = trim((string) ($credentials['page_access_token'] ?? $credentials['access_token'] ?? ''));
        $pageId = trim((string) ($credentials['page_id'] ?? data_get($connection->provider_metadata, 'page_id', '')));

        // Messenger stores the Page ID as the connection account. Instagram stores the
        // Instagram professional account ID there, so send must use the linked Page ID.
        if ($pageId === '' && $connection->platform === PlatformIdentifier::FacebookMessenger) {
            $pageId = trim((string) ($connection->external_account_id ?? ''));
        }

        if ($pageId === '' || $accessToken === '') {
            throw new RuntimeException('Page messaging credentials are incomplete.');
        }

        return [$pageId, $accessToken];
    }
}

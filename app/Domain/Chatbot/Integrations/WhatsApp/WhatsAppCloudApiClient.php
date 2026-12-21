<?php

namespace App\Domain\Chatbot\Integrations\WhatsApp;

use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Media\Contracts\ProviderMediaDownloaderInterface;
use App\Domain\Media\Data\StoredMediaAsset;
use App\Domain\Media\Exceptions\MediaException;
use App\Domain\Media\Services\InboundMediaStorageService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use InvalidArgumentException;
use Throwable;

/**
 * Official WhatsApp Cloud API Messages client.
 *
 * POST /{PHONE_NUMBER_ID}/messages — Graph version from config/meta.php.
 * Credentials are read from the encrypted platform_connections row only.
 */
class WhatsAppCloudApiClient implements ProviderMediaDownloaderInterface
{
    public function __construct(
        private readonly InboundMediaStorageService $inboundMediaStorage,
    ) {}

    /**
     * @return array{provider_message_id: string, contacts: array<int, mixed>}
     */
    public function sendText(PlatformConnection $connection, string $to, string $body): array
    {
        $to = $this->normalizeRecipient($to);
        $body = trim($body);

        if ($body === '') {
            throw new InvalidArgumentException('WhatsApp text body cannot be empty.');
        }

        return $this->send($connection, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'text',
            'text' => [
                'preview_url' => false,
                'body' => $body,
            ],
        ]);
    }

    /**
     * Send a pre-approved template. Name must be configured — never invented.
     *
     * @param  array<int, array<string, mixed>>  $components
     * @return array{provider_message_id: string, contacts: array<int, mixed>}
     */
    public function sendTemplate(
        PlatformConnection $connection,
        string $to,
        string $templateName,
        string $languageCode,
        array $components = [],
    ): array {
        $to = $this->normalizeRecipient($to);
        $templateName = trim($templateName);
        $languageCode = trim($languageCode);

        if ($templateName === '' || $languageCode === '') {
            throw new InvalidArgumentException('Template name and language are required.');
        }

        $template = [
            'name' => $templateName,
            'language' => ['code' => $languageCode],
        ];

        if ($components !== []) {
            $template['components'] = $components;
        }

        return $this->send($connection, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'template',
            'template' => $template,
        ]);
    }

    /**
     * Send an image by WhatsApp media id (uploaded via uploadMedia) with optional caption.
     *
     * @return array{provider_message_id: string, contacts: array<int, mixed>}
     */
    public function sendImage(
        PlatformConnection $connection,
        string $to,
        string $mediaId,
        ?string $caption = null,
    ): array {
        $to = $this->normalizeRecipient($to);
        $mediaId = trim($mediaId);

        if ($mediaId === '') {
            throw new InvalidArgumentException('WhatsApp image media id is required.');
        }

        $image = ['id' => $mediaId];
        if ($caption !== null && trim($caption) !== '') {
            $image['caption'] = mb_substr(trim($caption), 0, 1024);
        }

        return $this->send($connection, [
            'messaging_product' => 'whatsapp',
            'recipient_type' => 'individual',
            'to' => $to,
            'type' => 'image',
            'image' => $image,
        ]);
    }

    /**
     * Upload binary media to WhatsApp Cloud API. Returns provider media id.
     */
    public function uploadMedia(
        PlatformConnection $connection,
        string $bytes,
        string $mimeType,
        string $filename,
    ): string {
        [$phoneNumberId, $accessToken] = $this->credentials($connection);
        $version = (string) config('meta.graph_version', 'v21.0');
        $timeout = max(5, (int) config('meta.http_timeout', 20));

        try {
            $response = Http::acceptJson()
                ->timeout($timeout)
                ->withToken($accessToken)
                ->attach('file', $bytes, $filename, ['Content-Type' => $mimeType])
                ->post("https://graph.facebook.com/{$version}/{$phoneNumberId}/media", [
                    'messaging_product' => 'whatsapp',
                    'type' => $mimeType,
                ]);
        } catch (ConnectionException $e) {
            throw new WhatsAppApiException(
                'WhatsApp media upload network error.',
                retryable: true,
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new WhatsAppApiException(
                'WhatsApp media upload failed.',
                retryable: true,
                previous: $e,
            );
        }

        if ($response->failed()) {
            throw new WhatsAppApiException(
                'WhatsApp media upload rejected (HTTP '.$response->status().').',
                retryable: $response->serverError() || $response->status() === 429,
                httpStatus: $response->status(),
            );
        }

        $mediaId = data_get($response->json(), 'id');
        if (! is_string($mediaId) || $mediaId === '') {
            throw new WhatsAppApiException(
                'WhatsApp media upload returned no media id.',
                retryable: false,
                httpStatus: $response->status(),
            );
        }

        return $mediaId;
    }

    public function downloadInboundMedia(
        PlatformConnection $connection,
        string $providerMediaId,
        string $expectedKind,
    ): StoredMediaAsset {
        $providerMediaId = trim($providerMediaId);
        if ($providerMediaId === '') {
            throw MediaException::malformed();
        }

        if (! $connection->isSuccessfullyConnected()) {
            throw MediaException::unauthorized();
        }

        $credentials = $connection->credentials;
        if (! is_array($credentials)) {
            throw MediaException::unauthorized();
        }

        $accessToken = (string) ($credentials['access_token'] ?? '');
        if ($accessToken === '') {
            throw MediaException::unauthorized();
        }

        $version = (string) config('meta.graph_version', 'v21.0');
        $timeout = max(5, (int) config('meta.http_timeout', 20));

        try {
            $metaResponse = Http::acceptJson()
                ->timeout($timeout)
                ->withToken($accessToken)
                ->get("https://graph.facebook.com/{$version}/{$providerMediaId}");
        } catch (Throwable $e) {
            throw MediaException::unavailable('Provider media metadata request failed.');
        }

        if ($metaResponse->status() === 404) {
            throw MediaException::expired();
        }

        if ($metaResponse->failed()) {
            throw MediaException::unavailable('Provider media metadata unavailable.');
        }

        $mime = $this->inboundMediaStorage->normalizeMimeType(
            (string) data_get($metaResponse->json(), 'mime_type', ''),
        );
        $url = (string) data_get($metaResponse->json(), 'url', '');

        if ($url === '' || ! str_starts_with($url, 'https://')) {
            throw MediaException::malformed();
        }

        // Never follow arbitrary customer URLs — only Graph CDN URLs from authenticated metadata.
        if (! str_contains($url, 'fbcdn.net') && ! str_contains($url, 'facebook.com')) {
            throw MediaException::unauthorized();
        }

        $this->inboundMediaStorage->assertMimeAndSize($mime, 1, $expectedKind);

        try {
            $binaryResponse = Http::withToken($accessToken)
                ->timeout($timeout)
                ->withHeaders(['Accept' => $mime !== '' ? $mime : '*/*'])
                ->get($url);
        } catch (Throwable) {
            throw MediaException::unavailable('Provider media binary download failed.');
        }

        if ($binaryResponse->failed()) {
            throw MediaException::unavailable('Provider media binary download rejected.');
        }

        $bytes = $binaryResponse->body();
        $this->inboundMediaStorage->assertMimeAndSize($mime, strlen($bytes), $expectedKind);

        return $this->inboundMediaStorage->storeDownloaded([
            'business_id' => (int) $connection->business_id,
            'platform_connection_id' => (int) $connection->id,
            'provider_media_id' => $providerMediaId,
            'mime' => $mime,
            'bytes' => $bytes,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{provider_message_id: string, contacts: array<int, mixed>}
     */
    private function send(PlatformConnection $connection, array $payload): array
    {
        [$phoneNumberId, $accessToken] = $this->credentials($connection);
        $version = (string) config('meta.graph_version', 'v21.0');
        $timeout = max(5, (int) config('meta.http_timeout', 20));

        try {
            $response = Http::acceptJson()
                ->asJson()
                ->timeout($timeout)
                ->withToken($accessToken)
                ->post("https://graph.facebook.com/{$version}/{$phoneNumberId}/messages", $payload);
        } catch (ConnectionException $e) {
            throw new WhatsAppApiException(
                'WhatsApp Cloud API network error.',
                retryable: true,
                previous: $e,
            );
        } catch (Throwable $e) {
            throw new WhatsAppApiException(
                'WhatsApp Cloud API request failed.',
                retryable: true,
                previous: $e,
            );
        }

        if ($response->status() === 429 || $response->serverError()) {
            throw new WhatsAppApiException(
                'WhatsApp Cloud API temporarily unavailable (HTTP '.$response->status().').',
                retryable: true,
                httpStatus: $response->status(),
            );
        }

        if ($response->clientError()) {
            $code = (int) data_get($response->json(), 'error.code', $response->status());
            $message = (string) data_get($response->json(), 'error.message', 'Client error');

            throw new WhatsAppApiException(
                'WhatsApp Cloud API rejected the send: '.$this->redact($message),
                retryable: false,
                httpStatus: $response->status(),
                providerErrorCode: $code,
            );
        }

        if ($response->failed()) {
            throw new WhatsAppApiException(
                'WhatsApp Cloud API send failed (HTTP '.$response->status().').',
                retryable: true,
                httpStatus: $response->status(),
            );
        }

        $json = $response->json();
        if (! is_array($json)) {
            throw new WhatsAppApiException('WhatsApp Cloud API returned malformed JSON.', retryable: false);
        }

        $providerMessageId = data_get($json, 'messages.0.id');
        if (! is_string($providerMessageId) || $providerMessageId === '') {
            throw new WhatsAppApiException(
                'WhatsApp Cloud API accepted HTTP but returned no message id.',
                retryable: false,
                httpStatus: $response->status(),
            );
        }

        return [
            'provider_message_id' => $providerMessageId,
            'contacts' => is_array($json['contacts'] ?? null) ? $json['contacts'] : [],
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function credentials(PlatformConnection $connection): array
    {
        if (! $connection->allowsOutboundDispatch()) {
            throw new WhatsAppApiException(
                'Platform connection cannot send outbound WhatsApp messages.',
                retryable: false,
            );
        }

        $credentials = $connection->credentials;
        if (! is_array($credentials)) {
            throw new WhatsAppApiException('Platform connection credentials are missing.', retryable: false);
        }

        $accessToken = (string) ($credentials['access_token'] ?? '');
        $phoneNumberId = (string) ($credentials['phone_number_id'] ?? $connection->external_account_id ?? '');

        if ($accessToken === '' || $phoneNumberId === '') {
            throw new WhatsAppApiException(
                'WhatsApp access token or phone number id is missing on the connection.',
                retryable: false,
            );
        }

        return [$phoneNumberId, $accessToken];
    }

    private function normalizeRecipient(string $to): string
    {
        $to = trim($to);
        if ($to === '') {
            throw new InvalidArgumentException('WhatsApp recipient is required.');
        }

        // Keep digits and leading +; Cloud API accepts + and country code.
        $normalized = preg_replace('/[^\d+]/', '', $to) ?? $to;

        return ltrim($normalized, '+') === '' ? $to : $normalized;
    }

    private function redact(string $message): string
    {
        $message = preg_replace('/\bEAAG[A-Za-z0-9]+/', '[redacted-token]', $message) ?? $message;
        $message = preg_replace('/access_token=[^&\s]+/i', 'access_token=[redacted]', $message) ?? $message;

        return mb_substr($message, 0, 300);
    }
}

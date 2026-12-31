<?php

namespace App\Domain\Attribution\Services;

use App\Domain\Attribution\Models\MetaPageLead;
use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphClient;
use App\Domain\Chatbot\Integrations\Meta\MetaGraphException;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Orders\Models\Order;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Ingests Instant Form leadgen webhooks, retrieves lead fields, and matches
 * them to conversations inside the same business only.
 */
class MetaPageLeadService
{
    public function __construct(
        private readonly MetaGraphClient $graph,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function processWebhook(PlatformConnection $connection, array $payload): void
    {
        if ((int) $connection->business_id <= 0) {
            return;
        }

        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $pageId = trim((string) ($entry['id'] ?? ''));
            if ($pageId === '' || ! $this->connectionOwnsPage($connection, $pageId)) {
                Log::warning('meta_page_lead_page_mismatch', [
                    'platform_connection_id' => $connection->id,
                    'business_id' => $connection->business_id,
                    'page_id' => $pageId !== '' ? $pageId : null,
                ]);

                continue;
            }

            foreach ($entry['changes'] ?? [] as $change) {
                if (! is_array($change) || ($change['field'] ?? null) !== 'leadgen') {
                    continue;
                }

                $value = is_array($change['value'] ?? null) ? $change['value'] : [];
                $this->ingestLead($connection, $pageId, $value);
            }
        }
    }

    public function resolveConnectionForPage(string $pageId): ?PlatformConnection
    {
        $pageId = trim($pageId);
        if ($pageId === '') {
            return null;
        }

        $messenger = PlatformConnection::query()
            ->where('platform', PlatformIdentifier::FacebookMessenger->value)
            ->where('external_account_id', $pageId)
            ->whereNull('disconnected_at')
            ->where('status', '!=', 'disconnected')
            ->orderByDesc('id')
            ->first();

        if ($messenger !== null) {
            return $messenger;
        }

        $instagramMatches = PlatformConnection::query()
            ->where('platform', PlatformIdentifier::Instagram->value)
            ->whereNull('disconnected_at')
            ->where('status', '!=', 'disconnected')
            ->where('provider_metadata->page_id', $pageId)
            ->orderByDesc('id')
            ->get();

        $businessIds = $instagramMatches->pluck('business_id')->unique()->values();
        if ($businessIds->count() !== 1) {
            if ($businessIds->count() > 1) {
                Log::warning('meta_page_lead_page_claimed_by_multiple_businesses', [
                    'page_id' => $pageId,
                ]);
            }

            return null;
        }

        return $instagramMatches->first();
    }

    public function payloadHasLeadgen(array $payload): bool
    {
        foreach ($payload['entry'] ?? [] as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            foreach ($entry['changes'] ?? [] as $change) {
                if (is_array($change) && ($change['field'] ?? null) === 'leadgen') {
                    return true;
                }
            }
        }

        return false;
    }

    public function attachMatchingLeadsToConversation(Conversation $conversation, ?string $extraPhone = null): void
    {
        $phones = array_filter([
            $conversation->customer_phone,
            $extraPhone,
        ], fn ($phone): bool => is_string($phone) && trim($phone) !== '');

        if ($phones === []) {
            return;
        }

        $business = Business::query()->find($conversation->business_id);
        if ($business === null) {
            return;
        }

        foreach ($phones as $phone) {
            $lead = $this->findLeadForPhone($business, $phone);
            if ($lead === null) {
                continue;
            }

            app(ConversationAttributionService::class)->attachLead($conversation, $lead);

            return;
        }
    }

    public function attachMatchingLeadsToOrderPhone(Business $business, Order $order): void
    {
        if ((int) $order->business_id !== (int) $business->id || blank($order->customer_phone)) {
            return;
        }

        $lead = $this->findLeadForPhone($business, (string) $order->customer_phone);
        if ($lead === null || $lead->conversation_id === null) {
            return;
        }

        $conversation = Conversation::query()
            ->where('business_id', $business->id)
            ->whereKey($lead->conversation_id)
            ->first();

        if ($conversation !== null) {
            app(ConversationAttributionService::class)->attachLead($conversation, $lead);
        }
    }

    public function findLeadForPhone(Business $business, string $phone): ?MetaPageLead
    {
        $needle = $this->phoneDigits($phone);
        if ($needle === '') {
            return null;
        }

        $leads = MetaPageLead::query()
            ->where('business_id', $business->id)
            ->whereNotNull('phone')
            ->orderBy('id')
            ->get();

        foreach ($leads as $lead) {
            if ($this->phonesMatch($needle, $this->phoneDigits((string) $lead->phone))) {
                return $lead;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function ingestLead(PlatformConnection $connection, string $pageId, array $value): void
    {
        $leadgenId = trim((string) ($value['leadgen_id'] ?? ''));
        if ($leadgenId === '') {
            return;
        }

        $lead = MetaPageLead::query()->firstOrCreate(
            [
                'business_id' => $connection->business_id,
                'leadgen_id' => $leadgenId,
            ],
            [
                'page_id' => $pageId,
                'form_id' => isset($value['form_id']) ? (string) $value['form_id'] : null,
                'ad_id' => isset($value['ad_id']) ? (string) $value['ad_id'] : null,
                'adgroup_id' => isset($value['adgroup_id']) ? (string) $value['adgroup_id'] : null,
                'lead_created_at' => $this->leadCreatedAt($value['created_time'] ?? null),
                'raw_webhook' => $value,
                'retrieval_status' => 'pending',
            ],
        );

        if ($lead->retrieval_status !== 'retrieved') {
            $this->retrieveLead($connection, $lead);
        }

        $this->matchLeadToConversations($lead->fresh() ?? $lead);
    }

    private function retrieveLead(PlatformConnection $connection, MetaPageLead $lead): void
    {
        $token = $this->pageToken($connection);
        if ($token === '') {
            $lead->forceFill(['retrieval_status' => 'failed'])->save();

            return;
        }

        try {
            $payload = $this->graph->get($lead->leadgen_id, $token, [
                'fields' => 'created_time,id,ad_id,form_id,field_data',
            ]);
        } catch (MetaGraphException $e) {
            Log::warning('meta_page_lead_retrieve_failed', [
                'business_id' => $lead->business_id,
                'leadgen_id' => $lead->leadgen_id,
                'error' => mb_substr($e->getMessage(), 0, 200),
            ]);
            $lead->forceFill(['retrieval_status' => 'failed'])->save();

            return;
        } catch (Throwable) {
            $lead->forceFill(['retrieval_status' => 'failed'])->save();

            return;
        }

        $fields = $this->fieldMap(is_array($payload['field_data'] ?? null) ? $payload['field_data'] : []);
        $fullName = $fields['full_name'] ?? trim(($fields['first_name'] ?? '').' '.($fields['last_name'] ?? ''));

        $lead->forceFill([
            'ad_id' => $lead->ad_id ?? (isset($payload['ad_id']) ? (string) $payload['ad_id'] : null),
            'form_id' => $lead->form_id ?? (isset($payload['form_id']) ? (string) $payload['form_id'] : null),
            'full_name' => $fullName !== '' ? mb_substr($fullName, 0, 191) : null,
            'phone' => isset($fields['phone_number']) ? mb_substr($fields['phone_number'], 0, 64) : ($fields['phone'] ?? null),
            'email' => isset($fields['email']) ? mb_substr($fields['email'], 0, 191) : null,
            'raw_lead' => $payload,
            'retrieval_status' => 'retrieved',
        ])->save();
    }

    private function matchLeadToConversations(MetaPageLead $lead): void
    {
        if (blank($lead->phone)) {
            return;
        }

        $needle = $this->phoneDigits((string) $lead->phone);
        $conversations = Conversation::query()
            ->where('business_id', $lead->business_id)
            ->whereNotNull('customer_phone')
            ->orderBy('id')
            ->get();

        foreach ($conversations as $conversation) {
            if (! $this->phonesMatch($needle, $this->phoneDigits((string) $conversation->customer_phone))) {
                continue;
            }

            app(ConversationAttributionService::class)->attachLead($conversation, $lead);
            break;
        }
    }

    private function connectionOwnsPage(PlatformConnection $connection, string $pageId): bool
    {
        if ($connection->platform === PlatformIdentifier::FacebookMessenger
            && (string) $connection->external_account_id === $pageId) {
            return true;
        }

        $metadataPageId = trim((string) data_get($connection->provider_metadata, 'page_id', ''));
        $credentialPageId = trim((string) data_get($connection->credentials, 'page_id', ''));

        return $metadataPageId === $pageId || $credentialPageId === $pageId;
    }

    private function pageToken(PlatformConnection $connection): string
    {
        $credentials = is_array($connection->credentials) ? $connection->credentials : [];

        return trim((string) ($credentials['page_access_token'] ?? $credentials['access_token'] ?? ''));
    }

    /**
     * @param  list<mixed>  $fieldData
     * @return array<string, string>
     */
    private function fieldMap(array $fieldData): array
    {
        $mapped = [];
        foreach ($fieldData as $field) {
            if (! is_array($field)) {
                continue;
            }
            $name = strtolower(trim((string) ($field['name'] ?? '')));
            $value = $field['values'][0] ?? null;
            if ($name === '' || ! is_scalar($value)) {
                continue;
            }
            $mapped[$name] = trim((string) $value);
        }

        return $mapped;
    }

    private function leadCreatedAt(mixed $createdTime): ?CarbonImmutable
    {
        if (is_numeric($createdTime)) {
            return CarbonImmutable::createFromTimestamp((int) $createdTime);
        }

        return null;
    }

    private function phoneDigits(string $phone): string
    {
        return preg_replace('/\D+/', '', $phone) ?? '';
    }

    private function phonesMatch(string $left, string $right): bool
    {
        if ($left === '' || $right === '') {
            return false;
        }

        if ($left === $right) {
            return true;
        }

        return strlen($left) >= 9
            && strlen($right) >= 9
            && substr($left, -9) === substr($right, -9);
    }
}

<?php

namespace App\Domain\Chatbot\Integrations\Services;

use App\Domain\Chatbot\Enums\PlatformIdentifier;

/**
 * Splits one Meta webhook delivery into one payload per receiving account.
 *
 * Meta may batch changes from different accounts of the same object type into a
 * single delivery, so a payload must never be attributed to one tenant as a whole.
 * WhatsApp is keyed per change (one WABA entry can hold several phone numbers);
 * Messenger and Instagram are keyed per entry.
 */
class MetaWebhookAccountSplitter
{
    /**
     * Parts without a recognisable account id are grouped under a null account.
     *
     * @param  array<string, mixed>  $payload
     * @return non-empty-list<array{account_id: ?string, payload: array<string, mixed>}>
     */
    public function split(PlatformIdentifier $platform, array $payload): array
    {
        $entries = is_array($payload['entry'] ?? null) ? $payload['entry'] : [];
        $parts = [];

        foreach ($entries as $entryIndex => $entry) {
            if (! is_array($entry)) {
                continue;
            }

            if ($platform !== PlatformIdentifier::WhatsappBusiness) {
                $this->addEntry($parts, self::entryAccountId($entry), $entryIndex, $entry);

                continue;
            }

            $changes = is_array($entry['changes'] ?? null) ? $entry['changes'] : [];
            if ($changes === []) {
                $this->addEntry($parts, null, $entryIndex, $entry);

                continue;
            }

            foreach ($changes as $change) {
                if (! is_array($change)) {
                    continue;
                }

                $accountId = self::changeAccountId($change);
                $this->addEntry($parts, $accountId, $entryIndex, array_merge($entry, ['changes' => []]));
                $parts[$this->partKey($accountId)]['entries'][$entryIndex]['changes'][] = $change;
            }
        }

        if ($parts === []) {
            return [['account_id' => null, 'payload' => $payload]];
        }

        return array_values(array_map(
            fn (array $part): array => [
                'account_id' => $part['account_id'],
                'payload' => array_merge($payload, ['entry' => array_values($part['entries'])]),
            ],
            $parts,
        ));
    }

    /**
     * WhatsApp: the business phone number id that received the change.
     *
     * @param  array<string, mixed>  $change
     */
    public static function changeAccountId(array $change): ?string
    {
        return self::normalizeId(data_get($change, 'value.metadata.phone_number_id'));
    }

    /**
     * Messenger / Instagram: the Page or Instagram professional account id.
     *
     * @param  array<string, mixed>  $entry
     */
    public static function entryAccountId(array $entry): ?string
    {
        return self::normalizeId($entry['id'] ?? null);
    }

    private static function normalizeId(mixed $id): ?string
    {
        if (! is_string($id) && ! is_int($id)) {
            return null;
        }

        $id = trim((string) $id);

        return $id === '' ? null : $id;
    }

    /**
     * @param  array<string, array{account_id: ?string, entries: array<int|string, array<string, mixed>>}>  $parts
     * @param  array<string, mixed>  $entry
     */
    private function addEntry(array &$parts, ?string $accountId, int|string $entryIndex, array $entry): void
    {
        $key = $this->partKey($accountId);
        $parts[$key] ??= ['account_id' => $accountId, 'entries' => []];
        $parts[$key]['entries'][$entryIndex] ??= $entry;
    }

    /**
     * Prefixed so numeric ids stay string keys and never clash with the null group.
     */
    private function partKey(?string $accountId): string
    {
        return $accountId === null ? 'unknown' : 'account:'.$accountId;
    }
}

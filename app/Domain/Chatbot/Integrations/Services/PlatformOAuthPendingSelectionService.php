<?php

namespace App\Domain\Chatbot\Integrations\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\PlatformOAuthPendingSelection;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Single-use encrypted pending Page / Instagram asset selection after OAuth.
 */
class PlatformOAuthPendingSelectionService
{
    /**
     * @param  array{
     *     pages: list<array<string, mixed>>,
     *     user_access_token?: string|null,
     *     expires_in?: int|null,
     *     scopes?: list<string>,
     *     meta_user_id?: string|null
     * }  $assets
     */
    public function issue(
        Business $business,
        User $user,
        PlatformIdentifier $platform,
        array $assets,
    ): PlatformOAuthPendingSelection {
        $ttl = max(60, (int) config('meta.oauth_state_ttl_seconds', 600));
        $metaUserId = trim((string) ($assets['meta_user_id'] ?? ''));

        return PlatformOAuthPendingSelection::query()->create([
            'selection_token' => (string) Str::uuid(),
            'business_id' => $business->id,
            'user_id' => $user->id,
            'meta_user_id' => $metaUserId !== '' ? $metaUserId : null,
            'platform' => $platform,
            'assets' => $assets,
            'expires_at' => now()->addSeconds($ttl),
        ]);
    }

    public function consume(
        string $selectionToken,
        Business $business,
        User $user,
        PlatformIdentifier $platform,
    ): PlatformOAuthPendingSelection {
        return DB::transaction(function () use ($selectionToken, $business, $user, $platform): PlatformOAuthPendingSelection {
            /** @var PlatformOAuthPendingSelection|null $row */
            $row = PlatformOAuthPendingSelection::query()
                ->where('selection_token', $selectionToken)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw new InvalidArgumentException('Asset selection session is invalid.');
            }

            if ($row->consumed_at !== null) {
                throw new InvalidArgumentException('Asset selection session has already been used.');
            }

            if ($row->expires_at === null || $row->expires_at->isPast()) {
                throw new InvalidArgumentException('Asset selection session has expired. Restart authorization.');
            }

            if ($row->platform !== $platform) {
                throw new InvalidArgumentException('Asset selection platform mismatch.');
            }

            if ((int) $row->business_id !== (int) $business->id || (int) $row->user_id !== (int) $user->id) {
                throw new InvalidArgumentException('Asset selection does not belong to this business session.');
            }

            $row->consumed_at = now();
            $row->save();

            return $row->refresh();
        });
    }

    /**
     * Safe page list for UI (no tokens).
     *
     * @return list<array{id: string, name: string, category: ?string, instagram_id: ?string, instagram_username: ?string}>
     */
    public function publicPages(PlatformOAuthPendingSelection $pending): array
    {
        $pages = data_get($pending->assets, 'pages', []);
        if (! is_array($pages)) {
            return [];
        }

        $out = [];
        foreach ($pages as $page) {
            if (! is_array($page) || blank($page['id'] ?? null)) {
                continue;
            }

            $out[] = [
                'id' => (string) $page['id'],
                'name' => (string) ($page['name'] ?? 'Untitled Page'),
                'category' => isset($page['category']) ? (string) $page['category'] : null,
                'instagram_id' => isset($page['instagram_id']) ? (string) $page['instagram_id'] : null,
                'instagram_username' => isset($page['instagram_username']) ? (string) $page['instagram_username'] : null,
            ];
        }

        return $out;
    }

    /**
     * Safe WhatsApp phone list for UI (no tokens).
     *
     * @return list<array{id: string, name: string, category: ?string, phone_number: ?string, waba_id: ?string}>
     */
    public function publicPhones(PlatformOAuthPendingSelection $pending): array
    {
        $phones = data_get($pending->assets, 'phones', []);
        if (! is_array($phones)) {
            return [];
        }

        $out = [];
        foreach ($phones as $phone) {
            if (! is_array($phone) || blank($phone['phone_number_id'] ?? null)) {
                continue;
            }

            $out[] = [
                'id' => (string) $phone['phone_number_id'],
                'name' => (string) ($phone['display_name'] ?? 'WhatsApp number'),
                'category' => isset($phone['waba_name']) ? (string) $phone['waba_name'] : null,
                'phone_number' => isset($phone['phone_number']) ? (string) $phone['phone_number'] : null,
                'waba_id' => isset($phone['waba_id']) ? (string) $phone['waba_id'] : null,
            ];
        }

        return $out;
    }
}

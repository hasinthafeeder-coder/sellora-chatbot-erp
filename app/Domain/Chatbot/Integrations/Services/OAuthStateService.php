<?php

namespace App\Domain\Chatbot\Integrations\Services;

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Models\PlatformOAuthState;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Signed-looking single-use OAuth state bound to tenant + platform + user.
 * State values are random UUIDs persisted server-side (not forged client claims).
 */
class OAuthStateService
{
    public function issue(
        Business $business,
        User $user,
        PlatformIdentifier $platform,
        ?string $redirectPath = null,
    ): PlatformOAuthState {
        $ttl = max(60, (int) config('meta.oauth_state_ttl_seconds', 600));

        return PlatformOAuthState::query()->create([
            'state' => (string) Str::uuid(),
            'business_id' => $business->id,
            'user_id' => $user->id,
            'platform' => $platform,
            'redirect_path' => $redirectPath,
            'expires_at' => now()->addSeconds($ttl),
        ]);
    }

    public function platformFor(string $state): PlatformIdentifier
    {
        /** @var PlatformOAuthState|null $row */
        $row = PlatformOAuthState::query()->where('state', $state)->first();

        if ($row === null || ! $row->platform instanceof PlatformIdentifier) {
            throw new InvalidArgumentException('OAuth state is invalid.');
        }

        return $row->platform;
    }

    /**
     * Consume a state exactly once. Rejects expired, foreign-platform, or replayed states.
     */
    public function consume(string $state, PlatformIdentifier $expectedPlatform): PlatformOAuthState
    {
        return DB::transaction(function () use ($state, $expectedPlatform): PlatformOAuthState {
            /** @var PlatformOAuthState|null $row */
            $row = PlatformOAuthState::query()
                ->where('state', $state)
                ->lockForUpdate()
                ->first();

            if ($row === null) {
                throw new InvalidArgumentException('OAuth state is invalid.');
            }

            if ($row->consumed_at !== null) {
                throw new InvalidArgumentException('OAuth state has already been used.');
            }

            if ($row->expires_at === null || $row->expires_at->isPast()) {
                throw new InvalidArgumentException('OAuth state has expired.');
            }

            if ($row->platform !== $expectedPlatform) {
                throw new InvalidArgumentException('OAuth state platform mismatch.');
            }

            $row->consumed_at = now();
            $row->save();

            return $row->refresh();
        });
    }
}

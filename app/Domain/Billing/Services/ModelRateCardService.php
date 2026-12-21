<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\AiModelRateCard;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class ModelRateCardService
{
    /**
     * @param  array<string, mixed>  $attributes
     */
    public function createVersion(array $attributes, ?User $actor = null): AiModelRateCard
    {
        $provider = trim((string) ($attributes['provider'] ?? ''));
        $model = trim((string) ($attributes['model'] ?? ''));
        $version = trim((string) ($attributes['version'] ?? ''));

        if ($provider === '' || $model === '' || $version === '') {
            throw new InvalidArgumentException('Rate card provider, model, and version are required.');
        }

        return DB::transaction(function () use ($attributes, $actor, $provider, $model, $version) {
            return AiModelRateCard::query()->create([
                'version' => $version,
                'provider' => $provider,
                'model' => $model,
                'currency' => strtoupper((string) ($attributes['currency'] ?? 'USD')),
                'input_token_rate' => $attributes['input_token_rate'] ?? null,
                'output_token_rate' => $attributes['output_token_rate'] ?? null,
                'thinking_token_rate' => $attributes['thinking_token_rate'] ?? null,
                'image_unit_rate' => $attributes['image_unit_rate'] ?? null,
                'audio_unit_rate' => $attributes['audio_unit_rate'] ?? null,
                'safe_reservation_input_tokens' => $attributes['safe_reservation_input_tokens'] ?? null,
                'safe_reservation_output_tokens' => $attributes['safe_reservation_output_tokens'] ?? null,
                'is_active' => (bool) ($attributes['is_active'] ?? true),
                'effective_from' => $attributes['effective_from'] ?? now(),
                'effective_until' => $attributes['effective_until'] ?? null,
                'created_by_user_id' => $actor?->id,
                'metadata' => $attributes['metadata'] ?? null,
            ]);
        });
    }

    public function resolveActive(string $provider, string $model, ?DateTimeInterface $at = null): ?AiModelRateCard
    {
        $at = CarbonImmutable::instance($at ?? now())->utc();

        return AiModelRateCard::query()
            ->where('provider', $provider)
            ->where('model', $model)
            ->where('is_active', true)
            ->where('effective_from', '<=', $at)
            ->where(function ($q) use ($at) {
                $q->whereNull('effective_until')
                    ->orWhere('effective_until', '>', $at);
            })
            ->orderByDesc('effective_from')
            ->orderByDesc('id')
            ->first();
    }

    public function requireActive(string $provider, string $model, ?DateTimeInterface $at = null): AiModelRateCard
    {
        $card = $this->resolveActive($provider, $model, $at);
        if ($card === null) {
            throw new BillingException('No active model rate card is configured for the requested provider/model.');
        }

        return $card;
    }
}

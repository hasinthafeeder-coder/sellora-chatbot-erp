<?php

namespace App\Domain\Analytics\Support;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Resolves analytics period presets and custom ranges in a business/platform timezone.
 *
 * Boundaries are inclusive calendar days in the given timezone, stored/compared as UTC instants.
 * Analytics ranges are independent of billing calendar-month periods.
 */
final class AnalyticsDateRange
{
    public const PRESET_TODAY = 'today';

    public const PRESET_LAST_7_DAYS = 'last_7_days';

    public const PRESET_LAST_30_DAYS = 'last_30_days';

    public const PRESET_CUSTOM = 'custom';

    /** Maximum inclusive span for a custom range (calendar days). */
    public const MAX_CUSTOM_DAYS = 90;

    /**
     * @param  array{preset?: string|null, from?: string|null, to?: string|null}  $input
     * @return array{
     *     preset: string,
     *     timezone: string,
     *     from_date: string,
     *     to_date: string,
     *     starts_at: CarbonImmutable,
     *     ends_at: CarbonImmutable,
     *     label: string
     * }
     */
    public static function resolve(array $input, string $timezone, ?CarbonImmutable $now = null): array
    {
        $timezone = trim($timezone) !== '' ? $timezone : 'Asia/Colombo';
        $now = ($now ?? CarbonImmutable::now('UTC'))->timezone($timezone);
        $preset = self::normalizePreset($input['preset'] ?? null);

        if ($preset === self::PRESET_CUSTOM) {
            return self::resolveCustom($input, $timezone, $now);
        }

        [$startLocal, $endLocal] = match ($preset) {
            self::PRESET_TODAY => [$now->startOfDay(), $now->endOfDay()],
            self::PRESET_LAST_7_DAYS => [$now->subDays(6)->startOfDay(), $now->endOfDay()],
            self::PRESET_LAST_30_DAYS => [$now->subDays(29)->startOfDay(), $now->endOfDay()],
            default => throw new InvalidArgumentException('Unsupported analytics date preset.'),
        };

        return self::pack($preset, $timezone, $startLocal, $endLocal);
    }

    /**
     * @return list<string>
     */
    public static function presets(): array
    {
        return [
            self::PRESET_TODAY,
            self::PRESET_LAST_7_DAYS,
            self::PRESET_LAST_30_DAYS,
            self::PRESET_CUSTOM,
        ];
    }

    public static function presetLabel(string $preset): string
    {
        return match ($preset) {
            self::PRESET_TODAY => 'Today',
            self::PRESET_LAST_7_DAYS => 'Last 7 days',
            self::PRESET_LAST_30_DAYS => 'Last 30 days',
            self::PRESET_CUSTOM => 'Custom range',
            default => $preset,
        };
    }

    /**
     * @param  array{from?: string|null, to?: string|null}  $input
     * @return array{
     *     preset: string,
     *     timezone: string,
     *     from_date: string,
     *     to_date: string,
     *     starts_at: CarbonImmutable,
     *     ends_at: CarbonImmutable,
     *     label: string
     * }
     */
    private static function resolveCustom(array $input, string $timezone, CarbonImmutable $now): array
    {
        $fromRaw = trim((string) ($input['from'] ?? ''));
        $toRaw = trim((string) ($input['to'] ?? ''));

        if ($fromRaw === '' || $toRaw === '') {
            throw new InvalidArgumentException('Custom date range requires both from and to dates (Y-m-d).');
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $fromRaw) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $toRaw)) {
            throw new InvalidArgumentException('Custom dates must use Y-m-d format.');
        }

        try {
            $startLocal = CarbonImmutable::createFromFormat('Y-m-d', $fromRaw, $timezone)->startOfDay();
            $endLocal = CarbonImmutable::createFromFormat('Y-m-d', $toRaw, $timezone)->endOfDay();
        } catch (\Throwable) {
            throw new InvalidArgumentException('Custom dates must be valid calendar dates.');
        }

        if ($startLocal->greaterThan($endLocal)) {
            throw new InvalidArgumentException('Custom range start date must be on or before the end date.');
        }

        $inclusiveDays = $startLocal->diffInDays($endLocal->startOfDay()) + 1;
        if ($inclusiveDays > self::MAX_CUSTOM_DAYS) {
            throw new InvalidArgumentException(
                'Custom date range cannot exceed '.self::MAX_CUSTOM_DAYS.' days.'
            );
        }

        if ($endLocal->greaterThan($now->endOfDay()->addDay())) {
            throw new InvalidArgumentException('Custom range end date cannot be far in the future.');
        }

        return self::pack(self::PRESET_CUSTOM, $timezone, $startLocal, $endLocal);
    }

    private static function normalizePreset(?string $preset): string
    {
        $preset = $preset !== null && trim($preset) !== '' ? trim($preset) : self::PRESET_LAST_7_DAYS;

        if (! in_array($preset, self::presets(), true)) {
            throw new InvalidArgumentException('Unsupported analytics date preset.');
        }

        return $preset;
    }

    /**
     * @return array{
     *     preset: string,
     *     timezone: string,
     *     from_date: string,
     *     to_date: string,
     *     starts_at: CarbonImmutable,
     *     ends_at: CarbonImmutable,
     *     label: string
     * }
     */
    private static function pack(
        string $preset,
        string $timezone,
        CarbonImmutable $startLocal,
        CarbonImmutable $endLocal,
    ): array {
        $fromDate = $startLocal->toDateString();
        $toDate = $endLocal->toDateString();

        $label = $preset === self::PRESET_CUSTOM
            ? sprintf('%s → %s (%s)', $fromDate, $toDate, $timezone)
            : sprintf('%s · %s → %s (%s)', self::presetLabel($preset), $fromDate, $toDate, $timezone);

        return [
            'preset' => $preset,
            'timezone' => $timezone,
            'from_date' => $fromDate,
            'to_date' => $toDate,
            'starts_at' => $startLocal->utc(),
            'ends_at' => $endLocal->utc(),
            'label' => $label,
        ];
    }
}

<?php

namespace App\Domain\Reports\Support;

use App\Domain\Businesses\Models\Business;
use Carbon\CarbonImmutable;
use InvalidArgumentException;
use Throwable;

/**
 * Inclusive calendar-date report range in the business timezone.
 *
 * Timestamps are stored in UTC and query bindings are serialized without
 * timezone conversion, so starts_at / ends_at are returned as UTC instants.
 */
final class BusinessDateRange
{
    /**
     * @param  array{from?: string|null, to?: string|null}  $filters
     * @return array{
     *     timezone: string,
     *     from_date: string,
     *     to_date: string,
     *     starts_at: CarbonImmutable,
     *     ends_at: CarbonImmutable
     * }
     */
    public static function resolve(Business $business, array $filters = [], ?CarbonImmutable $now = null): array
    {
        $timezone = $business->timezone ?: 'Asia/Colombo';
        $now = ($now ?? CarbonImmutable::now())->timezone($timezone);

        $from = filled($filters['from'] ?? null)
            ? self::parseDate((string) $filters['from'], $timezone, 'from')->startOfDay()
            : $now->startOfMonth();

        $to = filled($filters['to'] ?? null)
            ? self::parseDate((string) $filters['to'], $timezone, 'to')->endOfDay()
            : $now->endOfDay();

        if ($from->greaterThan($to)) {
            throw new InvalidArgumentException('Report "from" date must be on or before "to" date.');
        }

        return [
            'timezone' => $timezone,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'starts_at' => $from->utc(),
            'ends_at' => $to->utc(),
        ];
    }

    private static function parseDate(string $value, string $timezone, string $label): CarbonImmutable
    {
        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        } catch (Throwable) {
            $date = false;
        }

        if (! $date instanceof CarbonImmutable || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('Report "'.$label.'" date must be a valid YYYY-MM-DD date.');
        }

        return $date;
    }
}

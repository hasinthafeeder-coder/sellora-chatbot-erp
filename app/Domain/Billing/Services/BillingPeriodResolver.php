<?php

namespace App\Domain\Billing\Services;

use App\Domain\Billing\Enums\BillingPeriodKind;
use App\Domain\Businesses\Models\Business;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Calendar-month billing periods in the business timezone (defaults Asia/Colombo).
 */
class BillingPeriodResolver
{
    /**
     * @return array{
     *     period_key: string,
     *     period_starts_at: CarbonImmutable,
     *     period_ends_at: CarbonImmutable,
     *     timezone: string
     * }
     */
    public function resolve(
        Business $business,
        DateTimeInterface $moment,
        BillingPeriodKind $kind = BillingPeriodKind::CalendarMonth,
    ): array {
        if ($kind !== BillingPeriodKind::CalendarMonth) {
            throw new InvalidArgumentException('Unsupported billing period kind.');
        }

        $timezone = $this->timezoneFor($business);
        $local = CarbonImmutable::instance($moment)->timezone($timezone);

        $startsLocal = $local->startOfMonth();
        $endsLocal = $local->endOfMonth();

        return [
            'period_key' => $startsLocal->format('Y-m'),
            'period_starts_at' => $startsLocal->utc(),
            'period_ends_at' => $endsLocal->utc(),
            'timezone' => $timezone,
        ];
    }

    public function timezoneFor(Business $business): string
    {
        $timezone = trim((string) ($business->timezone ?: 'Asia/Colombo'));

        return $timezone !== '' ? $timezone : 'Asia/Colombo';
    }
}

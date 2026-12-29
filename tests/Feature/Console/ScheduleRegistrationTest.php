<?php

namespace Tests\Feature\Console;

use App\Domain\Attribution\Jobs\SyncMetaAdsSpend;
use App\Domain\FollowUps\Jobs\ProcessDueConversationFollowUps;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Production scheduler contract. docs/DEPLOYMENT_RUNBOOK_V1.md §2.5A documents
 * this exact list; update both together.
 */
class ScheduleRegistrationTest extends TestCase
{
    public function test_expected_entries_are_scheduled_with_documented_cadence(): void
    {
        $expected = [
            ProcessDueConversationFollowUps::class => ['*/5 * * * *', null, false],
            SyncMetaAdsSpend::class => ['0 * * * *', null, false],
            'sellora:expire-stale-credit-reservations' => ['*/5 * * * *', null, true],
            'sellora:billing-renewal-reminders' => ['0 9 * * *', 'Asia/Colombo', true],
            'sellora:billing-notifications:retry' => ['*/15 * * * *', null, true],
            'sellora:meta-conversions:dispatch-due' => ['*/5 * * * *', null, true],
            'sellora:feeder-webhooks:process-pending' => ['*/10 * * * *', null, true],
        ];

        $events = $this->scheduledEvents();
        $this->assertCount(count($expected), $events, 'Unexpected scheduler entries; update the runbook and this test together.');

        foreach ($expected as $needle => [$expression, $timezone, $withoutOverlapping]) {
            $event = $this->findEvent($events, $needle);
            $this->assertNotNull($event, "{$needle} must be scheduled.");
            $this->assertSame($expression, $event->expression, "{$needle} cadence changed.");
            if ($timezone !== null) {
                $this->assertSame($timezone, (string) $event->timezone, "{$needle} timezone changed.");
            }
            $this->assertSame($withoutOverlapping, $event->withoutOverlapping, "{$needle} overlap guard changed.");
        }
    }

    public function test_scheduled_commands_exist(): void
    {
        $registered = array_keys(Artisan::all());

        foreach ($this->scheduledEvents() as $event) {
            if ($event->command === null) {
                continue;
            }

            $matched = array_filter($registered, fn (string $name): bool => str_contains((string) $event->command, ' '.$name));
            $this->assertNotEmpty($matched, 'Scheduled command is not registered: '.$event->command);
        }
    }

    public function test_operator_recovery_command_is_not_scheduled(): void
    {
        $this->assertNull($this->findEvent($this->scheduledEvents(), 'sellora:retry-failed-platform-webhooks'));
        $this->assertNull($this->findEvent($this->scheduledEvents(), 'sellora:meta-conversions:requeue'));
    }

    public function test_feeder_sweep_is_scheduled_without_manual_retry_flags(): void
    {
        $event = $this->findEvent($this->scheduledEvents(), 'sellora:feeder-webhooks:process-pending');

        $this->assertNotNull($event);
        $this->assertStringNotContainsString('--include-held', (string) $event->command);
        $this->assertStringNotContainsString('--include-failed', (string) $event->command);
    }

    /**
     * @return list<Event>
     */
    private function scheduledEvents(): array
    {
        return array_values(app(Schedule::class)->events());
    }

    /**
     * @param  list<Event>  $events
     */
    private function findEvent(array $events, string $needle): ?Event
    {
        foreach ($events as $event) {
            if (str_contains((string) $event->command, $needle) || $event->description === $needle) {
                return $event;
            }
        }

        return null;
    }
}

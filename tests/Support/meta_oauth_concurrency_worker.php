<?php

declare(strict_types=1);

/**
 * Opt-in PostgreSQL concurrency worker for Meta OAuth / connection races.
 * Never calls real Meta APIs. Invoked only by MetaAccountConnectionPostgresTest.
 *
 * Modes:
 *   consume-state <state> <platform> <worker>
 *   upsert-connection <businessId> <platform> <externalAccountId> <token> <worker>
 *   claim-external <businessId> <platform> <externalAccountId> <token> <worker>
 */

use App\Domain\Businesses\Models\Business;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Integrations\Services\OAuthStateService;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use Illuminate\Contracts\Console\Kernel;
use InvalidArgumentException;
use Throwable;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$mode = (string) ($argv[1] ?? '');
$worker = 0;

try {
    match ($mode) {
        'consume-state' => (function () use ($argv, &$worker): void {
            $state = (string) ($argv[2] ?? '');
            $platformValue = (string) ($argv[3] ?? '');
            $worker = (int) ($argv[4] ?? 0);
            if ($state === '' || $platformValue === '' || $worker < 1) {
                throw new InvalidArgumentException('Invalid consume-state arguments.');
            }

            $platform = PlatformIdentifier::from($platformValue);
            app(OAuthStateService::class)->consume($state, $platform);
            fwrite(STDOUT, "ok mode=consume-state worker={$worker}\n");
        })(),
        'upsert-connection' => (function () use ($argv, &$worker): void {
            $businessId = (int) ($argv[2] ?? 0);
            $platformValue = (string) ($argv[3] ?? '');
            $externalAccountId = (string) ($argv[4] ?? '');
            $token = (string) ($argv[5] ?? '');
            $worker = (int) ($argv[6] ?? 0);
            if ($businessId < 1 || $platformValue === '' || $externalAccountId === '' || $token === '' || $worker < 1) {
                throw new InvalidArgumentException('Invalid upsert-connection arguments.');
            }

            $business = Business::query()->findOrFail($businessId);
            $platform = PlatformIdentifier::from($platformValue);

            $connection = app(PlatformConnectionService::class)->upsertActiveConnection($business, [
                'platform' => $platform,
                'external_account_id' => $externalAccountId,
                'display_name' => 'Worker '.$worker,
                'status' => PlatformConnectionStatus::Connected,
                'credentials' => ['access_token' => $token, 'page_access_token' => $token],
                'outbound_enabled' => true,
            ]);

            fwrite(STDOUT, sprintf(
                "ok mode=upsert-connection worker=%d connection=%d external=%s\n",
                $worker,
                $connection->id,
                $connection->external_account_id
            ));
        })(),
        'claim-external' => (function () use ($argv, &$worker): void {
            $businessId = (int) ($argv[2] ?? 0);
            $platformValue = (string) ($argv[3] ?? '');
            $externalAccountId = (string) ($argv[4] ?? '');
            $token = (string) ($argv[5] ?? '');
            $worker = (int) ($argv[6] ?? 0);
            if ($businessId < 1 || $platformValue === '' || $externalAccountId === '' || $token === '' || $worker < 1) {
                throw new InvalidArgumentException('Invalid claim-external arguments.');
            }

            $business = Business::query()->findOrFail($businessId);
            $platform = PlatformIdentifier::from($platformValue);

            $connection = app(PlatformConnectionService::class)->upsertActiveConnection($business, [
                'platform' => $platform,
                'external_account_id' => $externalAccountId,
                'display_name' => 'Claim Worker '.$worker,
                'status' => PlatformConnectionStatus::Connected,
                'credentials' => ['access_token' => $token, 'page_access_token' => $token],
                'outbound_enabled' => true,
            ]);

            fwrite(STDOUT, sprintf(
                "ok mode=claim-external worker=%d connection=%d business=%d\n",
                $worker,
                $connection->id,
                $business->id
            ));
        })(),
        default => throw new InvalidArgumentException('Unknown worker mode: '.$mode),
    };
} catch (InvalidArgumentException $exception) {
    fwrite(STDOUT, 'rejected worker='.$worker.' message='.$exception->getMessage()."\n");
    exit(2);
} catch (Throwable $exception) {
    fwrite(STDERR, 'error worker='.$worker.' class='.$exception::class.' message='.$exception->getMessage()."\n");
    exit(1);
}

exit(0);

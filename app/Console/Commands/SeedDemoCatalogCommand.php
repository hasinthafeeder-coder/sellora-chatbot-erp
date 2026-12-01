<?php

namespace App\Console\Commands;

use App\Domain\Businesses\Models\Business;
use Database\Seeders\DemoCatalogSeeder;
use Illuminate\Console\Command;
use Throwable;

/**
 * Explicitly seeds the fictional demo catalog into one selected business.
 *
 * Never invents a tenant. Never truncates. Never resets existing stock on re-run.
 */
class SeedDemoCatalogCommand extends Command
{
    protected $signature = 'sellora:seed-demo-catalog
                            {--business= : Business id or slug (required; never inferred)}
                            {--confirm-demo-seed : Required outside local/testing, or when the business is not test-catalog-business}';

    protected $description = 'Seed 25 fictional DEMO-* products and opening stock for one explicit business';

    public function handle(): int
    {
        $selector = trim((string) $this->option('business'));

        if ($selector === '') {
            $this->error('Missing required --business= option (business id or slug).');
            $this->line('Example: php artisan sellora:seed-demo-catalog --business=test-catalog-business');

            return self::FAILURE;
        }

        $business = $this->resolveBusiness($selector);

        if ($business === null) {
            $this->error("No business matched selector [{$selector}]. Refusing to seed.");

            return self::FAILURE;
        }

        if (! $this->mayWriteToBusiness($business)) {
            $this->error(
                'Demo seeding to this business requires --confirm-demo-seed '
                .'(non-test business and/or non-local environment).'
            );
            $this->line(
                'Target: '.$business->name.' (id='.$business->id.', slug='.$business->slug.')'
            );

            return self::FAILURE;
        }

        $this->warn('Seeding DEMO catalog data (fictional products / test stock).');
        $this->line('Business: '.$business->name.' (id='.$business->id.', slug='.$business->slug.')');
        $this->line('Currency: '.$business->currency);

        try {
            $result = app(DemoCatalogSeeder::class)->run($business);
        } catch (Throwable $exception) {
            $this->error('Demo catalog seed failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        $this->info('Demo catalog seed complete.');
        $this->table(
            ['Metric', 'Value'],
            [
                ['Created', (string) $result['created']],
                ['Already present', (string) $result['already_present']],
                ['Stock initialized', (string) $result['stock_initialized']],
                ['Stock skipped (already had qty)', (string) $result['stock_skipped']],
                ['Final DEMO-* product count', (string) $result['final_demo_product_count']],
            ]
        );

        if ((int) $result['final_demo_product_count'] !== count(DemoCatalogSeeder::demoSkus())) {
            $this->warn(
                'Expected '.count(DemoCatalogSeeder::demoSkus())
                .' DEMO-* products; found '.$result['final_demo_product_count'].'.'
            );
        }

        return self::SUCCESS;
    }

    private function resolveBusiness(string $selector): ?Business
    {
        if (ctype_digit($selector)) {
            $byId = Business::query()->whereKey((int) $selector)->first();
            $bySlug = Business::query()->where('slug', $selector)->first();

            if ($byId !== null && $bySlug !== null && (int) $byId->id !== (int) $bySlug->id) {
                $this->error(
                    "Selector [{$selector}] matches both business id {$byId->id} "
                    ."and a different slug-owned business {$bySlug->id}. Refusing ambiguous target."
                );

                return null;
            }

            return $byId ?? $bySlug;
        }

        return Business::query()->where('slug', $selector)->first();
    }

    private function mayWriteToBusiness(Business $business): bool
    {
        $isKnownTestTenant = $business->slug === DemoCatalogSeeder::TEST_BUSINESS_SLUG;
        $isSafeEnv = app()->environment(['local', 'testing']);

        if ($isKnownTestTenant && $isSafeEnv) {
            return true;
        }

        return (bool) $this->option('confirm-demo-seed');
    }
}

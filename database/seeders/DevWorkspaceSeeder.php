<?php

namespace Database\Seeders;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Local / testing workspace account for manual inspection.
 *
 * NEVER runs in production. Credentials are for development only.
 */
class DevWorkspaceSeeder extends Seeder
{
    public const EMAIL = 'dev@sellora.test';

    public const PASSWORD = 'password';

    /** Infrastructure role placeholder — not a locked permission matrix value. */
    private const MEMBERSHIP_ROLE = 'member';

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException(
                'DevWorkspaceSeeder refuses to run in production.'
            );
        }

        $user = User::query()->updateOrCreate(
            ['email' => self::EMAIL],
            [
                'name' => 'Sellora Dev User',
                'password' => Hash::make(self::PASSWORD),
                'email_verified_at' => now(),
            ]
        );

        $business = Business::query()->where('slug', 'test-catalog-business')->first();

        if ($business === null) {
            $business = app(BusinessService::class)->create([
                'name' => 'Test Catalog Business',
                'slug' => 'test-catalog-business',
            ]);
        }

        $hasMembership = $user->businessMemberships()
            ->where('business_id', $business->id)
            ->exists();

        if (! $hasMembership) {
            app(BusinessService::class)->addMembership(
                $business,
                $user,
                self::MEMBERSHIP_ROLE,
            );
        }

        app(TestProductSeeder::class)->run($business);

        $this->command?->info('Dev workspace account ready (local/testing only):');
        $this->command?->line('  Email:    '.self::EMAIL);
        $this->command?->line('  Password: '.self::PASSWORD);
        $this->command?->line('  Business: '.$business->name.' ('.$business->slug.')');
    }
}

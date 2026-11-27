<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Local / testing System Admin account for manual inspection.
 *
 * NEVER runs in production. Credentials are for development only.
 * Does not create tenant membership — platform capability is separate.
 */
class DevPlatformAdminSeeder extends Seeder
{
    public const EMAIL = 'admin@sellora.test';

    public const PASSWORD = 'password';

    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException(
                'DevPlatformAdminSeeder refuses to run in production.'
            );
        }

        $user = User::query()->updateOrCreate(
            ['email' => self::EMAIL],
            [
                'name' => 'Sellora Platform Admin',
                'password' => Hash::make(self::PASSWORD),
                'email_verified_at' => now(),
            ]
        );

        // is_platform_admin is intentionally not mass-assignable from client input.
        $user->forceFill(['is_platform_admin' => true])->save();

        $this->command?->info('Dev platform admin ready (local/testing only):');
        $this->command?->line('  Email:    '.self::EMAIL);
        $this->command?->line('  Password: '.self::PASSWORD);
        $this->command?->line('  Portal:   '.url('/admin/sign-in'));
        $this->command?->comment('Production provisioning: php artisan sellora:create-platform-admin');
    }
}

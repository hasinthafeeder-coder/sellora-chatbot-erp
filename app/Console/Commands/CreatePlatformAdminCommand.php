<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

/**
 * Explicit Super Admin / platform-admin provisioning.
 *
 * Does not invent a default password. Operators must supply credentials.
 * Membership.role never grants platform access — only is_platform_admin does.
 */
class CreatePlatformAdminCommand extends Command
{
    protected $signature = 'sellora:create-platform-admin
                            {email : Email address for the platform administrator}
                            {--name= : Display name (defaults to Platform Admin)}
                            {--password= : Password (prompted securely when omitted)}';

    protected $description = 'Create or elevate a user with explicit is_platform_admin capability';

    public function handle(): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $name = trim((string) ($this->option('name') ?: 'Platform Admin'));
        $password = $this->option('password');

        if (! is_string($password) || $password === '') {
            $password = $this->secret('Password (will not be echoed)');
            $confirm = $this->secret('Confirm password');

            if (! is_string($password) || $password === '' || $password !== $confirm) {
                $this->error('Password confirmation did not match, or password was empty.');

                return self::FAILURE;
            }
        }

        $validator = Validator::make(
            [
                'email' => $email,
                'name' => $name,
                'password' => $password,
            ],
            [
                'email' => ['required', 'string', 'email', 'max:255'],
                'name' => ['required', 'string', 'max:255'],
                'password' => ['required', 'string', Password::defaults()],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);
            $this->info("Created user {$email}.");
        } else {
            $user->forceFill([
                'name' => $name,
                'password' => Hash::make($password),
            ])->save();
            $this->info("Updated credentials for existing user {$email}.");
        }

        $user->forceFill(['is_platform_admin' => true])->save();

        $this->info('Platform admin capability granted (is_platform_admin = true).');
        $this->line('Sign in at: '.route('admin.sign-in'));
        $this->comment('Tenant membership.role never grants this capability.');

        return self::SUCCESS;
    }
}

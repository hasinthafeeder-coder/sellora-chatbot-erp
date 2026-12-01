<?php

namespace App\Console\Commands;

use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Database\Seeders\DemoCatalogSeeder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;
use Throwable;

/**
 * Explicit Tenant Owner + demo business provisioning for any environment.
 *
 * Reuses BusinessService and DemoCatalogSeeder. Does not invent roles
 * (membership uses the same infrastructure placeholder as workspace create).
 * Never grants is_platform_admin. Never runs from DatabaseSeeder.
 */
class CreateDemoWorkspaceCommand extends Command
{
    /**
     * Infrastructure role placeholder — matches BusinessController / DevWorkspaceSeeder.
     * Roles permission matrix remains unlocked in SELLORA_BUSINESS_RULES_V1.
     */
    private const MEMBERSHIP_ROLE = 'member';

    protected $signature = 'sellora:create-demo-workspace
                            {email : Email for the tenant workspace user}
                            {--name= : Display name (defaults to Demo Workspace Owner)}
                            {--password= : Password (prompted securely when omitted; prefer env SELLORA_DEMO_WORKSPACE_PASSWORD)}
                            {--business-name=Test Catalog Business : Demo business display name}
                            {--business-slug=test-catalog-business : Stable demo business slug}
                            {--with-demo-catalog : Seed 25 DEMO-* products and opening stock for this business}
                            {--confirm-demo-seed : Required outside local/testing when --with-demo-catalog is set}';

    protected $description = 'Create or update a Tenant Owner user, demo business membership, and optional DEMO catalog';

    public function handle(BusinessService $businesses): int
    {
        $email = strtolower(trim((string) $this->argument('email')));
        $name = trim((string) ($this->option('name') ?: 'Demo Workspace Owner'));
        $businessName = trim((string) $this->option('business-name'));
        $businessSlug = trim((string) $this->option('business-slug'));
        $withCatalog = (bool) $this->option('with-demo-catalog');

        $password = $this->resolvePassword();

        if ($password === null) {
            return self::FAILURE;
        }

        $validator = Validator::make(
            [
                'email' => $email,
                'name' => $name,
                'password' => $password,
                'business_name' => $businessName,
                'business_slug' => $businessSlug,
            ],
            [
                'email' => ['required', 'string', 'email', 'max:255'],
                'name' => ['required', 'string', 'max:255'],
                'password' => ['required', 'string', Password::defaults()],
                'business_name' => ['required', 'string', 'max:255'],
                'business_slug' => ['required', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            ]
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $message) {
                $this->error($message);
            }

            return self::FAILURE;
        }

        if ($withCatalog && ! $this->maySeedCatalog($businessSlug)) {
            $this->error(
                'Demo catalog seeding outside local/testing requires --confirm-demo-seed '
                .'(or target the known test-catalog-business slug in local/testing).'
            );

            return self::FAILURE;
        }

        try {
            $result = DB::transaction(function () use (
                $businesses,
                $email,
                $name,
                $password,
                $businessName,
                $businessSlug,
                $withCatalog,
            ): array {
                $user = $this->upsertUser($email, $name, $password);
                $business = $this->resolveBusiness($businesses, $businessName, $businessSlug);
                $membershipCreated = $this->ensureMembership($businesses, $business, $user);

                $catalogResult = null;
                if ($withCatalog) {
                    $catalogResult = app(DemoCatalogSeeder::class)->run($business);
                }

                return [
                    'user' => $user,
                    'business' => $business,
                    'membership_created' => $membershipCreated,
                    'catalog' => $catalogResult,
                ];
            });
        } catch (Throwable $exception) {
            $this->error('Demo workspace provisioning failed: '.$exception->getMessage());

            return self::FAILURE;
        }

        /** @var User $user */
        $user = $result['user'];
        /** @var Business $business */
        $business = $result['business'];

        $this->info('Demo workspace ready.');
        $this->line('  Email:    '.$user->email);
        $this->line('  Business: '.$business->name.' ('.$business->slug.')');
        $this->line('  Membership role: '.self::MEMBERSHIP_ROLE.' (infrastructure placeholder)');
        $this->line('  Platform admin: no');
        $this->line('  Sign in:  '.route('sign-in'));

        if ($result['membership_created']) {
            $this->comment('Membership attached.');
        } else {
            $this->comment('Membership already present — left unchanged.');
        }

        if (is_array($result['catalog'])) {
            $catalog = $result['catalog'];
            $this->table(
                ['Catalog metric', 'Value'],
                [
                    ['Created', (string) $catalog['created']],
                    ['Already present', (string) $catalog['already_present']],
                    ['Stock initialized', (string) $catalog['stock_initialized']],
                    ['Stock skipped', (string) $catalog['stock_skipped']],
                    ['Final DEMO-* count', (string) $catalog['final_demo_product_count']],
                ]
            );
        }

        $this->comment('Password was set but is never printed.');

        return self::SUCCESS;
    }

    private function resolvePassword(): ?string
    {
        $fromOption = $this->option('password');
        if (is_string($fromOption) && $fromOption !== '') {
            return $fromOption;
        }

        // Use getenv so this still works when config is cached (env() is null then).
        $fromEnv = getenv('SELLORA_DEMO_WORKSPACE_PASSWORD');
        if (is_string($fromEnv) && $fromEnv !== '') {
            return $fromEnv;
        }

        $password = $this->secret('Password (will not be echoed)');
        $confirm = $this->secret('Confirm password');

        if (! is_string($password) || $password === '' || $password !== $confirm) {
            $this->error('Password confirmation did not match, or password was empty.');

            return null;
        }

        return $password;
    }

    private function upsertUser(string $email, string $name, string $password): User
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $user = User::query()->create([
                'name' => $name,
                'email' => $email,
                'password' => Hash::make($password),
                'email_verified_at' => now(),
            ]);
            $this->info("Created workspace user {$email}.");
        } else {
            $user->forceFill([
                'name' => $name,
                'password' => Hash::make($password),
            ])->save();
            $this->info("Updated credentials for existing user {$email}.");
        }

        // Explicitly keep platform capability off for tenant workspace accounts.
        if ($user->is_platform_admin === true) {
            $this->warn(
                "User {$email} already has is_platform_admin=true; leaving that flag unchanged."
            );
        }

        return $user->fresh();
    }

    private function resolveBusiness(
        BusinessService $businesses,
        string $businessName,
        string $businessSlug,
    ): Business {
        $existing = Business::query()->where('slug', $businessSlug)->first();

        if ($existing !== null) {
            $this->comment("Reusing existing business [{$businessSlug}] (id={$existing->id}).");

            return $existing;
        }

        $business = $businesses->create([
            'name' => $businessName,
            'slug' => $businessSlug,
        ]);
        $this->info("Created demo business {$businessName} ({$businessSlug}).");

        return $business;
    }

    private function ensureMembership(
        BusinessService $businesses,
        Business $business,
        User $user,
    ): bool {
        if ($businesses->userHasActiveMembership($user, $business)) {
            return false;
        }

        $inactive = $user->businessMemberships()
            ->where('business_id', $business->id)
            ->where('is_active', false)
            ->first();

        if ($inactive !== null) {
            $inactive->is_active = true;
            $inactive->save();

            return true;
        }

        $businesses->addMembership($business, $user, self::MEMBERSHIP_ROLE);

        return true;
    }

    private function maySeedCatalog(string $businessSlug): bool
    {
        $isKnownTestTenant = $businessSlug === DemoCatalogSeeder::TEST_BUSINESS_SLUG;
        $isSafeEnv = app()->environment(['local', 'testing']);

        if ($isKnownTestTenant && $isSafeEnv) {
            return true;
        }

        return (bool) $this->option('confirm-demo-seed');
    }
}

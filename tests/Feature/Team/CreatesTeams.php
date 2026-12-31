<?php

namespace Tests\Feature\Team;

use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;

trait CreatesTeams
{
    private function makeBusiness(string $slug = 'shop-a'): Business
    {
        return app(BusinessService::class)->create(['name' => 'Business '.$slug, 'slug' => $slug]);
    }

    private function addMember(Business $business, string $role, ?User $user = null): User
    {
        $user ??= User::factory()->create();
        app(BusinessService::class)->addMembership($business, $user, $role);

        return $user;
    }

    private function membershipOf(User $user, Business $business): BusinessMembership
    {
        return BusinessMembership::query()
            ->where('business_id', $business->id)
            ->where('user_id', $user->id)
            ->sole();
    }

    private function actingIn(Business $business, User $user): static
    {
        return $this->actingAs($user)->withSession([BusinessContext::SESSION_KEY => $business->id]);
    }

    private function enableAllModules(Business $business): void
    {
        app(ModuleEntitlementService::class)->update(
            $business,
            array_fill_keys(array_column(BusinessModule::cases(), 'value'), true),
            User::factory()->platformAdmin()->create(),
        );
    }
}

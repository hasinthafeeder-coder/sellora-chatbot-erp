<?php

namespace Tests\Feature\Orders;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Orders\Services\DeliveryFeeResolver;
use App\Domain\Orders\Services\DeliveryFeeRuleService;
use App\Domain\Users\Models\BusinessMembership;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeliveryFeeRuleTest extends TestCase
{
    use RefreshDatabase;

    public function test_location_rule_resolves_before_unknown_and_is_tenant_scoped(): void
    {
        $user = User::factory()->create(['is_platform_admin' => false]);
        $business = app(BusinessService::class)->create([
            'name' => 'Fee Shop',
            'slug' => 'fee-shop',
        ]);
        BusinessMembership::query()->create([
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => 'member',
            'is_active' => true,
        ]);

        $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->post(route('delivery-fees.store'), [
                'match_type' => 'postal',
                'match_value' => '10100',
                'fee_amount' => '350.00',
                'priority' => 10,
            ])
            ->assertRedirect(route('delivery-fees.index'));

        $resolved = app(DeliveryFeeResolver::class)->resolveForCreate($business, [
            'postal_code' => '10100',
        ]);
        $this->assertSame('350.00', $resolved);

        $other = app(BusinessService::class)->create([
            'name' => 'Other Shop',
            'slug' => 'other-fee-shop',
        ]);
        $this->assertNull(app(DeliveryFeeRuleService::class)->resolveAmount($other, postalCode: '10100'));
    }

    public function test_explicit_fee_wins_over_rules(): void
    {
        $business = app(BusinessService::class)->create([
            'name' => 'Explicit Fee Shop',
            'slug' => 'explicit-fee-shop',
        ]);

        app(DeliveryFeeRuleService::class)->create($business, [
            'match_type' => 'islandwide',
            'fee_amount' => '400.00',
            'priority' => 50,
        ]);

        $resolved = app(DeliveryFeeResolver::class)->resolveForCreate($business, [
            'delivery_fee_amount' => '0.00',
        ]);

        $this->assertSame('0.00', $resolved);
    }
}

<?php

namespace Tests\Feature\Business;

use App\Domain\Businesses\Actions\CreateBusiness;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BusinessFoundationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Locked Sellora role constants are not in the repository yet.
     * Tests use an opaque membership role string only — not a business-rule claim.
     */
    private const TEST_ROLE = 'member';

    public function test_business_can_be_created(): void
    {
        $user = User::factory()->create();

        $business = app(CreateBusiness::class)->handle($user, [
            'name' => 'Colombo Boutique',
            'slug' => 'colombo-boutique',
        ], self::TEST_ROLE);

        $this->assertDatabaseHas('businesses', [
            'id' => $business->id,
            'name' => 'Colombo Boutique',
            'slug' => 'colombo-boutique',
        ]);

        $this->assertDatabaseHas('business_memberships', [
            'business_id' => $business->id,
            'user_id' => $user->id,
            'role' => self::TEST_ROLE,
            'is_active' => true,
        ]);
    }

    public function test_business_defaults_are_correct(): void
    {
        $business = app(BusinessService::class)->create([
            'name' => 'Default Shop',
            'slug' => 'default-shop',
        ]);

        $this->assertSame('LKR', $business->currency);
        $this->assertSame('Asia/Colombo', $business->timezone);
        $this->assertTrue($business->is_active);
    }

    public function test_slug_uniqueness_works(): void
    {
        app(BusinessService::class)->create([
            'name' => 'First',
            'slug' => 'shared-slug',
        ]);

        $this->expectException(QueryException::class);

        app(BusinessService::class)->create([
            'name' => 'Second',
            'slug' => 'shared-slug',
        ]);
    }

    public function test_slug_is_derived_from_name_when_omitted(): void
    {
        $business = app(BusinessService::class)->create([
            'name' => 'Kandy Crafts',
        ]);

        $this->assertSame('kandy-crafts', $business->slug);
    }
}

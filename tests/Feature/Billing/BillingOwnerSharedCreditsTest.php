<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Billing\Services\CreditAccountService;
use App\Domain\Billing\Services\CreditAllocationService;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Orders\Support\Money;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Tests\TestCase;

/**
 * Multi-business billing owner, shared credits, and multi-connection uniqueness.
 */
class BillingOwnerSharedCreditsTest extends TestCase
{
    use RefreshDatabase;

    private const ROLE = 'member';

    public function test_one_user_can_own_multiple_businesses_under_same_billing_owner(): void
    {
        $user = User::factory()->create();
        $businesses = app(BusinessService::class);

        $a = $businesses->createWithMembership($user, ['name' => 'Shop A', 'slug' => 'shop-a-owner'], self::ROLE);
        $b = $businesses->createWithMembership($user, ['name' => 'Shop B', 'slug' => 'shop-b-owner'], self::ROLE);

        $this->assertNotNull($a->billing_owner_id);
        $this->assertSame((int) $a->billing_owner_id, (int) $b->billing_owner_id);

        $owner = app(BillingOwnerService::class)->resolveForBusiness($a);
        $this->assertSame((int) $user->id, (int) $owner->owner_user_id);
        $this->assertCount(2, app(BillingOwnerService::class)->businessesForOwner($owner));
    }

    public function test_membership_alone_does_not_grant_billing_owner_access(): void
    {
        $ownerUser = User::factory()->create();
        $member = User::factory()->create();
        $business = app(BusinessService::class)->createWithMembership(
            $ownerUser,
            ['name' => 'Owned Shop', 'slug' => 'owned-shop'],
            self::ROLE
        );
        app(BusinessService::class)->addMembership($business, $member, self::ROLE);

        $owner = app(BillingOwnerService::class)->resolveForBusiness($business);
        $this->assertTrue(app(BillingOwnerService::class)->userOwns($ownerUser, $owner));
        $this->assertFalse(app(BillingOwnerService::class)->userOwns($member, $owner));

        $this->expectException(AccessDeniedHttpException::class);
        app(BillingOwnerService::class)->assertUserOwnsBusinessBilling($member, $business);
    }

    public function test_cross_owner_businesses_do_not_share_credit_pool(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $businessA = app(BusinessService::class)->createWithMembership(
            $userA,
            ['name' => 'A', 'slug' => 'owner-a'],
            self::ROLE
        );
        $businessB = app(BusinessService::class)->createWithMembership(
            $userB,
            ['name' => 'B', 'slug' => 'owner-b'],
            self::ROLE
        );

        app(SubscriptionBillingService::class)->activatePaidPeriod(
            $businessA,
            'sub-a',
            now()->subDay(),
            now()->addMonth()
        );
        app(CreditAllocationService::class)->allocatePurchasedCredits(
            $businessA,
            '100.00',
            'pay-a',
            'purchase-a'
        );

        $balanceA = app(CreditAccountService::class)->balance($businessA, true);
        $balanceB = app(CreditAccountService::class)->balance($businessB, true);

        $this->assertTrue((float) $balanceA['spendable'] >= 100.0);
        $this->assertSame('0.00', $balanceB['spendable']);
        $this->assertNotSame((int) $businessA->billing_owner_id, (int) $businessB->billing_owner_id);
    }

    public function test_usage_from_two_businesses_draws_from_shared_owner_balance(): void
    {
        $user = User::factory()->create();
        $a = app(BusinessService::class)->createWithMembership(
            $user,
            ['name' => 'Shared A', 'slug' => 'shared-a'],
            self::ROLE
        );
        $b = app(BusinessService::class)->createWithMembership(
            $user,
            ['name' => 'Shared B', 'slug' => 'shared-b'],
            self::ROLE
        );

        app(SubscriptionBillingService::class)->activatePaidPeriod(
            $a,
            'sub-shared',
            now()->subDay(),
            now()->addMonth()
        );

        // Welcome credits are per-business into the shared pool; seed a known purchased amount.
        app(CreditAllocationService::class)->allocatePurchasedCredits(
            $a,
            '50.00',
            'pay-shared',
            'purchase-shared'
        );

        $credits = app(CreditAccountService::class);
        $before = $credits->balance($a, true);

        $reservationA = $credits->reserve($a, '10.00', 'res-a-1');
        $reservationB = $credits->reserve($b, '15.00', 'res-b-1');

        $credits->settle($a, $reservationA, '10.00', 'settle-a-1');
        $credits->settle($b, $reservationB, '15.00', 'settle-b-1');

        $afterA = $credits->balance($a, true);
        $afterB = $credits->balance($b, true);

        $this->assertSame($afterA['spendable'], $afterB['spendable']);
        $this->assertSame(
            Money::subtract($before['spendable'], '25.00'),
            $afterA['spendable']
        );
        $this->assertSame((int) $a->billing_owner_id, (int) $reservationA->billing_owner_id);
        $this->assertSame((int) $b->id, (int) $reservationB->business_id);
    }

    public function test_subscription_entitlement_covers_all_owner_businesses(): void
    {
        $user = User::factory()->create();
        $a = app(BusinessService::class)->createWithMembership(
            $user,
            ['name' => 'Sub A', 'slug' => 'sub-a'],
            self::ROLE
        );
        $b = app(BusinessService::class)->createWithMembership(
            $user,
            ['name' => 'Sub B', 'slug' => 'sub-b'],
            self::ROLE
        );

        app(SubscriptionBillingService::class)->activatePaidPeriod(
            $a,
            'sub-cover',
            now()->subDay(),
            now()->addMonth()
        );

        $evalA = app(SubscriptionBillingService::class)->evaluateEligibility($a);
        $evalB = app(SubscriptionBillingService::class)->evaluateEligibility($b);

        $this->assertTrue($evalA['eligible']);
        $this->assertTrue($evalB['eligible']);
        $this->assertSame(1, BillingSubscription::query()->where('billing_owner_id', $a->billing_owner_id)->count());
    }

    public function test_duplicate_active_subscription_activation_is_blocked_for_owner(): void
    {
        $user = User::factory()->create();
        $a = app(BusinessService::class)->createWithMembership(
            $user,
            ['name' => 'Dup A', 'slug' => 'dup-a'],
            self::ROLE
        );
        $b = app(BusinessService::class)->createWithMembership(
            $user,
            ['name' => 'Dup B', 'slug' => 'dup-b'],
            self::ROLE
        );

        app(SubscriptionBillingService::class)->activatePaidPeriod(
            $a,
            'sub-first',
            now()->subDay(),
            now()->addMonth()
        );

        $this->expectException(BillingException::class);
        app(SubscriptionBillingService::class)->activatePaidPeriod(
            $b,
            'sub-second',
            now()->subDay(),
            now()->addMonth()
        );
    }

    public function test_multiple_distinct_facebook_pages_and_whatsapp_phones_can_be_active(): void
    {
        $user = User::factory()->create();
        $business = app(BusinessService::class)->createWithMembership(
            $user,
            ['name' => 'Multi Conn', 'slug' => 'multi-conn'],
            self::ROLE
        );
        $connections = app(PlatformConnectionService::class);

        $page1 = $connections->upsertActiveConnection($business, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'page-1',
            'display_name' => 'Page One',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'tok-1'],
        ]);
        $page2 = $connections->upsertActiveConnection($business, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'page-2',
            'display_name' => 'Page Two',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'tok-2'],
        ]);
        $phone1 = $connections->upsertActiveConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-1',
            'display_name' => 'WA One',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'wa-1', 'phone_number_id' => 'phone-1'],
        ]);
        $phone2 = $connections->upsertActiveConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'phone-2',
            'display_name' => 'WA Two',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'wa-2', 'phone_number_id' => 'phone-2'],
        ]);

        $this->assertCount(2, $connections->listActiveForPlatform($business, PlatformIdentifier::FacebookMessenger));
        $this->assertCount(2, $connections->listActiveForPlatform($business, PlatformIdentifier::WhatsappBusiness));

        $connections->disconnect($page1, $business, confirmed: true);

        $this->assertSame(PlatformConnectionStatus::Disconnected, $page1->fresh()->status);
        $this->assertSame(PlatformConnectionStatus::Connected, $page2->fresh()->status);
        $this->assertSame(PlatformConnectionStatus::Connected, $phone1->fresh()->status);
        $this->assertSame(PlatformConnectionStatus::Connected, $phone2->fresh()->status);
    }

    public function test_same_external_page_cannot_be_claimed_by_another_business(): void
    {
        $userA = User::factory()->create();
        $userB = User::factory()->create();
        $businessA = app(BusinessService::class)->createWithMembership(
            $userA,
            ['name' => 'Claim A', 'slug' => 'claim-a'],
            self::ROLE
        );
        $businessB = app(BusinessService::class)->createWithMembership(
            $userB,
            ['name' => 'Claim B', 'slug' => 'claim-b'],
            self::ROLE
        );
        $connections = app(PlatformConnectionService::class);

        $connections->upsertActiveConnection($businessA, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'page-shared',
            'display_name' => 'Shared',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'tok-a'],
        ]);

        $this->expectException(\InvalidArgumentException::class);
        $connections->upsertActiveConnection($businessB, [
            'platform' => PlatformIdentifier::FacebookMessenger,
            'external_account_id' => 'page-shared',
            'display_name' => 'Shared B',
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['page_access_token' => 'tok-b'],
        ]);
    }
}

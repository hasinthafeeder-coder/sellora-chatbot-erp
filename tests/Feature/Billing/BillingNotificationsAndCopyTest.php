<?php

namespace Tests\Feature\Billing;

use App\Domain\Billing\Enums\PayHereAgreementStatus;
use App\Domain\Billing\Exceptions\BillingException;
use App\Domain\Billing\Jobs\DeliverBillingNotification;
use App\Domain\Billing\Models\BillingNotification;
use App\Domain\Billing\Services\BillingNotificationService;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Billing\Services\SubscriptionPlanCatalog;
use App\Domain\Billing\Services\SubscriptionPricing;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use RuntimeException;
use Tests\Feature\Billing\Concerns\InteractsWithPayHere;
use Tests\TestCase;

/**
 * Billing notification outbox, reminder/retry commands, single price source
 * (P2) and payment-mode dependent public copy (P1-C, P1-E).
 */
class BillingNotificationsAndCopyTest extends TestCase
{
    use InteractsWithPayHere;
    use RefreshDatabase;

    public function test_outbox_deduplicates_and_records_not_sent_when_email_disabled(): void
    {
        $this->configurePayHere();
        $service = app(BillingNotificationService::class);

        $service->notifyCustomer('test_type', 'base-1', 'Customer@Example.test', 'Subject', ['Line']);
        $service->notifyCustomer('test_type', 'base-1', 'customer@example.test', 'Subject', ['Line']);
        $service->notifyCustomer('test_type', 'base-2', 'customer@example.test', 'Subject', ['Line']);
        $service->notifyCustomer('test_type', 'base-3', 'not-an-email', 'Subject', ['Line']);

        $this->assertSame(2, BillingNotification::query()->count());
        $this->assertSame(2, BillingNotification::query()->where('status', BillingNotification::STATUS_NOT_SENT)->count());
        $this->assertSame('customer@example.test', BillingNotification::query()->value('recipient_email'));
    }

    public function test_admin_recipients_fall_back_to_platform_admins(): void
    {
        $this->configurePayHere();
        User::factory()->platformAdmin()->create(['email' => 'ops1@bizbot.test']);
        User::factory()->platformAdmin()->create(['email' => 'ops2@bizbot.test']);
        User::factory()->create(['email' => 'tenant@bizbot.test']);

        app(BillingNotificationService::class)->notifyAdmins('admin_type', 'x', 'S', ['L']);
        $this->assertEqualsCanonicalizing(
            ['ops1@bizbot.test', 'ops2@bizbot.test'],
            BillingNotification::query()->pluck('recipient_email')->all(),
        );

        config(['sellora.notifications.billing_admin_emails' => ['billing@bizbot.test']]);
        app(BillingNotificationService::class)->notifyAdmins('admin_type', 'y', 'S', ['L']);
        $this->assertSame(1, BillingNotification::query()->where('recipient_email', 'billing@bizbot.test')->count());
    }

    public function test_enabled_email_is_marked_accepted_by_transport_not_delivered(): void
    {
        $this->configurePayHere(['sellora.notifications.billing_email_enabled' => true]);
        Mail::fake();

        app(BillingNotificationService::class)->notifyCustomer('test_type', 'base', 'customer@example.test', 'Subject', ['Line']);

        $row = BillingNotification::query()->sole();
        $this->assertSame(BillingNotification::STATUS_SENT, $row->status);
        $this->assertStringStartsWith('Accepted by mail transport', $row->statusLabel());
        $this->assertNotNull($row->sent_at);
    }

    public function test_mail_failure_is_recorded_redacted_and_retried_by_command(): void
    {
        $this->configurePayHere(['sellora.notifications.billing_email_enabled' => true]);
        Mail::shouldReceive('to')->once()->andThrow(new RuntimeException('SMTP down for customer@example.test password=hunter2'));

        app(BillingNotificationService::class)->notifyCustomer('test_type', 'base', 'customer@example.test', 'Subject', ['Line']);

        $row = BillingNotification::query()->sole();
        $this->assertSame(BillingNotification::STATUS_FAILED, $row->status);
        $this->assertSame(1, $row->attempts);
        $this->assertStringNotContainsString('hunter2', (string) $row->last_error);
        $this->assertStringNotContainsString('customer@example.test', (string) $row->last_error);

        // Too recent to retry.
        $this->artisan('sellora:billing-notifications:retry')->assertSuccessful();
        $this->assertSame(1, $row->refresh()->attempts);

        $this->travel(11)->minutes();
        Mail::shouldReceive('to')->once()->andReturnSelf();
        Mail::shouldReceive('send')->once()->andReturnNull();
        $this->artisan('sellora:billing-notifications:retry')->assertSuccessful();
        $row->refresh();
        $this->assertSame(BillingNotification::STATUS_SENT, $row->status);
        $this->assertSame(2, $row->attempts);
    }

    public function test_retry_stops_after_max_attempts(): void
    {
        $this->configurePayHere(['sellora.notifications.billing_email_enabled' => true]);
        Mail::shouldReceive('to')->andThrow(new RuntimeException('down'));

        app(BillingNotificationService::class)->notifyCustomer('test_type', 'base', 'customer@example.test', 'Subject', ['Line']);
        $row = BillingNotification::query()->sole();

        for ($i = 0; $i < 5; $i++) {
            $this->travel(11)->minutes();
            $this->artisan('sellora:billing-notifications:retry')->assertSuccessful();
        }

        $this->assertSame(DeliverBillingNotification::MAX_ATTEMPTS, $row->refresh()->attempts);
        $this->assertSame(BillingNotification::STATUS_FAILED, $row->status);
    }

    public function test_reminder_command_distinguishes_auto_renewal_from_manual_and_dedupes(): void
    {
        $this->configurePayHere();
        [$autoUser, $autoBusiness] = $this->ownerWithBusiness('auto-shop', 'auto@payhere.test');
        [$manualUser, $manualBusiness] = $this->ownerWithBusiness('manual-shop', 'manual@payhere.test');
        [, $farBusiness] = $this->ownerWithBusiness('far-shop', 'far@payhere.test');

        $billing = app(SubscriptionBillingService::class);
        $now = CarbonImmutable::now('UTC');
        $billing->activatePaidPeriod($autoBusiness, 'a', $now->subDays(25), $now->addDays(5), null, 'ref-a');
        $billing->activatePaidPeriod($manualBusiness, 'm', $now->subDays(27), $now->addDays(3), null, 'ref-m');
        $billing->activatePaidPeriod($farBusiness, 'f', $now->subDays(5), $now->addDays(25), null, 'ref-f');
        $this->pendingAgreement($autoBusiness, $autoUser, ['status' => PayHereAgreementStatus::Active, 'subscription_id' => '4200000009']);

        $this->artisan('sellora:billing-renewal-reminders', ['--days' => 7])->assertSuccessful();
        $this->artisan('sellora:billing-renewal-reminders', ['--days' => 7])->assertSuccessful();

        $this->assertSame(1, BillingNotification::query()->where('type', 'upcoming_renewal')->where('recipient_email', 'auto@payhere.test')->count());
        $this->assertSame(1, BillingNotification::query()->where('type', 'subscription_expiring')->where('recipient_email', 'manual@payhere.test')->count());
        $this->assertSame(0, BillingNotification::query()->where('recipient_email', 'far@payhere.test')->count());
        $this->assertSame(2, BillingNotification::query()->count());
        unset($manualUser);
    }

    public function test_legacy_stripe_price_override_conflict_blocks_offering_and_activation(): void
    {
        $this->configurePayHere(['stripe.subscription.display_amount' => '1990.00']);

        $pricing = app(SubscriptionPricing::class);
        $this->assertFalse($pricing->isConsistent());
        $this->assertStringContainsString('STRIPE_SUBSCRIPTION_DISPLAY_AMOUNT', (string) $pricing->configurationError());
        $this->assertSame([], app(SubscriptionPlanCatalog::class)->offeredPlans());
        $this->assertFalse(app(SubscriptionPlanCatalog::class)->payHereRecurringAvailable());

        [$user, $business] = $this->ownerWithBusiness();
        $this->actingAs($user)
            ->get(route('billing.payhere.create'))
            ->assertRedirect(route('billing.usage'));

        // Enquiry activation and new PayHere agreements price from this source.
        $this->expectException(BillingException::class);
        $pricing->amount();
    }

    public function test_matching_legacy_override_is_accepted(): void
    {
        $this->configurePayHere(['stripe.subscription.display_amount' => '2990', 'stripe.subscription.plan_code' => 'sellora_standard']);

        $this->assertTrue(app(SubscriptionPricing::class)->isConsistent());
        $this->assertNotSame([], app(SubscriptionPlanCatalog::class)->offeredPlans());
    }

    public function test_privacy_contact_uses_env_with_fallback(): void
    {
        config(['brand.privacy_contact_email' => 'privacy@bizbot.test', 'brand.contact_email' => 'hello@bizbot.test']);
        $this->get(route('privacy-policy'))
            ->assertOk()
            ->assertSee('data-testid="privacy-contact-email"', false)
            ->assertSee('privacy@bizbot.test')
            ->assertSee('data-testid="privacy-enquiry-data"', false);

        config(['brand.privacy_contact_email' => null, 'brand.contact_email' => 'hello@bizbot.test']);
        $this->get(route('privacy-policy'))->assertSee('hello@bizbot.test');

        config(['brand.privacy_contact_email' => 'not-an-email', 'brand.contact_email' => null]);
        $this->get(route('privacy-policy'))
            ->assertSee('data-testid="privacy-contact-missing"', false)
            ->assertDontSee('data-testid="privacy-contact-email"', false);
    }

    public function test_bank_transfer_mode_copy_never_mentions_stripe(): void
    {
        $this->configurePayHere([
            'payhere.enabled' => false,
            'sellora.billing.subscription_acquisition_mode' => 'enquiry',
        ]);

        foreach ([route('home'), route('terms-of-service'), route('privacy-policy')] as $url) {
            $this->get($url)->assertOk()->assertDontSee('Stripe');
        }

        $this->get(route('home'))->assertSee('bank transfer');
        $this->get(route('terms-of-service'))
            ->assertSee('data-testid="terms-payment-methods"', false)
            ->assertDontSee('PayHere to charge');
    }

    public function test_payhere_mode_copy_describes_recurring_and_bank_transfer(): void
    {
        $this->configurePayHere();

        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('Stripe')
            ->assertSee('PayHere')
            ->assertSee('renews automatically until you cancel');

        $this->get(route('terms-of-service'))
            ->assertOk()
            ->assertDontSee('Stripe')
            ->assertSee('PayHere to charge');
    }

    public function test_payhere_mode_without_credentials_falls_back_to_bank_transfer_copy(): void
    {
        $this->configurePayHere(['payhere.merchant_secret' => null]);

        $this->get(route('home'))
            ->assertOk()
            ->assertDontSee('Pay monthly by card through PayHere')
            ->assertDontSee('Stripe');
    }
}

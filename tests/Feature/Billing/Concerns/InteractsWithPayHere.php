<?php

namespace Tests\Feature\Billing\Concerns;

use App\Domain\Billing\Enums\PayHereAgreementStatus;
use App\Domain\Billing\Models\PayHereAgreement;
use App\Domain\Billing\Services\BillingOwnerService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessService;
use App\Models\User;
use Illuminate\Testing\TestResponse;

/**
 * Synthetic PayHere fixtures. Credentials are test-only dummies; no real
 * merchant account or network endpoint is involved.
 */
trait InteractsWithPayHere
{
    protected const TEST_MERCHANT_ID = '1299999';

    protected const TEST_MERCHANT_SECRET = 'test-only-merchant-secret-not-real';

    protected function configurePayHere(array $overrides = []): void
    {
        config(array_merge([
            'payhere.enabled' => true,
            'payhere.sandbox' => true,
            'payhere.merchant_id' => self::TEST_MERCHANT_ID,
            'payhere.merchant_secret' => self::TEST_MERCHANT_SECRET,
            'payhere.notify_url' => null,
            'payhere.currency' => 'LKR',
            'payhere.api.app_id' => null,
            'payhere.api.app_secret' => null,
            'payhere.renewal_anchor_grace_days' => 7,
            'stripe.enabled' => false,
            'stripe.subscription.enabled' => false,
            'stripe.subscription.display_amount' => null,
            'stripe.subscription.plan_code' => null,
            'stripe.subscription.welcome_credits' => '2000.00',
            'sellora.billing.subscription_plan_code' => 'sellora_standard',
            'sellora.billing.subscription_price_lkr' => '2990.00',
            'sellora.billing.subscription_currency' => 'LKR',
            'sellora.billing.welcome_credit_amount' => '2000.00',
            'sellora.billing.subscription_acquisition_mode' => 'payhere_recurring',
            'sellora.notifications.billing_email_enabled' => false,
            'sellora.notifications.billing_admin_emails' => [],
        ], $overrides));
    }

    protected function configurePayHereApi(): void
    {
        config([
            'payhere.api.app_id' => 'test-app-id',
            'payhere.api.app_secret' => 'test-app-secret-not-real',
        ]);
    }

    /**
     * @return array{0: User, 1: Business}
     */
    protected function ownerWithBusiness(string $slug = 'payhere-shop', string $email = 'owner@payhere.test'): array
    {
        $user = User::factory()->create(['email' => $email, 'name' => 'Kamal Silva']);
        $business = app(BusinessService::class)->create(['name' => 'PayHere Shop '.$slug, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $user, 'member');
        app(BillingOwnerService::class)->resolveForBusiness($business);

        return [$user, $business->refresh()];
    }

    protected function pendingAgreement(Business $business, User $initiator, array $attributes = []): PayHereAgreement
    {
        $owner = app(BillingOwnerService::class)->resolveForBusiness($business);

        return PayHereAgreement::query()->create(array_merge([
            'order_id' => 'SLRTEST'.strtoupper(bin2hex(random_bytes(6))),
            'business_id' => $business->id,
            'billing_owner_id' => $owner->id,
            'initiated_by_user_id' => $initiator->id,
            'plan_code' => 'sellora_standard',
            'amount' => '2990.00',
            'currency' => 'LKR',
            'recurrence' => '1 Month',
            'duration' => 'Forever',
            'environment' => 'sandbox',
            'merchant_id' => self::TEST_MERCHANT_ID,
            'status' => PayHereAgreementStatus::PendingAuthorization,
        ], $attributes));
    }

    protected function payHereSignature(string $orderId, string $amount, string $currency, string $statusCode, string $merchantId = self::TEST_MERCHANT_ID, string $secret = self::TEST_MERCHANT_SECRET): string
    {
        return strtoupper(md5($merchantId.$orderId.$amount.$currency.$statusCode.strtoupper(md5($secret))));
    }

    /**
     * @param  array<string, string>  $overrides
     * @return array<string, string>
     */
    protected function notification(PayHereAgreement $agreement, string $messageType, string $statusCode, array $overrides = []): array
    {
        $fields = array_merge([
            'merchant_id' => self::TEST_MERCHANT_ID,
            'order_id' => $agreement->order_id,
            'payment_id' => '3200000'.random_int(10000, 99999),
            'subscription_id' => '4200000001',
            'payhere_amount' => '2990.00',
            'payhere_currency' => 'LKR',
            'status_code' => $statusCode,
            'status_message' => 'Synthetic test notification',
            'method' => 'VISA',
            'card_holder_name' => 'K SILVA',
            'card_no' => '************1292',
            'card_expiry' => '12/30',
            'recurring' => '1',
            'message_type' => $messageType,
            'item_recurrence' => '1 Month',
            'item_duration' => 'Forever',
            'item_rec_status' => '0',
            'item_rec_date_next' => now('Asia/Colombo')->addMonthNoOverflow()->format('Y-m-d'),
            'item_rec_install_paid' => '1',
        ], $overrides);

        if (! array_key_exists('md5sig', $overrides)) {
            $fields['md5sig'] = $this->payHereSignature(
                $fields['order_id'],
                $fields['payhere_amount'],
                $fields['payhere_currency'],
                $fields['status_code'],
                $fields['merchant_id'],
            );
        }

        return $fields;
    }

    /**
     * @param  array<string, string>  $fields
     */
    protected function postNotify(array $fields): TestResponse
    {
        return $this->post(route('integrations.payhere.notify'), $fields);
    }
}

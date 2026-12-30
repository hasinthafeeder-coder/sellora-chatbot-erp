<?php

namespace Tests\Feature\Billing;

use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Data\AiProviderResponse;
use App\Domain\AI\Data\AiTokenUsage;
use App\Domain\Billing\Models\AiProviderUsageAttempt;
use App\Domain\Billing\Models\BillingCreditAllocation;
use App\Domain\Billing\Models\BillingLowCreditNotification;
use App\Domain\Billing\Models\BillingNotification;
use App\Domain\Billing\Models\BillingSubscription;
use App\Domain\Billing\Services\AiPriceSyncService;
use App\Domain\Billing\Services\AiUsageEligibilityService;
use App\Domain\Billing\Services\CreditAccountService;
use App\Domain\Billing\Services\CreditAllocationService;
use App\Domain\Billing\Services\LowCreditNotificationService;
use App\Domain\Billing\Services\SubscriptionBillingService;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\BusinessService;
use App\Domain\Chatbot\Enums\PlatformConnectionStatus;
use App\Domain\Chatbot\Enums\PlatformIdentifier;
use App\Domain\Chatbot\Jobs\ProcessPlatformWebhookEvent;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Chatbot\Models\PlatformWebhookEvent;
use App\Domain\Chatbot\Services\PlatformConnectionService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Models\Message;
use App\Domain\Media\Contracts\AudioTranscriptionInterface;
use App\Models\User;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ActivatesChatbot;
use Tests\Support\MocksAiProvider;
use Tests\TestCase;

/**
 * T4: AI stops after expiry or without credits, real usage is charged, owners are warned.
 *
 * Prices are chosen so one call reserves LKR 6.60 and the mocked reply costs LKR 9.24.
 */
class CreditLimitsTest extends TestCase
{
    use ActivatesChatbot;
    use MocksAiProvider;
    use RefreshDatabase;

    private const CUSTOMER = '94771112222';

    /** @var list<string> */
    private array $aiCalls = [];

    private ?Closure $onMediaDownload = null;

    private int $outboundCounter = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sellora.billing.credit_metering_enabled' => true,
            'sellora.billing.credit_metering_enforcement' => true,
            'sellora.billing.ai_eligibility_enforcement' => false,
            'sellora.billing.credit_conversion_multiplier' => '2.2',
            'sellora.billing.welcome_credit_amount' => '2000.00',
            'sellora.billing.renewal_credit_amount' => '1500.00',
            'sellora.billing.low_credit_threshold_percent' => 90,
            'sellora.notifications.billing_email_enabled' => false,
            'ai.default' => 'gemini',
            'ai.gemini.model' => 'model-a',
            'ai.vision_enabled' => true,
            'ai.transcription_driver' => 'gemini',
            'ai.gateway.sleep_enabled' => false,
            'ai_pricing' => [
                'version' => 'v1',
                'reservation' => ['input_tokens' => 10000, 'output_tokens' => 0],
                'models' => ['model-a' => ['input' => '1.00', 'output' => '2.00']],
            ],
            'meta.app_id' => 'test-app-id',
            'meta.app_secret' => 'test-app-secret',
            'meta.graph_version' => 'v21.0',
            'meta.whatsapp.customer_service_window_hours' => 24,
        ]);

        $this->travelTo(CarbonImmutable::parse('2027-02-01 06:00:00', 'UTC'));
        app(AiPriceSyncService::class)->sync('300');
        Storage::fake('inbound_chat_media');

        Http::fake(function (Request $request) {
            if (str_contains($request->url(), 'fbcdn.net')) {
                if ($this->onMediaDownload !== null) {
                    ($this->onMediaDownload)();
                }

                return Http::response(str_contains($request->url(), 'image') ? $this->jpegBytes() : 'OggS-fake-audio-bytes');
            }

            if (preg_match('#/media-(image|audio)$#', $request->url(), $matches) === 1) {
                return Http::response([
                    'url' => 'https://scontent.xx.fbcdn.net/v/'.$matches[1].'.bin',
                    'mime_type' => $matches[1] === 'image' ? 'image/jpeg' : 'audio/ogg',
                ]);
            }

            $id = 'out-'.(++$this->outboundCounter);

            return Http::response(['messages' => [['id' => $id]]]);
        });

        $this->fakeAi();
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function messages(): array
    {
        return [
            'text' => [['type' => 'text', 'text' => ['body' => 'Hi']]],
            'image' => [['type' => 'image', 'image' => ['id' => 'media-image']]],
            'voice' => [['type' => 'audio', 'audio' => ['id' => 'media-audio']]],
        ];
    }

    /**
     * @return array<string, array{array<string, mixed>}>
     */
    public static function mediaMessages(): array
    {
        return array_diff_key(self::messages(), ['text' => true]);
    }

    public function test_reply_is_charged_at_its_real_cost_even_above_the_reservation(): void
    {
        [$business, $connection] = $this->paidTenant('charged');

        $this->receive($connection, 'in-1', ['type' => 'text', 'text' => ['body' => 'Hi']]);

        $this->assertSame(['answer', 'extraction'], $this->aiCalls);
        $charged = AiProviderUsageAttempt::query()->whereNotNull('customer_credit_debit_lkr')->sole();
        // (10000 × 1 + (1000 output + 1000 thinking) × 2) / 1M × 300 × 2.2
        $this->assertSame('9.24', (string) $charged->customer_credit_debit_lkr);
        $this->assertSame(1000, (int) $charged->thinking_tokens);

        $balance = $this->balance($business);
        $this->assertSame('1990.76', $balance['spendable']);
        $this->assertSame('9.24', $balance['used']);
        $this->assertSame('0.00', $balance['reserved']);
        $this->assertSame(0, BillingLowCreditNotification::query()->count());
    }

    public function test_last_reply_takes_what_is_left_and_never_goes_negative(): void
    {
        [$business, $connection] = $this->paidTenant('last-credits');
        $this->leaveCredits($business, '7.00');

        $this->receive($connection, 'in-1', ['type' => 'text', 'text' => ['body' => 'Hi']]);

        // Extraction finds no credits left and is skipped.
        $this->assertSame(['answer'], $this->aiCalls);
        $charged = AiProviderUsageAttempt::query()->whereNotNull('customer_credit_debit_lkr')->sole();
        $this->assertSame('7.00', (string) $charged->customer_credit_debit_lkr);
        $this->assertSame('2.24', $charged->diagnostic_metadata['credit_shortfall_lkr']);
        $this->assertSame('0.00', $this->balance($business)['total_available']);
        $this->assertSame(1, BillingNotification::query()->where('type', 'ai_credits_exhausted')->count());
        $this->assertCount(1, $this->customerSends());
    }

    public function test_reservation_extension_merges_holds_across_allocations(): void
    {
        [$business] = $this->paidTenant('merge');
        $this->leaveCredits($business, '10.00');
        app(CreditAllocationService::class)->allocatePurchasedCredits($business, '50.00', 'TX', 'tx');
        $account = app(CreditAccountService::class);

        $reservation = $account->reserve($business, '6.00', 'merge');
        $reservation = $account->extendReservation($business, $reservation, '14.00');

        $this->assertSame('20.00', (string) $reservation->reserved_amount);
        $this->assertSame(['10.00', '10.00'], array_column($reservation->allocation_holds, 'amount'));

        $account->settle($business, $reservation, '15.00', 'merge-settle');
        $balance = $this->balance($business);
        $this->assertSame('45.00', $balance['spendable']);
        $this->assertSame('0.00', $balance['reserved']);
    }

    /**
     * @param  array<string, mixed>  $message
     */
    #[DataProvider('messages')]
    public function test_expired_tenant_gets_no_ai_download_reply_or_handover(array $message): void
    {
        [$business, $connection] = $this->paidTenant('expired');
        $this->travel(32)->days();
        $this->assertSame('2000.00', $this->balance($business)['spendable']);

        $this->receive($connection, 'in-1', $message);

        $this->assertBlocked('subscription_expired');
        Http::assertNothingSent();

        // Paying again starts AI again for new messages.
        $this->pay($business, 'renewal');
        $this->receive($connection, 'in-2', ['type' => 'text', 'text' => ['body' => 'Back?']]);
        $this->assertSame(['answer', 'extraction'], $this->aiCalls);
        $this->assertCount(1, $this->customerSends());
    }

    /**
     * @param  array<string, mixed>  $message
     */
    #[DataProvider('messages')]
    public function test_tenant_below_one_call_of_credit_is_paused_and_warned_once(array $message): void
    {
        [$business, $connection, $owner] = $this->paidTenant('empty');
        $this->leaveCredits($business, '6.59');

        $this->receive($connection, 'in-1', $message);
        $this->receive($connection, 'in-2', $message);

        $this->assertBlocked('insufficient_credits', messages: 2);
        Http::assertNothingSent();

        $notice = BillingNotification::query()->sole();
        $this->assertSame('ai_credits_exhausted', $notice->type);
        $this->assertSame($owner->email, $notice->recipient_email);
    }

    #[DataProvider('messages')]
    public function test_no_prices_means_no_ai(array $message): void
    {
        [, $connection] = $this->paidTenant('no-prices');
        config(['ai.gemini.model' => 'unpriced-model']);

        $this->receive($connection, 'in-1', $message);

        $this->assertBlocked('unsafe_reservation_estimate');
        Http::assertNothingSent();
    }

    public function test_business_without_an_owner_is_blocked_instead_of_failing(): void
    {
        $business = app(BusinessService::class)->create(['name' => 'Nobody', 'slug' => 'nobody']);

        $result = app(AiUsageEligibilityService::class)->evaluate($business);

        $this->assertFalse($result['eligible']);
        $this->assertSame('no_billing_owner', $result['code']);
    }

    public function test_credits_used_up_after_the_first_check_pause_without_handover(): void
    {
        [$business, $connection] = $this->paidTenant('race');

        // The product catalog is read after the first check and before the AI call.
        $drained = false;
        DB::listen(function (QueryExecuted $query) use ($business, &$drained): void {
            if (! $drained && str_contains($query->sql, 'from "products"')) {
                $drained = true;
                $this->leaveCredits($business, '1.00');
            }
        });

        $this->receive($connection, 'in-1', ['type' => 'text', 'text' => ['body' => 'Hi']]);

        $this->assertTrue($drained);
        $this->assertBlocked('insufficient_credits');
        $this->assertNull(data_get(Message::query()->where('role', 'customer')->sole()->metadata, 'ai_error'));
    }

    /**
     * @param  array<string, mixed>  $message
     */
    #[DataProvider('mediaMessages')]
    public function test_expiry_during_a_media_download_stops_the_ai_call(array $message): void
    {
        [, $connection] = $this->paidTenant('mid-download');
        $this->onMediaDownload = fn () => $this->travel(32)->days();

        $this->receive($connection, 'in-1', $message);

        $this->assertBlocked('subscription_expired');
        $this->assertSame([], $this->customerSends());
    }

    public function test_low_credit_warning_is_sent_once_and_clears_after_a_top_up(): void
    {
        [$business, , $owner] = $this->paidTenant('low');
        $warnings = app(LowCreditNotificationService::class);

        $this->leaveCredits($business, '200.01');
        $this->assertNull($warnings->maybeNotify($business));

        $this->leaveCredits($business, '200.00');
        $first = $warnings->maybeNotify($business);
        $this->assertSame($first?->id, $warnings->maybeNotify($business)?->id);

        $notice = BillingNotification::query()->sole();
        $this->assertSame('ai_credits_low', $notice->type);
        $this->assertSame($owner->email, $notice->recipient_email);
        $this->dashboard($owner, $business)->assertSee('data-testid="dashboard-credits-low"', false);

        app(CreditAllocationService::class)->allocatePurchasedCredits($business, '1000.00', 'TX', 'tx');

        $this->assertNull($warnings->maybeNotify($business));
        $this->dashboard($owner, $business)
            ->assertDontSee('data-testid="dashboard-credits-low"', false)
            ->assertDontSee('data-testid="dashboard-ai-paused"', false)
            ->assertDontSee('AI eligibility gap');

        // The top-up starts a new cycle, so the owner can be warned again.
        $this->leaveCredits($business, '100.00');
        $warnings->maybeNotify($business);
        $this->assertSame(2, BillingNotification::query()->where('type', 'ai_credits_low')->count());
    }

    public function test_credits_lost_by_expiry_are_reported_and_shown(): void
    {
        [$business, $connection, $owner] = $this->paidTenant('credits-expired');
        BillingCreditAllocation::query()->update(['expires_at' => now()->subMinute()]);

        $this->receive($connection, 'in-1', ['type' => 'text', 'text' => ['body' => 'Hi']]);

        $this->assertBlocked('insufficient_credits');
        $this->assertSame('ai_credits_exhausted', BillingNotification::query()->sole()->type);
        $this->dashboard($owner, $business)->assertSee('data-testid="dashboard-ai-paused"', false);
    }

    public function test_expired_subscription_with_credits_is_not_called_low(): void
    {
        [$business] = $this->paidTenant('not-low');
        $this->travel(32)->days();

        $this->assertSame(LowCreditNotificationService::OK, app(LowCreditNotificationService::class)->status($business)['state']);
    }

    public function test_one_tenant_running_out_never_affects_another(): void
    {
        [$businessA, $connectionA, $ownerA] = $this->paidTenant('tenant-a');
        [$businessB, $connectionB] = $this->paidTenant('tenant-b');
        $this->leaveCredits($businessA, '0.00');

        $this->receive($connectionA, 'in-a', ['type' => 'text', 'text' => ['body' => 'Hi A']]);
        $this->assertSame([], $this->aiCalls);

        $this->receive($connectionB, 'in-b', ['type' => 'text', 'text' => ['body' => 'Hi B']]);
        $this->assertSame(['answer', 'extraction'], $this->aiCalls);

        $this->assertSame('0.00', $this->balance($businessA)['total_available']);
        $this->assertSame('1990.76', $this->balance($businessB)['spendable']);
        $this->assertSame([$businessB->id], AiProviderUsageAttempt::query()->distinct()->pluck('business_id')->all());
        $this->assertSame([$ownerA->email], BillingNotification::query()->pluck('recipient_email')->all());

        $sends = $this->customerSends();
        $this->assertCount(1, $sends);
        $this->assertStringContainsString('/acct-tenant-b/', $sends[0]);

        $reservation = app(CreditAccountService::class)->reserve($businessB, '5.00', 'b-hold');
        $this->expectExceptionMessage('Reservation does not belong to this business.');
        app(CreditAccountService::class)->extendReservation($businessA, $reservation, '1.00');
    }

    private function assertBlocked(string $code, int $messages = 1): void
    {
        $this->assertSame([], $this->aiCalls);
        $this->assertSame(0, Message::query()->where('role', 'assistant')->count());
        $this->assertSame($messages, Message::query()->where('role', 'customer')->count());
        $this->assertSame(ConversationStatus::AiHandling, Conversation::query()->sole()->status);
        $codes = Message::query()->get()->pluck('metadata.ai_eligibility_code')->filter()->unique()->values()->all();
        $this->assertSame([$code], $codes);
    }

    private function dashboard(User $user, Business $business)
    {
        return $this->actingAs($user)
            ->withSession([BusinessContext::SESSION_KEY => $business->id])
            ->get(route('dashboard'))
            ->assertOk();
    }

    /**
     * @return array<string, mixed>
     */
    private function balance(Business $business): array
    {
        return app(CreditAccountService::class)->balance($business);
    }

    private function leaveCredits(Business $business, string $amount): void
    {
        $account = app(CreditAccountService::class);
        $extra = bcsub($account->balance($business)['spendable'], $amount, 2);
        $key = 'drain-'.uniqid();
        $account->settle($business, $account->reserve($business, $extra, $key), $extra, $key);
    }

    private function pay(Business $business, string $key): BillingSubscription
    {
        return app(SubscriptionBillingService::class)->activateNextPaidPeriod(
            business: $business,
            idempotencyKey: $key,
            paidAmount: '2990.00',
            paidCurrency: 'LKR',
            paymentReference: 'ref-'.$key,
            paymentMethod: 'manual_bank_transfer',
        );
    }

    /**
     * @return array{Business, PlatformConnection, User}
     */
    private function paidTenant(string $slug): array
    {
        $owner = User::factory()->create();
        $business = app(BusinessService::class)->create(['name' => $slug, 'slug' => $slug]);
        app(BusinessService::class)->addMembership($business, $owner, 'member');
        $business->refresh();
        $this->activateChatbot($business);
        $this->pay($business, 'first-'.$slug);

        $connection = app(PlatformConnectionService::class)->recordConnection($business, [
            'platform' => PlatformIdentifier::WhatsappBusiness,
            'external_account_id' => 'acct-'.$slug,
            'display_name' => $slug,
            'status' => PlatformConnectionStatus::Connected,
            'credentials' => ['access_token' => 'EAAG-test-token', 'phone_number_id' => 'acct-'.$slug],
            'webhook_subscribed' => true,
            'outbound_enabled' => true,
        ]);

        return [$business, $connection, $owner];
    }

    private function fakeAi(): void
    {
        $provider = Mockery::mock(AIProviderInterface::class);
        $provider->shouldReceive('name')->andReturn('gemini');
        $provider->shouldReceive('supportsVision')->andReturn(true);
        $provider->shouldReceive('complete')->andReturnUsing(function (string $systemPrompt): AiProviderResponse {
            if ($this->isOrderExtractionPrompt($systemPrompt)) {
                $this->aiCalls[] = 'extraction';

                return $this->notReadyExtractionResponse();
            }

            $this->aiCalls[] = 'answer';

            return new AiProviderResponse(
                text: 'Hello there',
                provider: 'gemini',
                model: 'model-a-dated-alias',
                usage: AiTokenUsage::providerReported(['input' => 10000, 'output' => 1000, 'thinking' => 1000, 'total' => 12000]),
            );
        });

        $this->bindMockedAiProvider($provider);
        $this->app->forgetInstance(AudioTranscriptionInterface::class);
    }

    /**
     * @return list<string>
     */
    private function customerSends(): array
    {
        return Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/messages'))
            ->map(fn (array $pair): string => $pair[0]->url())
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function receive(PlatformConnection $connection, string $id, array $message): void
    {
        $event = PlatformWebhookEvent::query()->create([
            'platform' => $connection->platform,
            'platform_connection_id' => $connection->id,
            'business_id' => $connection->business_id,
            'dedupe_key' => 'whatsapp:'.uniqid('evt_', true),
            'status' => 'accepted',
            'payload' => [
                'object' => 'whatsapp_business_account',
                'entry' => [[
                    'id' => 'waba-1',
                    'changes' => [[
                        'field' => 'messages',
                        'value' => [
                            'messaging_product' => 'whatsapp',
                            'metadata' => ['display_phone_number' => '15550001111', 'phone_number_id' => $connection->external_account_id],
                            'contacts' => [['profile' => ['name' => 'Customer'], 'wa_id' => self::CUSTOMER]],
                            'messages' => [['id' => $id, 'from' => self::CUSTOMER, 'timestamp' => (string) time()] + $message],
                        ],
                    ]],
                ]],
            ],
            'received_at' => now(),
        ]);

        app()->call([new ProcessPlatformWebhookEvent($event->id), 'handle']);
    }

    private function jpegBytes(): string
    {
        return (string) base64_decode(
            '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAP//////////////////////////////////////////////////////////////////////////////////////wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAAA//EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AN//Z',
            true,
        );
    }
}

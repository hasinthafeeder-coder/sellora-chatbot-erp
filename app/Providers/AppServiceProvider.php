<?php

namespace App\Providers;

use App\Domain\AI\Contracts\AiGatewayInterface;
use App\Domain\AI\Contracts\AIProviderInterface;
use App\Domain\AI\Providers\GeminiProvider;
use App\Domain\AI\Services\AiGateway;
use App\Domain\Billing\Models\BillingPlan;
use App\Domain\Billing\Services\StripeClientFactory;
use App\Domain\Businesses\Models\Business;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Chatbot\Integrations\WhatsApp\WhatsAppCloudApiClient;
use App\Domain\Chatbot\Models\BusinessFaq;
use App\Domain\Chatbot\Models\BusinessFaqPendingQuestion;
use App\Domain\Chatbot\Models\BusinessKnowledge;
use App\Domain\Chatbot\Models\ChatbotSetting;
use App\Domain\Chatbot\Models\PlatformConnection;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Couriers\Services\CourierProviderRegistry;
use App\Domain\Customers\Models\Customer;
use App\Domain\Expenses\Models\Expense;
use App\Domain\Integrations\Feeder\Models\FeederConnection;
use App\Domain\Inventory\Models\StockMovement;
use App\Domain\Media\Contracts\AudioTranscriptionInterface;
use App\Domain\Media\Contracts\ProviderMediaDownloaderInterface;
use App\Domain\Media\Services\GeminiAudioTranscriptionService;
use App\Domain\Media\Services\MockAudioTranscriptionService;
use App\Domain\Media\Services\UnavailableAudioTranscriptionService;
use App\Domain\Orders\Models\Order;
use App\Domain\Products\Models\Category;
use App\Domain\Products\Models\Product;
use App\Domain\Purchases\Models\Purchase;
use App\Domain\StaffInbox\Models\StaffInboxItem;
use App\Domain\Suppliers\Models\Supplier;
use App\Domain\Users\Enums\BusinessPermission;
use App\Http\View\Composers\WorkspaceComposer;
use App\Models\User;
use App\Policies\BillingPlanPolicy;
use App\Policies\BusinessFaqPolicy;
use App\Policies\BusinessKnowledgePolicy;
use App\Policies\BusinessPolicy;
use App\Policies\CategoryPolicy;
use App\Policies\ChatbotSettingPolicy;
use App\Policies\ConversationPolicy;
use App\Policies\CustomerPolicy;
use App\Policies\ExpensePolicy;
use App\Policies\FeederConnectionPolicy;
use App\Policies\OrderPolicy;
use App\Policies\PlatformConnectionPolicy;
use App\Policies\ProductPolicy;
use App\Policies\PurchasePolicy;
use App\Policies\StaffInboxItemPolicy;
use App\Policies\StockMovementPolicy;
use App\Policies\SupplierPolicy;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use InvalidArgumentException;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->scoped(BusinessContext::class);
        $this->app->scoped(ModuleEntitlementService::class);
        $this->app->singleton(StripeClientFactory::class);

        $this->app->singleton(AIProviderInterface::class, function (): AIProviderInterface {
            $provider = config('ai.default', 'gemini');

            return match ($provider) {
                'gemini' => new GeminiProvider,
                default => throw new InvalidArgumentException(
                    "Unsupported AI provider [{$provider}]. Only 'gemini' is available in this phase."
                ),
            };
        });

        $this->app->singleton(AiGatewayInterface::class, AiGateway::class);

        $this->app->singleton(AudioTranscriptionInterface::class, function (): AudioTranscriptionInterface {
            $driver = (string) config('ai.transcription_driver', 'unavailable');

            return match ($driver) {
                'mock' => new MockAudioTranscriptionService,
                'gemini' => $this->app->make(GeminiAudioTranscriptionService::class),
                default => new UnavailableAudioTranscriptionService,
            };
        });

        $this->app->bind(ProviderMediaDownloaderInterface::class, WhatsAppCloudApiClient::class);

        // Courier adapters register here when documented provider integrations exist.
        $this->app->singleton(CourierProviderRegistry::class, function (): CourierProviderRegistry {
            return new CourierProviderRegistry;
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        JsonResource::withoutWrapping();

        Gate::policy(BillingPlan::class, BillingPlanPolicy::class);
        Gate::policy(Business::class, BusinessPolicy::class);
        Gate::policy(Conversation::class, ConversationPolicy::class);
        Gate::policy(ChatbotSetting::class, ChatbotSettingPolicy::class);
        Gate::policy(BusinessKnowledge::class, BusinessKnowledgePolicy::class);
        Gate::policy(BusinessFaq::class, BusinessFaqPolicy::class);
        Gate::policy(BusinessFaqPendingQuestion::class, BusinessFaqPolicy::class);
        Gate::policy(PlatformConnection::class, PlatformConnectionPolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(Category::class, CategoryPolicy::class);
        Gate::policy(Customer::class, CustomerPolicy::class);
        Gate::policy(Supplier::class, SupplierPolicy::class);
        Gate::policy(Purchase::class, PurchasePolicy::class);
        Gate::policy(Expense::class, ExpensePolicy::class);
        Gate::policy(FeederConnection::class, FeederConnectionPolicy::class);
        Gate::policy(StockMovement::class, StockMovementPolicy::class);
        Gate::policy(Order::class, OrderPolicy::class);
        Gate::policy(StaffInboxItem::class, StaffInboxItemPolicy::class);

        // Lets controllers and Blade check a role permission directly: $this->authorize('reports.view').
        foreach (BusinessPermission::cases() as $permission) {
            Gate::define(
                $permission->value,
                fn (User $user): bool => app(BusinessContext::class)->allows($user, $permission),
            );
        }

        View::composer([
            'layouts.app',
            'components.layout.app',
            // Sidebar is a nested Blade component and does not inherit parent
            // composer data — register it explicitly so eligible-business nav
            // filtering can show tenant modules (not only Dashboard).
            'components.layout.sidebar',
            'components.layout.top-bar',
            'components.layout.business-switcher',
            'components.layout.user-menu',
            'dashboard.index',
        ], WorkspaceComposer::class);

        $this->configureTrustedProxies();
        $this->configureRateLimiting();
    }

    /**
     * Opt-in only (config/trustedproxy.php). With no proxies configured the
     * framework default is unchanged.
     */
    private function configureTrustedProxies(): void
    {
        $proxies = array_values(array_filter(array_map('trim', explode(',', (string) config('trustedproxy.proxies')))));

        if ($proxies !== []) {
            TrustProxies::at($proxies === ['*'] ? '*' : $proxies);
        }
    }

    /**
     * Chat/AI abuse protection.
     *
     * Conservative default: 20 authenticated requests per minute per user
     * (create conversation, show conversation, send message).
     */
    private function configureRateLimiting(): void
    {
        RateLimiter::for('chat', function (Request $request) {
            $maxAttempts = max(1, (int) config('ai.chat_rate_limit_per_minute', 20));

            return Limit::perMinute($maxAttempts)->by(
                'chat:'.($request->user()?->getAuthIdentifier() ?? $request->ip())
            );
        });

        // Auth surfaces (sign-in / register / admin sign-in): IP-scoped abuse protection.
        // Credential-level lockout remains in LoginRequest (email|ip key).
        RateLimiter::for('auth', function (Request $request) {
            return Limit::perMinute(10)->by('auth:'.$request->ip());
        });

        // Reset link requests: the per-email cap stops mailbox flooding from many IPs. It counts
        // unknown emails too, so a 429 says nothing about whether an account exists.
        RateLimiter::for('password-reset-link', function (Request $request) {
            $email = $request->input('email');
            $emailKey = hash('sha256', Str::lower(trim(is_string($email) ? $email : '')));

            return [
                Limit::perMinute(5)->by('password-reset-link:min:'.$request->ip()),
                Limit::perHour(20)->by('password-reset-link:hour:'.$request->ip()),
                Limit::perHour(5)->by('password-reset-link:email:'.$emailKey),
            ];
        });

        RateLimiter::for('password-reset', function (Request $request) {
            return [
                Limit::perMinute(5)->by('password-reset:min:'.$request->ip()),
                Limit::perHour(20)->by('password-reset:hour:'.$request->ip()),
            ];
        });

        // Team invitation emails: capped per sender and per recipient, so the form cannot flood a mailbox.
        // Keyed by user because throttling runs before the business context is resolved.
        RateLimiter::for('team-invitation-send', function (Request $request) {
            $email = $request->input('email');
            $emailKey = hash('sha256', Str::lower(trim(is_string($email) ? $email : '')));

            return [
                Limit::perHour(20)->by('team-invitation-send:user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())),
                Limit::perHour(5)->by('team-invitation-send:email:'.$emailKey),
            ];
        });

        RateLimiter::for('team-invitation-open', function (Request $request) {
            return Limit::perMinute(30)->by('team-invitation-open:'.$request->ip());
        });

        // Workspace global search: debounced typeahead, so more generous than chat.
        RateLimiter::for('workspace-search', function (Request $request) {
            return Limit::perMinute(60)->by(
                'workspace-search:'.($request->user()?->getAuthIdentifier() ?? $request->ip())
            );
        });

        // Meta OAuth / connection lifecycle: keep abuse low without blocking legitimate retries.
        RateLimiter::for('meta-oauth', function (Request $request) {
            return Limit::perMinute(20)->by(
                'meta-oauth:'.($request->user()?->getAuthIdentifier() ?? $request->ip())
            );
        });

        // Public subscription enquiry form: unauthenticated write surface, so IP-scoped burst + hourly caps.
        RateLimiter::for('subscription-enquiry', function (Request $request) {
            return [
                Limit::perMinute(5)->by('subscription-enquiry:min:'.$request->ip()),
                Limit::perHour(20)->by('subscription-enquiry:hour:'.$request->ip()),
            ];
        });

        // Meta webhook: throttled before signature verification to bound unsigned floods.
        RateLimiter::for('meta-webhook', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('meta.webhook_rate_limit_per_minute', 600)))
                ->by('meta-webhook:'.$request->ip());
        });

        // Meta deauthorize / data-deletion callbacks and public status pages.
        RateLimiter::for('meta-callback', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('meta.callback_rate_limit_per_minute', 60)))
                ->by('meta-callback:'.$request->ip());
        });

        // PayHere notify_url: server-to-server, signature verified. Keyed by client IP, so
        // behind a proxy/CDN TrustProxies must be configured or all traffic shares one bucket.
        RateLimiter::for('payhere-notify', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('payhere.notify_rate_limit_per_minute', 120)))
                ->by('payhere-notify:'.$request->ip());
        });

        // Feeder delivery webhook: server-to-server, HMAC verified. Keyed by client IP (see above).
        RateLimiter::for('feeder-webhook', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('feeder.webhook_rate_limit_per_minute', 120)))
                ->by('feeder-webhook:'.$request->ip());
        });
    }
}

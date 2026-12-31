<?php

use App\Http\Controllers\Admin\AdminLandingController;
use App\Http\Controllers\Admin\BillingAssignmentController;
use App\Http\Controllers\Admin\BillingPlanController;
use App\Http\Controllers\Admin\BillingProfitabilityController;
use App\Http\Controllers\Admin\BillingUsageController as AdminBillingUsageController;
use App\Http\Controllers\Admin\BusinessDirectoryController;
use App\Http\Controllers\Admin\BusinessModuleAccessController;
use App\Http\Controllers\Admin\CreditTopUpController;
use App\Http\Controllers\Admin\PlatformAnalyticsController;
use App\Http\Controllers\Admin\StripeBillingHealthController;
use App\Http\Controllers\Admin\SubscriptionBillingController as AdminSubscriptionBillingController;
use App\Http\Controllers\Admin\SubscriptionEnquiryController as AdminSubscriptionEnquiryController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\Auth\TeamInvitationController;
use App\Http\Controllers\Chat\ConversationController;
use App\Http\Controllers\Chat\MessageController;
use App\Http\Controllers\Integrations\CommerceWebhookController;
use App\Http\Controllers\Integrations\FeederWebhookController;
use App\Http\Controllers\Integrations\MetaOAuthController;
use App\Http\Controllers\Integrations\MetaUserDataCallbackController;
use App\Http\Controllers\Integrations\MetaWebhookController;
use App\Http\Controllers\Integrations\PayHereNotifyController;
use App\Http\Controllers\Integrations\StripeWebhookController;
use App\Http\Controllers\Marketing\LandingController;
use App\Http\Controllers\Marketing\SubscriptionEnquiryController;
use App\Http\Controllers\Workspace\BankTransferController;
use App\Http\Controllers\Workspace\BillingCheckoutController;
use App\Http\Controllers\Workspace\BillingUsageController;
use App\Http\Controllers\Workspace\BusinessController;
use App\Http\Controllers\Workspace\BusinessFaqController;
use App\Http\Controllers\Workspace\BusinessKnowledgeController;
use App\Http\Controllers\Workspace\CategoryController;
use App\Http\Controllers\Workspace\ChatbotAnalyticsController;
use App\Http\Controllers\Workspace\ChatbotControlCenterController;
use App\Http\Controllers\Workspace\CommerceConnectionController;
use App\Http\Controllers\Workspace\ConversationInboxController;
use App\Http\Controllers\Workspace\ConversationsProofController;
use App\Http\Controllers\Workspace\CustomerController;
use App\Http\Controllers\Workspace\DashboardController;
use App\Http\Controllers\Workspace\DeliveryFeeRuleController;
use App\Http\Controllers\Workspace\ExpenseController;
use App\Http\Controllers\Workspace\FeederConnectionController;
use App\Http\Controllers\Workspace\FollowUpSettingsController;
use App\Http\Controllers\Workspace\InventoryController;
use App\Http\Controllers\Workspace\MetaConversionsController;
use App\Http\Controllers\Workspace\MetaMarketingController;
use App\Http\Controllers\Workspace\OrderController;
use App\Http\Controllers\Workspace\OrderDeliveryController;
use App\Http\Controllers\Workspace\OrderPaymentController;
use App\Http\Controllers\Workspace\OrderQuantityResolutionController;
use App\Http\Controllers\Workspace\OrderReturnReceiptController;
use App\Http\Controllers\Workspace\PayHereSubscriptionController;
use App\Http\Controllers\Workspace\ProductController;
use App\Http\Controllers\Workspace\ProductImageController;
use App\Http\Controllers\Workspace\PurchaseController;
use App\Http\Controllers\Workspace\ReportController;
use App\Http\Controllers\Workspace\SalesController;
use App\Http\Controllers\Workspace\SettingsController;
use App\Http\Controllers\Workspace\StaffInboxController;
use App\Http\Controllers\Workspace\SupplierController;
use App\Http\Controllers\Workspace\SwitchBusinessController;
use App\Http\Controllers\Workspace\TeamController;
use App\Http\Controllers\Workspace\WorkspaceSearchController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Sellora Workspace (Blade)
|--------------------------------------------------------------------------
|
| Laravel owns workspace routing. Controllers stay thin; domain logic remains
| in application/domain services. Placeholder pages contain no business data.
|
| Session authentication: guests are redirected to sign-in. Workspace and
| chat APIs require an authenticated server session plus verified membership
| for business-scoped routes (BusinessContext).
|
*/

/*
|--------------------------------------------------------------------------
| Public marketing site (BizBot by FeederGlobal)
|--------------------------------------------------------------------------
|
| Guests and authenticated users may view the landing page. Authenticated
| workspace routes remain under /dashboard and related paths.
|
*/
Route::get('/', LandingController::class)->name('home');

/*
| Subscription enquiries (no payment gateway). Guests and signed-in users may enquire;
| business linkage for signed-in users comes only from verified BusinessContext.
*/
Route::get('/pricing/enquire', [SubscriptionEnquiryController::class, 'create'])
    ->name('subscription-enquiries.create');
Route::post('/pricing/enquire', [SubscriptionEnquiryController::class, 'store'])
    ->middleware('throttle:subscription-enquiry')
    ->name('subscription-enquiries.store');
Route::get('/pricing/enquire/thanks', [SubscriptionEnquiryController::class, 'thanks'])
    ->name('subscription-enquiries.thanks');

/*
|--------------------------------------------------------------------------
| Authentication surfaces (shared session guard)
|--------------------------------------------------------------------------
|
| Tenant Owner workspace login and System Admin login reuse the same Laravel
| session authentication stack. They are separate routes/views so operators
| and tenants do not share one ambiguous sign-in experience. Membership.role
| never grants platform-admin access.
|
*/
Route::middleware('guest')->group(function () {
    Route::get('/sign-in', [AuthenticatedSessionController::class, 'create'])->name('sign-in');
    Route::post('/sign-in', [AuthenticatedSessionController::class, 'store'])
        ->middleware('throttle:auth')
        ->name('sign-in.store');

    Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
    Route::post('/register', [RegisteredUserController::class, 'store'])
        ->middleware('throttle:auth')
        ->name('register.store');

    Route::get('/forgot-password', [PasswordResetController::class, 'create'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'store'])
        ->middleware('throttle:password-reset-link')
        ->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'update'])
        ->middleware('throttle:password-reset')
        ->name('password.update');

    Route::get('/admin/sign-in', [AuthenticatedSessionController::class, 'createAdmin'])
        ->name('admin.sign-in');
    Route::post('/admin/sign-in', [AuthenticatedSessionController::class, 'storeAdmin'])
        ->middleware('throttle:auth')
        ->name('admin.sign-in.store');
});

// Emailed team invitations. Opening the link is public; joining needs the invited account.
Route::get('/invitations/{token}', [TeamInvitationController::class, 'show'])
    ->middleware('throttle:team-invitation-open')
    ->name('team-invitations.show');
Route::post('/invitations/{token}', [TeamInvitationController::class, 'accept'])
    ->middleware(['auth', 'throttle:team-invitation-open'])
    ->name('team-invitations.accept');

Route::view('/session-expired', 'pages.session-expired')->name('session-expired');

/*
|--------------------------------------------------------------------------
| Public legal surfaces (no authentication, no tenant context)
|--------------------------------------------------------------------------
|
| Required for Meta Developer App publishing and visitor transparency.
| Must not load workspace navigation or resolve BusinessContext.
|
*/
Route::view('/privacy-policy', 'pages.privacy-policy')->name('privacy-policy');
Route::view('/terms-of-service', 'pages.terms-of-service')->name('terms-of-service');

/*
|--------------------------------------------------------------------------
| Meta / WhatsApp Cloud API webhooks (no session CSRF)
|--------------------------------------------------------------------------
|
| Official hub challenge + signed POST ingest. CSRF is exempted in bootstrap.
| Tenant resolution uses platform_connections only — never a client business id.
|
*/
Route::get('/integrations/meta/webhook', [MetaWebhookController::class, 'verify'])
    ->middleware('throttle:meta-webhook')
    ->name('integrations.meta.webhook.verify');
Route::post('/integrations/meta/webhook', [MetaWebhookController::class, 'receive'])
    ->middleware('throttle:meta-webhook')
    ->name('integrations.meta.webhook.receive');

/*
| Meta Facebook Login deauthorize + data deletion callbacks.
| CSRF-exempt; authenticated by signed_request HMAC with META_APP_SECRET.
*/
Route::post('/integrations/meta/deauthorize', [MetaUserDataCallbackController::class, 'deauthorize'])
    ->middleware('throttle:meta-callback')
    ->name('integrations.meta.deauthorize');
Route::post('/integrations/meta/data-deletion', [MetaUserDataCallbackController::class, 'delete'])
    ->middleware('throttle:meta-callback')
    ->name('integrations.meta.data-deletion');
Route::get('/integrations/meta/data-deletion/{confirmationCode}', [MetaUserDataCallbackController::class, 'status'])
    ->middleware('throttle:meta-callback')
    ->name('integrations.meta.data-deletion.status');

Route::post('/integrations/commerce/shopify/{token}', [CommerceWebhookController::class, 'shopify'])
    ->name('integrations.commerce.shopify.webhook');
Route::post('/integrations/commerce/woocommerce/{token}', [CommerceWebhookController::class, 'woocommerce'])
    ->name('integrations.commerce.woocommerce.webhook');

/*
|--------------------------------------------------------------------------
| Stripe webhooks (no session CSRF — signature verified)
|--------------------------------------------------------------------------
*/
Route::post('/integrations/stripe/webhook', StripeWebhookController::class)
    ->name('integrations.stripe.webhook');

/*
| PayHere notify_url (server-to-server, form-encoded; md5sig verified).
| CSRF exemption covers this exact path only.
*/
Route::post('/integrations/payhere/notify', PayHereNotifyController::class)
    ->middleware('throttle:payhere-notify')
    ->name('integrations.payhere.notify');

/*
| Feeder delivery-outcome webhook (server-to-server, HMAC-signed; disabled
| unless FEEDER_WEBHOOK_ENABLED). CSRF exemption covers this exact path only.
*/
Route::post('/integrations/feeder/webhook', FeederWebhookController::class)
    ->middleware('throttle:feeder-webhook')
    ->name('integrations.feeder.webhook');

/*
|--------------------------------------------------------------------------
| System Admin Portal (platform boundary)
|--------------------------------------------------------------------------
|
| Separate from tenant workspace. Requires web session auth plus explicit
| platform-admin capability. Does not resolve BusinessContext and must not
| expose tenant records. Membership.role never grants access here.
|
*/
Route::middleware(['auth', 'platform.admin'])
    ->prefix('admin')
    ->name('admin.')
    ->group(function () {
        Route::get('/', AdminLandingController::class)->name('landing');

        Route::get('/analytics', PlatformAnalyticsController::class)->name('analytics.index');

        Route::get('/businesses', [BusinessDirectoryController::class, 'index'])
            ->name('businesses.index');
        Route::get('/businesses/{business}', [BusinessDirectoryController::class, 'show'])
            ->name('businesses.show');
        Route::put('/businesses/{business}/modules', [BusinessModuleAccessController::class, 'update'])
            ->name('businesses.modules.update');
        Route::get('/businesses/{business}/credits', [CreditTopUpController::class, 'create'])
            ->name('businesses.credits.create');
        Route::post('/businesses/{business}/credits', [CreditTopUpController::class, 'store'])
            ->name('businesses.credits.store');
        Route::post('/businesses/{business}/activate', [BusinessDirectoryController::class, 'activate'])
            ->name('businesses.activate');
        Route::post('/businesses/{business}/deactivate', [BusinessDirectoryController::class, 'deactivate'])
            ->name('businesses.deactivate');

        Route::get('/billing/plans', [BillingPlanController::class, 'index'])
            ->name('billing.plans.index');
        Route::get('/billing/plans/create', [BillingPlanController::class, 'create'])
            ->name('billing.plans.create');
        Route::post('/billing/plans', [BillingPlanController::class, 'store'])
            ->name('billing.plans.store');
        Route::get('/billing/plans/{plan}/edit', [BillingPlanController::class, 'edit'])
            ->name('billing.plans.edit');
        Route::put('/billing/plans/{plan}', [BillingPlanController::class, 'update'])
            ->name('billing.plans.update');
        Route::post('/billing/plans/{plan}/activate', [BillingPlanController::class, 'activate'])
            ->name('billing.plans.activate');
        Route::post('/billing/plans/{plan}/deactivate', [BillingPlanController::class, 'deactivate'])
            ->name('billing.plans.deactivate');

        Route::get('/billing/assignments/create', [BillingAssignmentController::class, 'create'])
            ->name('billing.assignments.create');
        Route::post('/billing/assignments', [BillingAssignmentController::class, 'store'])
            ->name('billing.assignments.store');

        Route::get('/billing/usage', [AdminBillingUsageController::class, 'index'])
            ->name('billing.usage.index');

        Route::get('/billing/profitability', [BillingProfitabilityController::class, 'index'])
            ->name('billing.profitability.index');
        Route::get('/billing/profitability/businesses/{business}', [BillingProfitabilityController::class, 'show'])
            ->name('billing.profitability.show');

        Route::get('/billing/stripe', StripeBillingHealthController::class)
            ->name('billing.stripe.health');

        Route::get('/billing/enquiries', [AdminSubscriptionEnquiryController::class, 'index'])
            ->name('billing.enquiries.index');
        Route::get('/billing/enquiries/{enquiry}', [AdminSubscriptionEnquiryController::class, 'show'])
            ->name('billing.enquiries.show');
        Route::get('/billing/enquiries/{enquiry}/slip', [AdminSubscriptionEnquiryController::class, 'slip'])
            ->name('billing.enquiries.slip');
        Route::post('/billing/enquiries/{enquiry}/status', [AdminSubscriptionEnquiryController::class, 'updateStatus'])
            ->name('billing.enquiries.status');
        Route::post('/billing/enquiries/{enquiry}/notes', [AdminSubscriptionEnquiryController::class, 'addNote'])
            ->name('billing.enquiries.notes');
        Route::post('/billing/enquiries/{enquiry}/assign', [AdminSubscriptionEnquiryController::class, 'assign'])
            ->name('billing.enquiries.assign');
        Route::post('/billing/enquiries/{enquiry}/business', [AdminSubscriptionEnquiryController::class, 'linkBusiness'])
            ->name('billing.enquiries.business');
        Route::post('/billing/enquiries/{enquiry}/verify-payment', [AdminSubscriptionEnquiryController::class, 'verifyPayment'])
            ->name('billing.enquiries.verify-payment');
        Route::post('/billing/enquiries/{enquiry}/activate', [AdminSubscriptionEnquiryController::class, 'activate'])
            ->name('billing.enquiries.activate');

        Route::get('/billing/subscriptions', [AdminSubscriptionBillingController::class, 'index'])
            ->name('billing.subscriptions.index');
        Route::get('/billing/subscriptions/agreements/{agreement}', [AdminSubscriptionBillingController::class, 'showAgreement'])
            ->name('billing.subscriptions.agreements.show');
        Route::post('/billing/subscriptions/agreements/{agreement}/cancel-api', [AdminSubscriptionBillingController::class, 'cancelViaApi'])
            ->name('billing.subscriptions.agreements.cancel-api');
        Route::post('/billing/subscriptions/agreements/{agreement}/mark-cancelled', [AdminSubscriptionBillingController::class, 'markCancelled'])
            ->name('billing.subscriptions.agreements.mark-cancelled');
        Route::post('/billing/subscriptions/agreements/{agreement}/retry', [AdminSubscriptionBillingController::class, 'retry'])
            ->name('billing.subscriptions.agreements.retry');
        Route::post('/billing/subscriptions/agreements/{agreement}/clear-flag', [AdminSubscriptionBillingController::class, 'clearFlag'])
            ->name('billing.subscriptions.agreements.clear-flag');
        Route::post('/billing/subscriptions/payhere-notifications/{notification}/approve', [AdminSubscriptionBillingController::class, 'approveNotification'])
            ->name('billing.subscriptions.notifications.approve');
        Route::post('/billing/subscriptions/payhere-notifications/{notification}/dismiss', [AdminSubscriptionBillingController::class, 'dismissNotification'])
            ->name('billing.subscriptions.notifications.dismiss');
        Route::post('/billing/subscriptions/billing-notifications/{billingNotification}/resend', [AdminSubscriptionBillingController::class, 'resendNotification'])
            ->name('billing.subscriptions.billing-notifications.resend');
    });

Route::middleware('auth')->group(function () {
    Route::post('/sign-out', [AuthenticatedSessionController::class, 'destroy'])->name('sign-out');

    /*
    | Business switch: auth only. Membership is validated by BusinessContext::activate().
    | Do not attach business.context — a failed target must not depend on prior context
    | resolution of the submitted business_id hint.
    */
    Route::post('/business/switch', SwitchBusinessController::class)->name('business.switch');

    // Empty-state friendly: authenticated users without membership still reach the dashboard.
    Route::get('/dashboard', DashboardController::class)->name('dashboard');

    /*
    | Business creation: auth only. Do not attach business.context — users without
    | membership must be able to create their first business. Membership role and
    | platform-admin flags are never accepted from the client.
    */
    Route::get('/businesses/create', [BusinessController::class, 'create'])->name('businesses.create');
    Route::post('/businesses', [BusinessController::class, 'store'])->name('businesses.store');

    // Every route in this group needs an entry in App\Support\Workspace\RoutePermissions; without one it returns 403.
    Route::middleware(['business.context', 'business.permission'])->group(function () {
        // Tenant-scoped top-bar workspace search (JSON for Alpine; read-only).
        Route::get('/workspace/search', WorkspaceSearchController::class)
            ->middleware('throttle:workspace-search')
            ->name('workspace.search');

        // Task 32 Phase E — read-only completed/fulfilled sales view (Orders stays the lifecycle workspace).
        Route::get('/sales', [SalesController::class, 'index'])->name('sales');
        Route::get('/sales/{order}', [SalesController::class, 'show'])->name('sales.show');

        // Task 32 Phase F — read-only staff inbox index (no outbound send actions).
        Route::get('/inbox', [StaffInboxController::class, 'index'])->name('inbox.index');

        /*
        | Module-gated tenant surfaces. module:* runs after business.context and checks
        | the server-resolved business only. Shared core (dashboard, products,
        | categories, orders, sales, customers, staff inbox, staff conversation inbox and
        | manual replies, delivery fees, settings, billing, commerce sync) is never module-gated.
        */
        // AI-only conversation surfaces: AI test chat and handing a conversation back to AI.
        Route::middleware('module:chatbot')->group(function () {
            Route::get('/conversations/proof', ConversationsProofController::class)->name('conversations.proof');
            Route::post('/conversations/{conversation}/resume-ai', [ConversationInboxController::class, 'resumeAi'])
                ->name('conversations.resume-ai');
        });

        // Staff conversation inbox + manual replies stay available when the Chatbot
        // module is disabled; AI/automated sends are gated in the dispatchers.
        Route::get('/conversations', [ConversationInboxController::class, 'index'])->name('conversations');
        Route::get('/conversations/{conversation}', [ConversationInboxController::class, 'show'])
            ->name('conversations.show');
        Route::post('/conversations/{conversation}/claim', [ConversationInboxController::class, 'claim'])
            ->name('conversations.claim');
        Route::post('/conversations/{conversation}/takeover', [ConversationInboxController::class, 'takeover'])
            ->name('conversations.takeover');
        Route::post('/conversations/{conversation}/resolve', [ConversationInboxController::class, 'resolve'])
            ->name('conversations.resolve');
        Route::post('/conversations/{conversation}/reopen', [ConversationInboxController::class, 'reopen'])
            ->name('conversations.reopen');
        Route::post('/conversations/{conversation}/reply', [ConversationInboxController::class, 'reply'])
            ->name('conversations.reply');
        Route::post('/conversations/{conversation}/notes', [ConversationInboxController::class, 'note'])
            ->name('conversations.notes');

        /*
        | Chatbot Control Center: tenant-scoped status, platform connections, conversation
        | counts, and honest billing empty states. Meta OAuth start/callback below.
        */
        Route::get('/billing/usage', [BillingUsageController::class, 'index'])->name('billing.usage');
        Route::get('/billing/top-up', [BillingCheckoutController::class, 'topUp'])->name('billing.top-up');
        Route::post('/billing/checkout/subscription', [BillingCheckoutController::class, 'startSubscription'])
            ->middleware('throttle:auth')
            ->name('billing.checkout.subscription');
        Route::post('/billing/checkout/top-up', [BillingCheckoutController::class, 'startTopUp'])
            ->middleware('throttle:auth')
            ->name('billing.checkout.top-up');
        Route::get('/billing/checkout/success', [BillingCheckoutController::class, 'success'])
            ->name('billing.checkout.success');
        Route::get('/billing/checkout/cancel', [BillingCheckoutController::class, 'cancel'])
            ->name('billing.checkout.cancel');

        // PayHere recurring billing. Browser redirects never activate a subscription.
        Route::get('/billing/payhere/subscribe', [PayHereSubscriptionController::class, 'create'])
            ->name('billing.payhere.create');
        Route::post('/billing/payhere/subscribe', [PayHereSubscriptionController::class, 'start'])
            ->middleware('throttle:auth')
            ->name('billing.payhere.start');
        Route::get('/billing/payhere/return', [PayHereSubscriptionController::class, 'returned'])
            ->name('billing.payhere.return');
        Route::get('/billing/payhere/cancel', [PayHereSubscriptionController::class, 'cancel'])
            ->name('billing.payhere.cancel');
        Route::post('/billing/payhere/cancel-auto-renewal', [PayHereSubscriptionController::class, 'cancelAutoRenewal'])
            ->middleware('throttle:auth')
            ->name('billing.payhere.cancel-auto-renewal');

        // Subscription payment by bank transfer (billing owner only). A platform admin verifies and activates.
        Route::get('/billing/bank-transfer', [BankTransferController::class, 'show'])
            ->name('billing.bank-transfer');
        Route::post('/billing/bank-transfer', [BankTransferController::class, 'store'])
            ->middleware('throttle:auth')
            ->name('billing.bank-transfer.store');
        Route::post('/billing/bank-transfer/slip', [BankTransferController::class, 'submitSlip'])
            ->middleware('throttle:auth')
            ->name('billing.bank-transfer.slip.store');
        Route::get('/billing/bank-transfer/{enquiry}/slip', [BankTransferController::class, 'slip'])
            ->whereNumber('enquiry')
            ->name('billing.bank-transfer.slip');

        Route::middleware('module:chatbot')->group(function () {
            Route::get('/chatbot', [ChatbotControlCenterController::class, 'index'])->name('chatbot.index');
            Route::get('/chatbot/analytics', ChatbotAnalyticsController::class)->name('chatbot.analytics');
            Route::post('/chatbot/activate', [ChatbotControlCenterController::class, 'activate'])
                ->name('chatbot.activate');
            Route::post('/chatbot/pause', [ChatbotControlCenterController::class, 'pause'])
                ->name('chatbot.pause');
            Route::get('/chatbot/platforms/{platform}/setup', [ChatbotControlCenterController::class, 'setup'])
                ->name('chatbot.platforms.setup');
            Route::post('/chatbot/platforms/whatsapp_business/manual-connect', [ChatbotControlCenterController::class, 'connectWhatsAppManual'])
                ->middleware('throttle:meta-oauth')
                ->name('chatbot.platforms.whatsapp.manual-connect');
            Route::post('/chatbot/platforms/whatsapp_business/embedded-signup', [ChatbotControlCenterController::class, 'completeWhatsAppEmbeddedSignup'])
                ->middleware('throttle:meta-oauth')
                ->name('chatbot.platforms.whatsapp.embedded-signup');
            Route::post('/chatbot/connections/{connection}/disconnect', [ChatbotControlCenterController::class, 'disconnect'])
                ->middleware('throttle:meta-oauth')
                ->name('chatbot.connections.disconnect');
            Route::post('/chatbot/connections/{connection}/verify', [ChatbotControlCenterController::class, 'verify'])
                ->middleware('throttle:meta-oauth')
                ->name('chatbot.connections.verify');
            Route::get('/chatbot/knowledge', [BusinessKnowledgeController::class, 'edit'])
                ->name('chatbot.knowledge.edit');
            Route::put('/chatbot/knowledge', [BusinessKnowledgeController::class, 'update'])
                ->name('chatbot.knowledge.update');
            Route::post('/chatbot/knowledge/approve', [BusinessKnowledgeController::class, 'approve'])
                ->name('chatbot.knowledge.approve');

            Route::get('/chatbot/faqs', [BusinessFaqController::class, 'index'])
                ->name('chatbot.faqs.index');
            Route::post('/chatbot/faqs', [BusinessFaqController::class, 'store'])
                ->name('chatbot.faqs.store');
            Route::put('/chatbot/faqs/{faq}', [BusinessFaqController::class, 'update'])
                ->name('chatbot.faqs.update');
            Route::post('/chatbot/faqs/{faq}/activate', [BusinessFaqController::class, 'activate'])
                ->name('chatbot.faqs.activate');
            Route::post('/chatbot/faqs/{faq}/deactivate', [BusinessFaqController::class, 'deactivate'])
                ->name('chatbot.faqs.deactivate');
            Route::post('/chatbot/faqs/{faq}/archive', [BusinessFaqController::class, 'archive'])
                ->name('chatbot.faqs.archive');
            Route::post('/chatbot/faqs/pending/{pending}/answer', [BusinessFaqController::class, 'answerPending'])
                ->name('chatbot.faqs.pending.answer');
            Route::post('/chatbot/faqs/pending/{pending}/dismiss', [BusinessFaqController::class, 'dismissPending'])
                ->name('chatbot.faqs.pending.dismiss');

            Route::get('/chatbot/follow-ups', [FollowUpSettingsController::class, 'edit'])->name('follow-ups.settings');
            Route::put('/chatbot/follow-ups', [FollowUpSettingsController::class, 'update'])->name('follow-ups.settings.update');

            Route::post('/integrations/meta/oauth/{platform}/start', [MetaOAuthController::class, 'start'])
                ->middleware('throttle:meta-oauth')
                ->name('integrations.meta.oauth.start');
            Route::get('/integrations/meta/oauth/callback', [MetaOAuthController::class, 'callback'])
                ->middleware('throttle:meta-oauth')
                ->name('integrations.meta.oauth.callback');
            Route::get('/integrations/meta/oauth/{platform}/select/{selection}', [MetaOAuthController::class, 'selectForm'])
                ->middleware('throttle:meta-oauth')
                ->name('integrations.meta.oauth.select');
            Route::post('/integrations/meta/oauth/{platform}/select', [MetaOAuthController::class, 'selectSubmit'])
                ->middleware('throttle:meta-oauth')
                ->name('integrations.meta.oauth.select.submit');
        });

        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::get('/products/create', [ProductController::class, 'create'])->name('products.create');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::get('/products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
        Route::put('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::post('/products/{product}/deactivate', [ProductController::class, 'deactivate'])
            ->name('products.deactivate');
        Route::get('/products/{product}/image', [ProductImageController::class, 'show'])
            ->name('products.image');
        Route::post('/products/{product}/image', [ProductImageController::class, 'store'])
            ->name('products.image.store');
        Route::delete('/products/{product}/image', [ProductImageController::class, 'destroy'])
            ->name('products.image.destroy');
        Route::get('/products/{product}/variants/{variant}/image', [ProductImageController::class, 'showVariant'])
            ->name('products.variants.image');
        Route::post('/products/{product}/variants/{variant}/image', [ProductImageController::class, 'storeVariant'])
            ->name('products.variants.image.store');
        Route::delete('/products/{product}/variants/{variant}/image', [ProductImageController::class, 'destroyVariant'])
            ->name('products.variants.image.destroy');

        Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::get('/categories/create', [CategoryController::class, 'create'])->name('categories.create');
        Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::get('/categories/{category}/edit', [CategoryController::class, 'edit'])->name('categories.edit');
        Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
        Route::post('/categories/{category}/deactivate', [CategoryController::class, 'deactivate'])
            ->name('categories.deactivate');

        Route::middleware('module:erp')->group(function () {
            Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
            Route::get('/inventory/variants/{variant}', [InventoryController::class, 'show'])->name('inventory.show');
            Route::post('/inventory/variants/{variant}/movements', [InventoryController::class, 'store'])
                ->name('inventory.movements.store');
        });

        Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/create', [OrderController::class, 'create'])->name('orders.create');
        Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
        Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');
        Route::post('/orders/{order}/confirm', [OrderController::class, 'confirm'])->name('orders.confirm');
        Route::post('/orders/{order}/fulfil', [OrderController::class, 'fulfil'])->name('orders.fulfil');
        Route::post('/orders/{order}/deliveries', [OrderDeliveryController::class, 'store'])->name('orders.deliveries.store');
        Route::post('/orders/{order}/deliveries/{outcome}/void', [OrderDeliveryController::class, 'void'])
            ->whereNumber('outcome')
            ->name('orders.deliveries.void');
        Route::post('/orders/{order}/deliveries/{outcome}/redeliver', [OrderDeliveryController::class, 'redeliver'])
            ->whereNumber('outcome')
            ->name('orders.deliveries.redeliver');
        Route::post('/orders/{order}/quantity-resolutions', [OrderQuantityResolutionController::class, 'store'])
            ->name('orders.quantity-resolutions.store');
        Route::post('/orders/{order}/deliveries/{outcome}/return-receipts', [OrderReturnReceiptController::class, 'store'])
            ->whereNumber('outcome')
            ->name('orders.return-receipts.store');

        // Task 32 Phase C — staff-only payment recording/review. No customer/chatbot route can mark paid.
        Route::post('/orders/{order}/payments/cod-collect', [OrderPaymentController::class, 'codCollect'])
            ->name('orders.payments.cod-collect');
        Route::post('/orders/{order}/payments/bank-evidence', [OrderPaymentController::class, 'bankEvidence'])
            ->name('orders.payments.bank-evidence');
        Route::post('/payments/{payment}/decide', [OrderPaymentController::class, 'decide'])
            ->name('payments.decide');
        Route::get('/payments/{payment}/evidence', [OrderPaymentController::class, 'evidence'])
            ->name('payments.evidence');

        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('/customers/create', [CustomerController::class, 'create'])->name('customers.create');
        Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('/customers/{customer}', [CustomerController::class, 'show'])->name('customers.show');
        Route::get('/customers/{customer}/edit', [CustomerController::class, 'edit'])->name('customers.edit');
        Route::put('/customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
        Route::post('/customers/{customer}/deactivate', [CustomerController::class, 'deactivate'])
            ->name('customers.deactivate');

        Route::get('/delivery-fees', [DeliveryFeeRuleController::class, 'index'])->name('delivery-fees.index');
        Route::post('/delivery-fees', [DeliveryFeeRuleController::class, 'store'])->name('delivery-fees.store');
        Route::post('/delivery-fees/{deliveryFeeRule}/deactivate', [DeliveryFeeRuleController::class, 'deactivate'])
            ->name('delivery-fees.deactivate');
        Route::get('/integrations/commerce', [CommerceConnectionController::class, 'index'])
            ->name('integrations.commerce.index');
        Route::post('/integrations/commerce/connect', [CommerceConnectionController::class, 'connect'])
            ->name('integrations.commerce.connect');
        Route::post('/integrations/commerce/disconnect', [CommerceConnectionController::class, 'disconnect'])
            ->name('integrations.commerce.disconnect');
        Route::post('/integrations/commerce/pull', [CommerceConnectionController::class, 'pull'])
            ->name('integrations.commerce.pull');

        Route::middleware('module:meta_ads_manager')->group(function () {
            Route::get('/integrations/meta-ads', [MetaMarketingController::class, 'show'])
                ->name('integrations.meta-ads.show');
            Route::post('/integrations/meta-ads/connect', [MetaMarketingController::class, 'connect'])
                ->name('integrations.meta-ads.connect');
            Route::post('/integrations/meta-ads/disconnect', [MetaMarketingController::class, 'disconnect'])
                ->name('integrations.meta-ads.disconnect');
            Route::post('/integrations/meta-ads/sync', [MetaMarketingController::class, 'sync'])
                ->name('integrations.meta-ads.sync');
            Route::post('/integrations/meta-ads/conversions/dataset', [MetaConversionsController::class, 'saveDataset'])
                ->name('integrations.meta-ads.conversions.dataset');
            Route::post('/integrations/meta-ads/conversions/verify', [MetaConversionsController::class, 'verify'])
                ->middleware('throttle:meta-oauth')
                ->name('integrations.meta-ads.conversions.verify');
            Route::post('/integrations/meta-ads/conversions/enable', [MetaConversionsController::class, 'enable'])
                ->name('integrations.meta-ads.conversions.enable');
            Route::post('/integrations/meta-ads/conversions/disable', [MetaConversionsController::class, 'disable'])
                ->name('integrations.meta-ads.conversions.disable');
        });

        Route::middleware('module:erp')->group(function () {
            Route::get('/suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
            Route::get('/suppliers/create', [SupplierController::class, 'create'])->name('suppliers.create');
            Route::post('/suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
            Route::get('/suppliers/{supplier}/edit', [SupplierController::class, 'edit'])->name('suppliers.edit');
            Route::put('/suppliers/{supplier}', [SupplierController::class, 'update'])->name('suppliers.update');
            Route::post('/suppliers/{supplier}/deactivate', [SupplierController::class, 'deactivate'])
                ->name('suppliers.deactivate');

            Route::get('/purchases', [PurchaseController::class, 'index'])->name('purchases.index');
            Route::get('/purchases/create', [PurchaseController::class, 'create'])->name('purchases.create');
            Route::post('/purchases', [PurchaseController::class, 'store'])->name('purchases.store');
            Route::get('/purchases/{purchase}', [PurchaseController::class, 'show'])->name('purchases.show');
            Route::post('/purchases/{purchase}/receive', [PurchaseController::class, 'receive'])
                ->name('purchases.receive');

            Route::get('/expenses', [ExpenseController::class, 'index'])->name('expenses.index');
            Route::get('/expenses/create', [ExpenseController::class, 'create'])->name('expenses.create');
            Route::post('/expenses', [ExpenseController::class, 'store'])->name('expenses.store');
            Route::get('/expenses/{expense}/edit', [ExpenseController::class, 'edit'])->name('expenses.edit');
            Route::put('/expenses/{expense}', [ExpenseController::class, 'update'])->name('expenses.update');
            Route::post('/expenses/{expense}/deactivate', [ExpenseController::class, 'deactivate'])
                ->name('expenses.deactivate');
        });

        /*
        | Business settings: active BusinessContext only. Updates apply exclusively
        | to the server-resolved active business — never a client-selected business id.
        */
        Route::get('/settings', [SettingsController::class, 'edit'])->name('settings');
        Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');

        // Team members and invitations of the active business (owner only).
        Route::get('/team', [TeamController::class, 'index'])->name('team.index');
        Route::post('/team/invitations', [TeamController::class, 'invite'])
            ->middleware('throttle:team-invitation-send')
            ->name('team.invitations.store');
        Route::post('/team/invitations/{invitation}/revoke', [TeamController::class, 'revokeInvitation'])
            ->whereNumber('invitation')
            ->name('team.invitations.revoke');
        Route::put('/team/members/{membership}', [TeamController::class, 'updateMember'])
            ->whereNumber('membership')
            ->name('team.members.update');
        Route::post('/team/members/{membership}/remove', [TeamController::class, 'removeMember'])
            ->whereNumber('membership')
            ->name('team.members.remove');

        /*
        | Feeder Integration (Phase 2B): connect / status / revoke only.
        | No catalog sync, order writes, stock changes, or package activation.
        */
        Route::middleware('module:feeder_integration')->group(function () {
            Route::get('/integrations/feeder', [FeederConnectionController::class, 'show'])
                ->name('integrations.feeder.show');
            Route::post('/integrations/feeder/connect', [FeederConnectionController::class, 'connect'])
                ->name('integrations.feeder.connect');
            Route::post('/integrations/feeder/revoke', [FeederConnectionController::class, 'revoke'])
                ->name('integrations.feeder.revoke');
        });

        Route::middleware('module:erp')->group(function () {
            Route::get('/reports', [ReportController::class, 'index'])->name('reports');
            Route::get('/reports/sales.csv', [ReportController::class, 'exportSalesCsv'])->name('reports.sales-csv');
        });
    });
});

/*
|--------------------------------------------------------------------------
| Browser chat (session + CSRF via web middleware group)
|--------------------------------------------------------------------------
|
| Same URL prefix as before (/api/chat/*) so the Conversations Blade UI keeps
| working. Controllers, policies, BusinessContext, and response shapes are
| unchanged. Client-supplied business_id is never authorization.
|
*/
Route::middleware(['auth', 'business.context', 'business.permission', 'module:chatbot', 'throttle:chat'])
    ->prefix('api/chat')
    ->group(function () {
        Route::post('/conversations', [ConversationController::class, 'store'])
            ->name('api.chat.conversations.store');
        Route::get('/conversations/{conversation}', [ConversationController::class, 'show'])
            ->name('api.chat.conversations.show');
        Route::post('/conversations/{conversation}/messages', [MessageController::class, 'store'])
            ->name('api.chat.conversations.messages.store');
    });

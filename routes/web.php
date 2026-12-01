<?php

use App\Http\Controllers\Admin\AdminLandingController;
use App\Http\Controllers\Admin\BillingAssignmentController;
use App\Http\Controllers\Admin\BillingPlanController;
use App\Http\Controllers\Admin\BillingUsageController as AdminBillingUsageController;
use App\Http\Controllers\Admin\BusinessDirectoryController;
use App\Http\Controllers\Admin\PlatformAnalyticsController;
use App\Http\Controllers\Auth\AuthenticatedSessionController;
use App\Http\Controllers\Chat\ConversationController;
use App\Http\Controllers\Chat\MessageController;
use App\Http\Controllers\Workspace\BillingUsageController;
use App\Http\Controllers\Workspace\BusinessController;
use App\Http\Controllers\Workspace\CategoryController;
use App\Http\Controllers\Workspace\BusinessFaqController;
use App\Http\Controllers\Workspace\BusinessKnowledgeController;
use App\Http\Controllers\Integrations\MetaOAuthController;
use App\Http\Controllers\Integrations\MetaWebhookController;
use App\Http\Controllers\Workspace\ChatbotAnalyticsController;
use App\Http\Controllers\Workspace\ChatbotControlCenterController;
use App\Http\Controllers\Workspace\ConversationInboxController;
use App\Http\Controllers\Workspace\ConversationsProofController;
use App\Http\Controllers\Workspace\CustomerController;
use App\Http\Controllers\Workspace\SupplierController;
use App\Http\Controllers\Workspace\DashboardController;
use App\Http\Controllers\Workspace\ExpenseController;
use App\Http\Controllers\Workspace\FeederConnectionController;
use App\Http\Controllers\Workspace\InventoryController;
use App\Http\Controllers\Workspace\OrderController;
use App\Http\Controllers\Workspace\PlaceholderController;
use App\Http\Controllers\Workspace\ProductController;
use App\Http\Controllers\Workspace\PurchaseController;
use App\Http\Controllers\Workspace\SettingsController;
use App\Http\Controllers\Workspace\SwitchBusinessController;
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

Route::redirect('/', '/dashboard');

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
    Route::post('/sign-in', [AuthenticatedSessionController::class, 'store'])->name('sign-in.store');

    Route::get('/admin/sign-in', [AuthenticatedSessionController::class, 'createAdmin'])
        ->name('admin.sign-in');
    Route::post('/admin/sign-in', [AuthenticatedSessionController::class, 'storeAdmin'])
        ->name('admin.sign-in.store');
});

Route::view('/session-expired', 'pages.session-expired')->name('session-expired');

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
    ->name('integrations.meta.webhook.verify');
Route::post('/integrations/meta/webhook', [MetaWebhookController::class, 'receive'])
    ->name('integrations.meta.webhook.receive');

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

    Route::get('/sales', PlaceholderController::class)
        ->defaults('title', 'Sales')
        ->defaults('description', 'Record and review sales activity.')
        ->defaults(
            'phaseNote',
            'Confirmed sales, fulfilment, and delivery workflows are blocked until Task 32 is specified and released. Draft and proposed orders are available under Orders today.'
        )
        ->defaults('actionLabel', 'Go to Orders')
        ->defaults('actionHref', '/orders') // draft/proposed orders; Task 32 sales lifecycle not released
        ->name('sales');

    Route::middleware('business.context')->group(function () {
        // Conversation inbox + agent workflow (tenant-scoped).
        Route::get('/conversations', [ConversationInboxController::class, 'index'])->name('conversations');
        Route::get('/conversations/proof', ConversationsProofController::class)->name('conversations.proof');
        Route::get('/conversations/{conversation}', [ConversationInboxController::class, 'show'])
            ->name('conversations.show');
        Route::post('/conversations/{conversation}/claim', [ConversationInboxController::class, 'claim'])
            ->name('conversations.claim');
        Route::post('/conversations/{conversation}/takeover', [ConversationInboxController::class, 'takeover'])
            ->name('conversations.takeover');
        Route::post('/conversations/{conversation}/resume-ai', [ConversationInboxController::class, 'resumeAi'])
            ->name('conversations.resume-ai');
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

        Route::get('/chatbot', [ChatbotControlCenterController::class, 'index'])->name('chatbot.index');
        Route::get('/chatbot/analytics', ChatbotAnalyticsController::class)->name('chatbot.analytics');
        Route::post('/chatbot/activate', [ChatbotControlCenterController::class, 'activate'])
            ->name('chatbot.activate');
        Route::post('/chatbot/pause', [ChatbotControlCenterController::class, 'pause'])
            ->name('chatbot.pause');
        Route::get('/chatbot/platforms/{platform}/setup', [ChatbotControlCenterController::class, 'setup'])
            ->name('chatbot.platforms.setup');
        Route::post('/chatbot/platforms/whatsapp_business/manual-connect', [ChatbotControlCenterController::class, 'connectWhatsAppManual'])
            ->name('chatbot.platforms.whatsapp.manual-connect');
        Route::post('/chatbot/connections/{connection}/disconnect', [ChatbotControlCenterController::class, 'disconnect'])
            ->name('chatbot.connections.disconnect');
        Route::get('/chatbot/knowledge', [BusinessKnowledgeController::class, 'edit'])
            ->name('chatbot.knowledge.edit');
        Route::put('/chatbot/knowledge', [BusinessKnowledgeController::class, 'update'])
            ->name('chatbot.knowledge.update');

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

        Route::post('/integrations/meta/oauth/{platform}/start', [MetaOAuthController::class, 'start'])
            ->name('integrations.meta.oauth.start');
        Route::get('/integrations/meta/oauth/callback', [MetaOAuthController::class, 'callback'])
            ->name('integrations.meta.oauth.callback');

        Route::get('/products', [ProductController::class, 'index'])->name('products.index');
        Route::get('/products/create', [ProductController::class, 'create'])->name('products.create');
        Route::post('/products', [ProductController::class, 'store'])->name('products.store');
        Route::get('/products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
        Route::put('/products/{product}', [ProductController::class, 'update'])->name('products.update');
        Route::post('/products/{product}/deactivate', [ProductController::class, 'deactivate'])
            ->name('products.deactivate');

        Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
        Route::get('/categories/create', [CategoryController::class, 'create'])->name('categories.create');
        Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
        Route::get('/categories/{category}/edit', [CategoryController::class, 'edit'])->name('categories.edit');
        Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
        Route::post('/categories/{category}/deactivate', [CategoryController::class, 'deactivate'])
            ->name('categories.deactivate');

        Route::get('/inventory', [InventoryController::class, 'index'])->name('inventory.index');
        Route::get('/inventory/variants/{variant}', [InventoryController::class, 'show'])->name('inventory.show');
        Route::post('/inventory/variants/{variant}/movements', [InventoryController::class, 'store'])
            ->name('inventory.movements.store');

        Route::get('/orders', [OrderController::class, 'index'])->name('orders.index');
        Route::get('/orders/create', [OrderController::class, 'create'])->name('orders.create');
        Route::post('/orders', [OrderController::class, 'store'])->name('orders.store');
        Route::get('/orders/{order}', [OrderController::class, 'show'])->name('orders.show');

        Route::get('/customers', [CustomerController::class, 'index'])->name('customers.index');
        Route::get('/customers/create', [CustomerController::class, 'create'])->name('customers.create');
        Route::post('/customers', [CustomerController::class, 'store'])->name('customers.store');
        Route::get('/customers/{customer}/edit', [CustomerController::class, 'edit'])->name('customers.edit');
        Route::put('/customers/{customer}', [CustomerController::class, 'update'])->name('customers.update');
        Route::post('/customers/{customer}/deactivate', [CustomerController::class, 'deactivate'])
            ->name('customers.deactivate');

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

        /*
        | Business settings: active BusinessContext only. Updates apply exclusively
        | to the server-resolved active business — never a client-selected business id.
        */
        Route::get('/settings', [SettingsController::class, 'edit'])->name('settings');
        Route::put('/settings', [SettingsController::class, 'update'])->name('settings.update');

        /*
        | Feeder Integration (Phase 2B): connect / status / revoke only.
        | No catalog sync, order writes, stock changes, or package activation.
        */
        Route::get('/integrations/feeder', [FeederConnectionController::class, 'show'])
            ->name('integrations.feeder.show');
        Route::post('/integrations/feeder/connect', [FeederConnectionController::class, 'connect'])
            ->name('integrations.feeder.connect');
        Route::post('/integrations/feeder/revoke', [FeederConnectionController::class, 'revoke'])
            ->name('integrations.feeder.revoke');
    });

    Route::get('/reports', PlaceholderController::class)
        ->defaults('title', 'Reports')
        ->defaults('description', 'Business reports and insights.')
        ->defaults('phaseNote', 'Reporting will be implemented in the Finance phase.')
        ->name('reports');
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
Route::middleware(['auth', 'business.context', 'throttle:chat'])
    ->prefix('api/chat')
    ->group(function () {
        Route::post('/conversations', [ConversationController::class, 'store']);
        Route::get('/conversations/{conversation}', [ConversationController::class, 'show']);
        Route::post('/conversations/{conversation}/messages', [MessageController::class, 'store']);
    });

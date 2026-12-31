<?php

use App\Http\Middleware\EnsureModuleEnabled;
use App\Http\Middleware\EnsurePlatformAdmin;
use App\Http\Middleware\EnsureRoutePermission;
use App\Http\Middleware\ResolveBusinessContext;
use App\Models\User;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'business.context' => ResolveBusinessContext::class,
            'business.permission' => EnsureRoutePermission::class,
            'platform.admin' => EnsurePlatformAdmin::class,
            'module' => EnsureModuleEnabled::class,
        ]);

        // Ends a user's other sessions once their password changes (works with any session driver).
        $middleware->authenticateSessions();

        $middleware->validateCsrfTokens(except: [
            'integrations/meta/webhook',
            'integrations/meta/deauthorize',
            'integrations/meta/data-deletion',
            'integrations/commerce/shopify/*',
            'integrations/commerce/woocommerce/*',
            'integrations/stripe/webhook',
            'integrations/payhere/notify',
            'integrations/feeder/webhook',
        ]);

        $middleware->redirectGuestsTo(function (Request $request) {
            if ($request->is('admin') || $request->is('admin/*')) {
                return route('admin.sign-in');
            }

            return route('sign-in');
        });

        $middleware->redirectUsersTo(function (Request $request) {
            if ($request->is('admin/sign-in')) {
                $user = $request->user();

                if ($user instanceof User && $user->isPlatformAdmin()) {
                    return route('admin.landing');
                }
            }

            return route('dashboard');
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        //
    })->create();

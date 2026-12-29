<?php

namespace App\Http\Middleware;

use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks tenant routes for modules disabled on the active business.
 *
 * Must run after business.context: the business comes from the verified
 * BusinessContext, never from request input. Fails closed without a context.
 */
class EnsureModuleEnabled
{
    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly ModuleEntitlementService $entitlements,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string $module): Response
    {
        $module = BusinessModule::from($module);
        $business = $this->businessContext->business();

        if ($business === null || ! $this->entitlements->isEnabled($business, $module)) {
            $message = $module->label().' is not enabled for this business. Contact Sellora support to enable it.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'module' => $module->value], 403);
            }

            abort(403, $message);
        }

        return $next($request);
    }
}

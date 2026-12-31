<?php

namespace App\Http\Middleware;

use App\Domain\Businesses\Services\BusinessContext;
use App\Models\User;
use App\Support\Workspace\RoutePermissions;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Checks the member's role for every tenant route. Must run after business.context.
 *
 * Fails closed: a route without an entry in RoutePermissions is refused for everyone.
 * Policies still check that each record belongs to the active business.
 */
class EnsureRoutePermission
{
    public function __construct(
        private readonly BusinessContext $businessContext,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        $permission = RoutePermissions::for($request->route()?->getName());

        if (! $user instanceof User
            || $permission === null
            || ! $this->businessContext->allows($user, $permission)) {
            abort(403, 'Your role in this business does not allow this action.');
        }

        return $next($request);
    }
}

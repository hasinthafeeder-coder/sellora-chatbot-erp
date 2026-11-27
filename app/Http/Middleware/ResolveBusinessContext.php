<?php

namespace App\Http\Middleware;

use App\Domain\Businesses\Services\BusinessContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ResolveBusinessContext
{
    public function __construct(
        private BusinessContext $businessContext,
    ) {}

    /**
     * Establish a verified business context for the authenticated user.
     *
     * Does not implement fine-grained resource authorization — only membership
     * and active-business checks for the selected business.
     *
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->businessContext->resolveFromRequest($request);

        return $next($request);
    }
}

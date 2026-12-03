<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Workspace\Services\WorkspaceSearchService;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Thin JSON endpoint for the top-bar workspace search.
 *
 * Business scope comes only from the verified BusinessContext (business.context
 * middleware); any client-supplied business id is ignored.
 */
class WorkspaceSearchController extends Controller
{
    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly WorkspaceSearchService $search,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $business = $this->businessContext->business();

        abort_if($user === null || $business === null || ! $this->businessContext->userCanAccess($user, $business), 403);

        $query = $request->query('q');
        $query = is_string($query) ? $query : '';

        return response()
            ->json($this->search->search($business, $user, $query))
            ->header('Cache-Control', 'private, no-store');
    }
}

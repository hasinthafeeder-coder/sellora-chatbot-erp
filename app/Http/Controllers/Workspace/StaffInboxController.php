<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\StaffInbox\Enums\StaffInboxItemStatus;
use App\Domain\StaffInbox\Models\StaffInboxItem;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\View\View;

/**
 * Read-only staff inbox index (Task 32 Phase F). Lists open / assigned items
 * for the active business. No outbound send actions exist here.
 */
class StaffInboxController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
    ) {}

    public function index(): View
    {
        $this->authorize('viewAny', StaffInboxItem::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $items = StaffInboxItem::query()
            ->where('business_id', $business->id)
            ->whereIn('status', [StaffInboxItemStatus::Open->value, StaffInboxItemStatus::Assigned->value])
            ->with(['order' => fn ($query) => $query->where('business_id', $business->id)])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate(20);

        return view('inbox.index', [
            'business' => $business,
            'items' => $items,
        ]);
    }
}

<?php

namespace App\Http\Controllers\Chat;

use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Models\Conversation;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\StoreConversationRequest;
use App\Http\Resources\Chat\ConversationResource;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;

class ConversationController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
    ) {}

    /**
     * Start a new internal test conversation for the resolved business.
     */
    public function store(StoreConversationRequest $request): JsonResponse
    {
        $business = $this->businessContext->business();

        $conversation = Conversation::query()->create([
            'business_id' => $business->id,
            'channel' => 'web',
            'status' => ConversationStatus::AiHandling,
            'needs_human' => false,
            'language' => $request->validated('language'),
        ]);

        $conversation->load(['messages' => fn ($query) => $query->orderBy('id')]);

        return (new ConversationResource($conversation))
            ->response()
            ->setStatusCode(201);
    }

    /**
     * Load a conversation and its messages for the test UI.
     */
    public function show(Conversation $conversation): ConversationResource
    {
        $this->authorize('view', $conversation);

        $conversation->load(['messages' => fn ($query) => $query->orderBy('id')]);

        return new ConversationResource($conversation);
    }
}

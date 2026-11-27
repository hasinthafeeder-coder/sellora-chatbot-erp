<?php

namespace App\Http\Controllers\Chat;

use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Services\ConversationManager;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\StoreChatMessageRequest;
use App\Http\Resources\Chat\MessageResource;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use RuntimeException;
use Throwable;

class MessageController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly ConversationManager $conversations,
    ) {}

    /**
     * Persist a customer message, call the AI provider, and return the assistant reply.
     */
    public function store(StoreChatMessageRequest $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('reply', $conversation);

        try {
            $assistantMessage = $this->conversations->handleCustomerMessage(
                $conversation,
                $request->validated('message')
            );
        } catch (RuntimeException $e) {
            report($e);

            return response()->json([
                'message' => 'The assistant could not generate a reply.',
            ], 502);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'Unexpected chat failure.',
            ], 500);
        }

        return (new MessageResource($assistantMessage))
            ->response()
            ->setStatusCode(201);
    }
}

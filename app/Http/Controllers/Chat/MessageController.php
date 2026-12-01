<?php

namespace App\Http\Controllers\Chat;

use App\Domain\AI\Enums\AiRequestOutcome;
use App\Domain\AI\Exceptions\AiGatewayException;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Services\ConversationManager;
use App\Http\Controllers\Controller;
use App\Http\Requests\Chat\StoreChatMessageRequest;
use App\Http\Resources\Chat\MessageResource;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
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
        } catch (AiGatewayException $e) {
            // ConversationManager already logs chat.assistant_generation_failed with
            // outcome / request_id. Keep a thin HTTP-layer breadcrumb without secrets.
            Log::warning('chat.api.assistant_reply_unavailable', [
                'conversation_id' => $conversation->id,
                'business_id' => $conversation->business_id,
                'outcome' => $e->outcome->value,
                'provider' => $e->provider,
                'model' => $e->model,
                'http_status' => $e->httpStatus,
                'retryable' => $e->isRetryable(),
                'error_class' => class_basename($e),
            ]);

            report($e);

            return response()->json([
                'message' => $this->userFacingFailureMessage($e->outcome),
            ], 502);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'message' => 'The response could not be generated right now. Please try again in a moment.',
            ], 500);
        }

        return (new MessageResource($assistantMessage))
            ->response()
            ->setStatusCode(201);
    }

    private function userFacingFailureMessage(AiRequestOutcome $outcome): string
    {
        return match ($outcome) {
            AiRequestOutcome::Timeout,
            AiRequestOutcome::ConnectionError => 'The response could not be generated right now. Please try again in a moment.',
            default => 'The assistant could not generate a reply right now. Please try again.',
        };
    }
}

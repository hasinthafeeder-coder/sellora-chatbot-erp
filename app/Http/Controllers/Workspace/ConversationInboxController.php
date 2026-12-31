<?php

namespace App\Http\Controllers\Workspace;

use App\Domain\Businesses\Enums\BusinessModule;
use App\Domain\Businesses\Services\BusinessContext;
use App\Domain\Businesses\Services\ModuleEntitlementService;
use App\Domain\Conversations\Enums\ConversationStatus;
use App\Domain\Conversations\Enums\HandoverReason;
use App\Domain\Conversations\Enums\MessageVisibility;
use App\Domain\Conversations\Models\Conversation;
use App\Domain\Conversations\Services\ConversationAgentService;
use App\Domain\Conversations\Services\ConversationInboxService;
use App\Domain\Conversations\Services\HumanHandoverService;
use App\Http\Controllers\Controller;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class ConversationInboxController extends Controller
{
    use AuthorizesRequests;

    public function __construct(
        private readonly BusinessContext $businessContext,
        private readonly ConversationInboxService $inbox,
        private readonly HumanHandoverService $handover,
        private readonly ConversationAgentService $agents,
        private readonly ModuleEntitlementService $entitlements,
    ) {}

    public function index(Request $request): View
    {
        $this->authorize('viewAny', Conversation::class);

        $business = $this->businessContext->business();
        abort_unless($business !== null, 403);

        $filters = [
            'q' => $request->string('q')->toString() ?: null,
            'status' => $request->string('status')->toString() ?: null,
            'channel' => $request->string('channel')->toString() ?: null,
            'needs_human' => $request->input('needs_human'),
        ];

        return view('conversations.inbox', [
            'business' => $business,
            'conversations' => $this->inbox->paginateForBusiness($business, $filters),
            'counts' => $this->inbox->countsForBusiness($business),
            'filters' => $filters,
            'statuses' => ConversationStatus::cases(),
            'chatbotEnabled' => $this->entitlements->isEnabled($business, BusinessModule::Chatbot),
        ]);
    }

    public function show(Conversation $conversation): View
    {
        $this->authorize('view', $conversation);

        $conversation->load([
            'assignedTo',
            'messages' => fn ($q) => $q->orderBy('id'),
            'events' => fn ($q) => $q->orderByDesc('id')->limit(30),
            'events.actor',
        ]);

        $conversation->loadMissing('platformConnection');

        return view('conversations.show', [
            'business' => $this->businessContext->business(),
            'conversation' => $conversation,
            'customerMessages' => $conversation->messages
                ->filter(fn ($message) => $message->visibility === MessageVisibility::Customer)
                ->values(),
            'internalNotes' => $conversation->messages
                ->filter(fn ($message) => $message->visibility === MessageVisibility::Internal)
                ->values(),
            'handoverReasons' => HandoverReason::cases(),
            'whatsappTransportReady' => $this->agents->whatsappTransportReady($conversation),
            'externalTransportReady' => $this->agents->externalTransportReady($conversation),
            'chatbotEnabled' => $this->entitlements->isEnabled((int) $conversation->business_id, BusinessModule::Chatbot),
        ]);
    }

    public function claim(Conversation $conversation): RedirectResponse
    {
        $this->authorize('manage', $conversation);
        $actor = request()->user();
        abort_unless($actor !== null, 403);

        try {
            $this->handover->takeOver($conversation, $actor);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['conversation' => $e->getMessage()]);
        }

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Conversation claimed.');
    }

    public function takeover(Request $request, Conversation $conversation): RedirectResponse
    {
        $this->authorize('manage', $conversation);
        $actor = $request->user();
        abort_unless($actor !== null, 403);

        try {
            $this->handover->requestHandover(
                $conversation,
                HandoverReason::StaffTakeover,
                $actor,
                'Staff requested takeover from inbox.',
            );
            $this->handover->takeOver($conversation->fresh(), $actor);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['conversation' => $e->getMessage()]);
        }

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Human takeover started. AI replies are paused.');
    }

    public function resumeAi(Conversation $conversation): RedirectResponse
    {
        $this->authorize('manage', $conversation);
        $actor = request()->user();
        abort_unless($actor !== null, 403);

        $this->handover->resumeAi($conversation, $actor);

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Conversation returned to AI handling.');
    }

    public function resolve(Conversation $conversation): RedirectResponse
    {
        $this->authorize('manage', $conversation);
        $actor = request()->user();
        abort_unless($actor !== null, 403);

        $this->handover->resolve($conversation, $actor);

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Conversation marked resolved.');
    }

    public function reopen(Conversation $conversation): RedirectResponse
    {
        $this->authorize('manage', $conversation);
        $actor = request()->user();
        abort_unless($actor !== null, 403);

        try {
            $this->handover->reopen($conversation, $actor);
        } catch (InvalidArgumentException $e) {
            return back()->withErrors(['conversation' => $e->getMessage()]);
        }

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Conversation reopened for human attention.');
    }

    public function reply(Request $request, Conversation $conversation): RedirectResponse
    {
        $this->authorize('manage', $conversation);
        $actor = $request->user();
        abort_unless($actor !== null, 403);

        $validated = $request->validate([
            'content' => ['required', 'string', 'max:5000'],
        ]);

        try {
            $reply = $this->agents->addHumanReply($conversation, $actor, $validated['content']);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['content' => $e->getMessage()]);
        }

        $delivery = $reply->delivery_status?->value;
        $flash = match ($delivery) {
            'queued', 'submitted', 'accepted' => 'Reply queued for delivery. Provider acceptance is not the same as device delivery.',
            'action_required', 'failed' => 'Reply saved but delivery needs attention: '.($reply->delivery_error ?: 'see delivery status.'),
            'local_only' => 'Reply saved locally (no external messaging transport for this conversation).',
            default => 'Reply saved.',
        };

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', $flash);
    }

    public function note(Request $request, Conversation $conversation): RedirectResponse
    {
        $this->authorize('manage', $conversation);
        $actor = $request->user();
        abort_unless($actor !== null, 403);

        $validated = $request->validate([
            'content' => ['required', 'string', 'max:5000'],
        ]);

        try {
            $this->agents->addInternalNote($conversation, $actor, $validated['content']);
        } catch (InvalidArgumentException $e) {
            return back()->withInput()->withErrors(['content' => $e->getMessage()]);
        }

        return redirect()
            ->route('conversations.show', $conversation)
            ->with('success', 'Internal note added (not visible to customer).');
    }
}

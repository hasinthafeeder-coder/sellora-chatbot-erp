@php
    use App\Domain\Conversations\Enums\ConversationStatus;
    $status = $conversation->status;
@endphp

<x-layout.app title="Conversation #{{ $conversation->id }}">
    <x-layout.content-container>
        <x-layout.page-header
            title="Conversation #{{ $conversation->id }}"
            description="{{ $conversation->customer_name ?: 'Unnamed customer' }} · {{ $conversation->isInternalStaffChannel() ? 'Internal staff/web chat' : $conversation->channel }}"
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Conversations', 'href' => route('conversations')],
                ['label' => '#'.$conversation->id],
            ]"
        />

        @if ($errors->any())
            <x-feedback.alert tone="danger" class="mb-4">{{ $errors->first() }}</x-feedback.alert>
        @endif
        @if (session('success'))
            <x-feedback.alert tone="success" class="mb-4">{{ session('success') }}</x-feedback.alert>
        @endif

        <div class="mb-6 grid gap-4 lg:grid-cols-3">
            <x-ui.card class="lg:col-span-2">
                <div class="mb-4 flex flex-wrap items-center gap-2">
                    <x-ui.badge :tone="$status === ConversationStatus::NeedsHuman ? 'warning' : ($status === ConversationStatus::Assigned ? 'info' : 'neutral')">
                        {{ $status?->label() }}
                    </x-ui.badge>
                    @if ($conversation->isInternalStaffChannel())
                        <x-ui.badge tone="neutral">Internal web chat</x-ui.badge>
                    @endif
                    @if ($conversation->missed_while_paused_at)
                        <x-ui.badge tone="warning">Missed while paused</x-ui.badge>
                        <span class="text-helper">A customer message arrived at {{ $conversation->missed_while_paused_at->timezone($business->timezone)->format('Y-m-d H:i') }} while the chatbot was paused or not activated, and it has not been answered yet.</span>
                    @endif
                    @if ($conversation->handover_reason)
                        <span class="text-helper">{{ $conversation->handover_reason->label() }}</span>
                    @endif
                </div>

                <div class="space-y-3" role="log" aria-label="Customer-visible messages">
                    @forelse ($customerMessages as $message)
                        <div @class([
                            'rounded-xl border px-3.5 py-2.5 text-sm',
                            'border-primary-200 bg-primary-50' => $message->role === 'customer',
                            'border-border bg-surface' => $message->role !== 'customer',
                        ])>
                            <p class="mb-1 text-[0.6875rem] font-semibold tracking-wide uppercase text-muted">
                                {{ $message->role }}
                                @if ($message->delivery_status)
                                    · {{ $message->delivery_status->label() }}
                                @endif
                            </p>
                            <p class="whitespace-pre-wrap">{{ $message->content }}</p>
                            @if ($message->delivery_error)
                                <p class="mt-1 text-sm text-danger">{{ $message->delivery_error }}</p>
                            @endif
                            <p class="text-helper mt-1">{{ $message->created_at?->timezone($business->timezone)->format('Y-m-d H:i') }}</p>
                        </div>
                    @empty
                        <x-feedback.empty-state
                            title="No customer-visible messages"
                            description="Customer and assistant/human replies will appear here."
                        />
                    @endforelse
                </div>
            </x-ui.card>

            <div class="space-y-4">
                <x-ui.card>
                    <x-forms.form-section title="Agent actions" description="Returning to AI requires an explicit action.">
                        <div class="flex flex-col gap-2">
                            @if ($status !== ConversationStatus::Resolved)
                                <form method="post" action="{{ route('conversations.claim', $conversation) }}">
                                    @csrf
                                    <x-ui.button type="submit" class="w-full">Claim / assign to me</x-ui.button>
                                </form>
                                <form method="post" action="{{ route('conversations.takeover', $conversation) }}">
                                    @csrf
                                    <x-ui.button type="submit" variant="secondary" class="w-full">Take over from AI</x-ui.button>
                                </form>
                                @if ($chatbotEnabled ?? true)
                                    <form method="post" action="{{ route('conversations.resume-ai', $conversation) }}">
                                        @csrf
                                        <x-ui.button type="submit" variant="secondary" class="w-full">Return to AI handling</x-ui.button>
                                    </form>
                                @endif
                                <form method="post" action="{{ route('conversations.resolve', $conversation) }}">
                                    @csrf
                                    <x-ui.button type="submit" variant="secondary" class="w-full">Mark resolved</x-ui.button>
                                </form>
                            @else
                                <form method="post" action="{{ route('conversations.reopen', $conversation) }}">
                                    @csrf
                                    <x-ui.button type="submit" class="w-full">Reopen</x-ui.button>
                                </form>
                            @endif
                        </div>
                        <p class="text-helper mt-3">
                            Assignee: {{ $conversation->assignedTo?->name ?: '—' }}
                        </p>
                    </x-forms.form-section>
                </x-ui.card>

                @if ($status !== ConversationStatus::Resolved)
                    <x-ui.card>
                        <form method="post" action="{{ route('conversations.reply', $conversation) }}" class="space-y-3">
                            @csrf
                            <x-forms.form-section
                                title="Manual reply"
                                description="{{ $externalTransportReady ? ($whatsappTransportReady ? 'Sent through the connected WhatsApp Cloud API when the customer service window (or an approved template) allows it.' : 'Sent through the connected Messenger or Instagram Page when the standard messaging window allows it.') : 'Stored in history only unless a connected messaging channel with outbound enabled is linked to this conversation.' }}"
                            >
                                <x-forms.form-field label="Reply" htmlFor="reply-content" :error="$errors->first('content')">
                                    <x-forms.textarea id="reply-content" name="content" rows="3" required>{{ old('content') }}</x-forms.textarea>
                                </x-forms.form-field>
                                <x-ui.button type="submit">{{ $externalTransportReady ? 'Send reply' : 'Save reply' }}</x-ui.button>
                            </x-forms.form-section>
                        </form>
                    </x-ui.card>

                    <x-ui.card>
                        <form method="post" action="{{ route('conversations.notes', $conversation) }}" class="space-y-3">
                            @csrf
                            <x-forms.form-section
                                title="Internal note"
                                description="Never sent to the customer or included in external transport."
                            >
                                <x-forms.form-field label="Note" htmlFor="note-content">
                                    <x-forms.textarea id="note-content" name="content" rows="3" required></x-forms.textarea>
                                </x-forms.form-field>
                                <x-ui.button type="submit" variant="secondary">Add note</x-ui.button>
                            </x-forms.form-section>
                        </form>
                    </x-ui.card>
                @endif

                <x-ui.card>
                    <x-forms.form-section title="Internal notes" description="Staff-only.">
                        @forelse ($internalNotes as $note)
                            <div class="mb-3 rounded-lg border border-dashed border-border px-3 py-2 text-sm">
                                <p class="whitespace-pre-wrap">{{ $note->content }}</p>
                                <p class="text-helper mt-1">{{ $note->created_at?->timezone($business->timezone)->format('Y-m-d H:i') }}</p>
                            </div>
                        @empty
                            <p class="text-helper">No internal notes.</p>
                        @endforelse
                    </x-forms.form-section>
                </x-ui.card>

                <x-ui.card>
                    <x-forms.form-section title="Audit trail" description="Operational events for this conversation.">
                        <ul class="space-y-2 text-sm">
                            @forelse ($conversation->events as $event)
                                <li class="border-b border-border pb-2">
                                    <p class="font-medium">{{ $event->event_type->value }}</p>
                                    <p class="text-helper">
                                        {{ $event->actor?->name ?: 'System' }}
                                        · {{ $event->created_at?->timezone($business->timezone)->format('Y-m-d H:i') }}
                                    </p>
                                </li>
                            @empty
                                <li class="text-helper">No events recorded yet.</li>
                            @endforelse
                        </ul>
                    </x-forms.form-section>
                </x-ui.card>
            </div>
        </div>
    </x-layout.content-container>
</x-layout.app>

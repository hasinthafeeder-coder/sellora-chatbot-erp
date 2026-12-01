@php
    $tabLabels = [
        'review' => 'Questions to review',
        'saved' => 'Saved FAQs',
        'dismissed' => 'Dismissed',
    ];
@endphp

<x-layout.app title="FAQ learning">
    <x-layout.content-container>
        <x-layout.page-header
            title="FAQ learning"
            description="Review unanswered customer questions and approve answers the chatbot may reuse for {{ $business->name }}."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Chatbot', 'href' => route('chatbot.index')],
                ['label' => 'FAQ learning'],
            ]"
        >
            <x-slot:primaryAction>
                <x-ui.button variant="secondary" href="{{ route('chatbot.knowledge.edit') }}">
                    Business knowledge
                </x-ui.button>
                <x-ui.button variant="secondary" href="{{ route('chatbot.index') }}">
                    Control Center
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <div class="space-y-6">
            @if (session('success'))
                <x-feedback.alert tone="success">{{ session('success') }}</x-feedback.alert>
            @endif
            @if ($errors->has('faq'))
                <x-feedback.alert tone="danger">{{ $errors->first('faq') }}</x-feedback.alert>
            @endif

            <nav aria-label="FAQ sections" class="flex flex-wrap gap-2 border-b border-border pb-3">
                @foreach ($tabLabels as $key => $label)
                    <a
                        href="{{ route('chatbot.faqs.index', ['tab' => $key]) }}"
                        class="rounded-lg px-3 py-2 text-sm font-medium {{ $tab === $key ? 'bg-primary-50 text-primary-800' : 'text-muted-foreground hover:bg-secondary-50 hover:text-foreground' }}"
                        @if ($tab === $key) aria-current="page" @endif
                    >
                        {{ $label }}
                    </a>
                @endforeach
            </nav>

            @if ($tab === 'review')
                <section aria-label="Questions to review" class="space-y-6">
                    @if ($reviewingPending)
                        <x-ui.card>
                            <x-forms.form-section
                                title="Answer this question"
                                description="Enter the correct business answer, then save as draft or approve and activate. Draft answers are never sent to customers."
                            >
                                <p class="rounded-lg border border-border bg-secondary-50 px-4 py-3 text-sm text-foreground">
                                    {{ $reviewingPending->original_question }}
                                </p>
                                <p class="text-helper">
                                    Seen {{ $reviewingPending->occurrence_count }} time(s).
                                    First {{ $reviewingPending->first_seen_at?->timezone($business->timezone)->format('Y-m-d H:i') }}
                                    · Last {{ $reviewingPending->last_seen_at?->timezone($business->timezone)->format('Y-m-d H:i') }}
                                    @if ($reviewingPending->conversation_id)
                                        · <a class="underline" href="{{ route('conversations.show', $reviewingPending->conversation_id) }}">Open conversation</a>
                                    @endif
                                </p>

                                <form method="post" action="{{ route('chatbot.faqs.pending.answer', $reviewingPending) }}" class="space-y-4">
                                    @csrf
                                    <x-forms.form-field label="Canonical question" htmlFor="canonical_question" :error="$errors->first('canonical_question')">
                                        <x-forms.input
                                            id="canonical_question"
                                            name="canonical_question"
                                            value="{{ old('canonical_question', $reviewingPending->original_question) }}"
                                            :invalid="$errors->has('canonical_question')"
                                        />
                                    </x-forms.form-field>
                                    <x-forms.form-field label="Approved answer" htmlFor="answer" :error="$errors->first('answer')">
                                        <x-forms.textarea
                                            id="answer"
                                            name="answer"
                                            rows="4"
                                            :invalid="$errors->has('answer')"
                                        >{{ old('answer') }}</x-forms.textarea>
                                    </x-forms.form-field>
                                    <div class="flex flex-wrap gap-2">
                                        <x-ui.button type="submit" name="action" value="activate">
                                            Approve and activate
                                        </x-ui.button>
                                        <x-ui.button type="submit" name="action" value="draft" variant="secondary">
                                            Save as draft
                                        </x-ui.button>
                                        <x-ui.button variant="secondary" href="{{ route('chatbot.faqs.index', ['tab' => 'review']) }}">
                                            Cancel
                                        </x-ui.button>
                                    </div>
                                </form>
                            </x-forms.form-section>
                        </x-ui.card>
                    @endif

                    @if ($pending === null || $pending->total() === 0)
                        <x-ui.card>
                            <p class="text-sm text-muted-foreground">No unanswered questions waiting for review.</p>
                        </x-ui.card>
                    @else
                        <div class="overflow-hidden rounded-xl border border-border bg-surface">
                            <ul class="divide-y divide-border" role="list">
                                @foreach ($pending as $item)
                                    <li class="flex flex-col gap-3 px-5 py-4 sm:flex-row sm:items-start sm:justify-between">
                                        <div class="min-w-0 space-y-1">
                                            <p class="font-medium text-foreground">{{ $item->original_question }}</p>
                                            <p class="text-helper">
                                                {{ $item->occurrence_count }} occurrence(s)
                                                · Last {{ $item->last_seen_at?->timezone($business->timezone)->format('Y-m-d H:i') }}
                                                · {{ $item->status->label() }}
                                            </p>
                                        </div>
                                        <div class="flex flex-wrap gap-2">
                                            @if ($item->conversation_id)
                                                <x-ui.button variant="secondary" href="{{ route('conversations.show', $item->conversation_id) }}">
                                                    Conversation
                                                </x-ui.button>
                                            @endif
                                            <x-ui.button href="{{ route('chatbot.faqs.index', ['tab' => 'review', 'pending' => $item->id]) }}">
                                                Answer
                                            </x-ui.button>
                                            <form method="post" action="{{ route('chatbot.faqs.pending.dismiss', $item) }}">
                                                @csrf
                                                <x-ui.button type="submit" variant="secondary">Dismiss</x-ui.button>
                                            </form>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                        <div>{{ $pending->withQueryString()->links() }}</div>
                    @endif
                </section>
            @endif

            @if ($tab === 'saved')
                <section aria-label="Saved FAQs" class="space-y-6">
                    <x-ui.card>
                        <x-forms.form-section
                            title="{{ $editingFaq ? 'Edit FAQ' : 'Create FAQ' }}"
                            description="{{ $editingFaq ? 'Editing an active FAQ moves it back to draft until you approve again.' : 'Create a FAQ manually, or activate immediately after review.' }}"
                        >
                            <form
                                method="post"
                                action="{{ $editingFaq ? route('chatbot.faqs.update', $editingFaq) : route('chatbot.faqs.store') }}"
                                class="space-y-4"
                            >
                                @csrf
                                @if ($editingFaq)
                                    @method('PUT')
                                @endif

                                <x-forms.form-field label="Question" htmlFor="canonical_question" :error="$errors->first('canonical_question')">
                                    <x-forms.input
                                        id="canonical_question"
                                        name="canonical_question"
                                        value="{{ old('canonical_question', $editingFaq?->canonical_question) }}"
                                        :invalid="$errors->has('canonical_question')"
                                    />
                                </x-forms.form-field>
                                <x-forms.form-field label="Answer" htmlFor="answer" :error="$errors->first('answer')">
                                    <x-forms.textarea
                                        id="answer"
                                        name="answer"
                                        rows="4"
                                        :invalid="$errors->has('answer')"
                                    >{{ old('answer', $editingFaq?->answer) }}</x-forms.textarea>
                                </x-forms.form-field>

                                @if (! $editingFaq)
                                    <label class="flex items-center gap-2 text-sm text-foreground">
                                        <input type="checkbox" name="activate" value="1" @checked(old('activate')) class="rounded border-border" />
                                        Approve and activate immediately
                                    </label>
                                @endif

                                <div class="flex flex-wrap gap-2">
                                    <x-ui.button type="submit">
                                        {{ $editingFaq ? 'Save changes' : 'Create FAQ' }}
                                    </x-ui.button>
                                    @if ($editingFaq)
                                        <x-ui.button variant="secondary" href="{{ route('chatbot.faqs.index', ['tab' => 'saved']) }}">
                                            Cancel edit
                                        </x-ui.button>
                                    @endif
                                </div>
                            </form>
                        </x-forms.form-section>
                    </x-ui.card>

                    <form method="get" action="{{ route('chatbot.faqs.index') }}" class="flex flex-wrap items-end gap-3">
                        <input type="hidden" name="tab" value="saved" />
                        <x-forms.form-field label="Search" htmlFor="q">
                            <x-forms.input id="q" name="q" value="{{ $search }}" placeholder="Search questions or answers" />
                        </x-forms.form-field>
                        <x-forms.form-field label="Status" htmlFor="status">
                            <x-forms.select id="status" name="status">
                                <option value="all" @selected(($statusFilter ?? 'all') === 'all' || $statusFilter === null)>All</option>
                                <option value="active" @selected($statusFilter === 'active')>Active</option>
                                <option value="draft" @selected($statusFilter === 'draft')>Draft</option>
                                <option value="archived" @selected($statusFilter === 'archived')>Archived</option>
                            </x-forms.select>
                        </x-forms.form-field>
                        <x-ui.button type="submit" variant="secondary">Filter</x-ui.button>
                    </form>

                    @if ($faqs === null || $faqs->total() === 0)
                        <x-ui.card>
                            <p class="text-sm text-muted-foreground">No saved FAQs yet. Approve a pending question or create one above.</p>
                        </x-ui.card>
                    @else
                        <div class="overflow-hidden rounded-xl border border-border bg-surface">
                            <ul class="divide-y divide-border" role="list">
                                @foreach ($faqs as $faq)
                                    <li class="space-y-3 px-5 py-4">
                                        <div class="flex flex-wrap items-start justify-between gap-3">
                                            <div class="min-w-0 space-y-1">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <p class="font-medium text-foreground">{{ $faq->canonical_question }}</p>
                                                    <x-ui.badge :tone="$faq->status->value === 'active' ? 'success' : ($faq->status->value === 'draft' ? 'warning' : 'neutral')">
                                                        {{ $faq->status->label() }}
                                                    </x-ui.badge>
                                                </div>
                                                <p class="text-sm text-foreground whitespace-pre-wrap">{{ $faq->answer }}</p>
                                                <p class="text-helper">
                                                    Used {{ $faq->usage_count }} time(s)
                                                    · Revision {{ $faq->revision }}
                                                    @if ($faq->approved_at)
                                                        · Approved {{ $faq->approved_at->timezone($business->timezone)->format('Y-m-d H:i') }}
                                                    @endif
                                                </p>
                                            </div>
                                            <div class="flex flex-wrap gap-2">
                                                <x-ui.button variant="secondary" href="{{ route('chatbot.faqs.index', ['tab' => 'saved', 'edit' => $faq->id]) }}">
                                                    Edit
                                                </x-ui.button>
                                                @if ($faq->status->value !== 'active' && $faq->status->value !== 'archived')
                                                    <form method="post" action="{{ route('chatbot.faqs.activate', $faq) }}">
                                                        @csrf
                                                        <x-ui.button type="submit">Approve and activate</x-ui.button>
                                                    </form>
                                                @endif
                                                @if ($faq->status->value === 'active')
                                                    <form method="post" action="{{ route('chatbot.faqs.deactivate', $faq) }}">
                                                        @csrf
                                                        <x-ui.button type="submit" variant="secondary">Deactivate</x-ui.button>
                                                    </form>
                                                @endif
                                                @if ($faq->status->value !== 'archived')
                                                    <form method="post" action="{{ route('chatbot.faqs.archive', $faq) }}">
                                                        @csrf
                                                        <x-ui.button type="submit" variant="secondary">Archive</x-ui.button>
                                                    </form>
                                                @endif
                                            </div>
                                        </div>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                        <div>{{ $faqs->withQueryString()->links() }}</div>
                    @endif
                </section>
            @endif

            @if ($tab === 'dismissed')
                <section aria-label="Dismissed questions" class="space-y-4">
                    @if ($dismissed === null || $dismissed->total() === 0)
                        <x-ui.card>
                            <p class="text-sm text-muted-foreground">No dismissed questions.</p>
                        </x-ui.card>
                    @else
                        <div class="overflow-hidden rounded-xl border border-border bg-surface">
                            <ul class="divide-y divide-border" role="list">
                                @foreach ($dismissed as $item)
                                    <li class="px-5 py-4">
                                        <p class="font-medium text-foreground">{{ $item->original_question }}</p>
                                        <p class="text-helper">
                                            Dismissed {{ $item->reviewed_at?->timezone($business->timezone)->format('Y-m-d H:i') }}
                                            · {{ $item->occurrence_count }} occurrence(s)
                                        </p>
                                    </li>
                                @endforeach
                            </ul>
                        </div>
                        <div>{{ $dismissed->withQueryString()->links() }}</div>
                    @endif
                </section>
            @endif
        </div>
    </x-layout.content-container>
</x-layout.app>

<x-layout.app title="AI test chat">
    <x-layout.content-container>
        <x-layout.page-header
            title="AI test chat"
            description="Internal staff-session proof chat. Operational inbox is separate."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Conversations', 'href' => route('conversations')],
                ['label' => 'AI test chat'],
            ]"
        >
            <x-slot:primaryAction>
                <x-ui.button variant="secondary" href="{{ route('conversations') }}">
                    Back to inbox
                </x-ui.button>
            </x-slot:primaryAction>
        </x-layout.page-header>

        <div
            x-data="salesProofChat()"
            x-cloak
            class="flex min-h-[calc(100vh-12rem)] flex-col"
        >
            <div class="chat-panel">
                <div class="flex flex-wrap items-center gap-2 border-b border-border bg-secondary-50/70 px-4 py-3">
                    <x-ui.ai-indicator />
                    <span class="text-helper">Internal Sales Proof test UI</span>
                    <template x-if="conversationId !== null">
                        <span class="text-helper ml-auto">
                            Conversation #<span class="font-medium text-foreground" x-text="conversationId"></span>
                        </span>
                    </template>
                </div>

                <div
                    class="flex-1 space-y-3 overflow-y-auto bg-[linear-gradient(180deg,var(--sellora-secondary-50)_0%,var(--sellora-surface)_48%)] px-4 py-5"
                    role="log"
                    aria-live="polite"
                    aria-relevant="additions"
                    aria-label="Conversation messages"
                >
                    <template x-if="booting">
                        <x-feedback.loading-state label="Starting test conversation…" />
                    </template>

                    <template x-if="!booting && messages.length === 0 && !error">
                        <x-feedback.empty-state
                            title="No messages yet"
                            description='Ask about colours, sizes, stock, or price. Example: "black colour eka thiyenawada?"'
                        >
                            <x-slot:icon>
                                <x-ui.icon name="message-square" class="h-5 w-5" />
                            </x-slot:icon>
                        </x-feedback.empty-state>
                    </template>

                    <template x-for="message in messages" :key="message.id">
                        <div
                            class="flex"
                            :class="message.role === 'customer' ? 'justify-end' : 'justify-start'"
                        >
                            <div
                                class="max-w-[min(100%,28rem)] rounded-xl px-3.5 py-2.5 text-sm leading-relaxed whitespace-pre-wrap shadow-sm"
                                :class="message.role === 'customer'
                                    ? 'rounded-br-md bg-primary-600 text-inverse'
                                    : 'rounded-bl-md border border-border bg-surface text-foreground'"
                            >
                                <p
                                    class="mb-1 text-[0.6875rem] font-semibold tracking-wide uppercase opacity-70"
                                    x-text="message.role === 'customer' ? 'Customer' : 'Assistant'"
                                ></p>
                                <span x-text="message.content"></span>
                            </div>
                        </div>
                    </template>

                    <template x-if="sending">
                        <div class="flex justify-start">
                            <div class="rounded-xl rounded-bl-md border border-border bg-surface px-3.5 py-2.5 text-sm text-muted shadow-sm">
                                Assistant is typing…
                            </div>
                        </div>
                    </template>

                    <div x-ref="bottom"></div>
                </div>

                <template x-if="error">
                    <div class="border-t border-border px-4 py-3">
                        <div role="alert" class="flex gap-3 rounded-lg border border-danger-border bg-danger-bg px-3.5 py-3 text-danger">
                            <x-ui.icon name="alert-circle" class="mt-0.5 h-4 w-4 shrink-0" />
                            <p class="text-sm" x-text="error"></p>
                        </div>
                    </div>
                </template>

                <form
                    class="flex gap-2 border-t border-border bg-surface p-3 sm:p-4"
                    x-on:submit.prevent="sendMessage()"
                >
                    <x-forms.input
                        x-model="input"
                        placeholder="Type a customer message…"
                        class="min-w-0 flex-1"
                        aria-label="Customer message"
                        x-bind:disabled="booting || conversationId === null || sending"
                    />
                    <x-ui.button
                        type="submit"
                        x-bind:disabled="booting || conversationId === null || sending || input.trim() === ''"
                        x-bind:aria-busy="sending ? 'true' : null"
                    >
                        <x-ui.icon
                            name="loader"
                            class="h-4 w-4 animate-spin"
                            x-show="sending"
                            x-cloak
                        />
                        <span x-text="sending ? 'Sending…' : 'Send'"></span>
                    </x-ui.button>
                </form>
            </div>
        </div>
    </x-layout.content-container>
</x-layout.app>

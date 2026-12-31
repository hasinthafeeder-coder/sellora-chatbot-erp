@props([
    'platform',
    'timezone' => 'Asia/Colombo',
])

@php
    $integration = $platform['integration'];
    $action = $integration['primary_action'];
    $actionHref = route('chatbot.platforms.setup', $platform['id']).($action['anchor'] ? '#'.$action['anchor'] : '');
    $missing = $integration['missing'];
    $formatTime = fn ($value) => \Illuminate\Support\Carbon::parse($value)->timezone($timezone)->format('Y-m-d H:i T');
@endphp

<x-ui.card class="flex h-full flex-col" aria-label="{{ $platform['label'] }} integration">
    <div class="flex items-start gap-3">
        <span class="flex h-10 w-10 shrink-0 items-center justify-center rounded-lg bg-primary-50 text-primary-700">
            <x-ui.icon :name="$integration['icon']" class="h-5 w-5" />
        </span>
        <div class="min-w-0 flex-1 space-y-1">
            <div class="flex flex-wrap items-center gap-2">
                <h3 class="text-base font-semibold text-foreground">{{ $platform['label'] }}</h3>
                <x-ui.badge :tone="$integration['tone']">{{ $integration['state_label'] }}</x-ui.badge>
            </div>
            <p class="text-helper">{{ $integration['enables'] }}</p>
        </div>
    </div>

    <p class="mt-4 text-sm text-foreground">{{ $integration['summary'] }}</p>

    <div class="mt-4 space-y-3">
        <x-chatbot.progress-bar
            :percent="$integration['progress']['percent']"
            :done="$integration['progress']['done']"
            :total="$integration['progress']['total']"
            :label="$platform['label'].' setup progress'"
        />
        <x-chatbot.step-list :steps="$integration['steps']" />
    </div>

    @if (count($missing) > 0)
        <div class="mt-4 rounded-lg border border-border bg-secondary-50/60 p-3">
            <p class="text-label">Still missing</p>
            <ul class="text-helper mt-1 list-disc space-y-0.5 pl-4">
                @foreach ($missing as $item)
                    <li>{{ $item }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="mt-4 flex flex-wrap items-center gap-2">
        <x-ui.button :variant="$action['variant']" size="sm" href="{{ $actionHref }}">
            {{ auth()->user()->can('integrations.manage') ? $action['label'] : 'View details' }}
            <x-ui.icon name="chevron-right" class="h-4 w-4" />
        </x-ui.button>
    </div>

    <details class="group mt-4 border-t border-border pt-3">
        <summary class="text-label flex cursor-pointer list-none items-center gap-1 rounded-md py-1 text-primary-700 hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary-600 [&::-webkit-details-marker]:hidden">
            <x-ui.icon name="chevron-right" class="h-4 w-4 transition-transform group-open:rotate-90" />
            Diagnostics and details
        </summary>

        <div class="mt-3 space-y-4">
            <dl class="text-helper space-y-1">
                <div class="flex flex-wrap gap-x-2">
                    <dt class="font-medium text-foreground">Status detail:</dt>
                    <dd>{{ $platform['display_status'] }}</dd>
                </div>
                <div>
                    <dt class="sr-only">Setup note</dt>
                    <dd>{{ $platform['setup_note'] }}</dd>
                </div>
            </dl>

            @if (count($platform['connections']) === 0)
                <x-feedback.empty-state
                    title="No accounts connected"
                    description="No persisted platform connection exists for this provider."
                />
            @else
                <ul class="space-y-3">
                    @foreach ($platform['connections'] as $connection)
                        @php
                            $opState = $connection['operational_state'] ?? 'not_connected';
                            $opTone = match ($opState) {
                                'operational' => 'success',
                                'action_required' => 'danger',
                                'connected_unverified', 'connected_not_operational' => 'warning',
                                default => 'neutral',
                            };
                        @endphp
                        <li class="rounded-lg border border-border p-3">
                            <div class="flex flex-wrap items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <p class="font-medium text-foreground">{{ $connection['display_name'] ?: 'Unnamed account' }}</p>
                                    <p class="text-helper">{{ $connection['external_account_id'] ?: 'No external account id' }}</p>
                                </div>
                                <x-ui.badge :tone="$opTone">
                                    {{ $connection['operational_state_label'] ?? $connection['status_label'] }}
                                </x-ui.badge>
                            </div>

                            <p class="text-helper mt-2">
                                Connection {{ $connection['status_label'] }}
                                · Webhook {{ ! empty($connection['webhook_ready']) ? 'ready' : 'not ready' }}
                                · Outbound {{ ! empty($connection['outbound_ready']) ? 'enabled' : 'stopped' }}
                            </p>

                            @if (! empty($connection['action_required']))
                                <p class="mt-1 text-sm text-danger">
                                    Action required — review credentials, webhook, or outbound failures.
                                </p>
                            @endif

                            <div class="mt-2 space-y-0.5 text-sm text-muted">
                                <p>
                                    Last inbound:
                                    {{ ! empty($connection['last_successful_inbound_at']) ? $formatTime($connection['last_successful_inbound_at']) : 'Unavailable' }}
                                </p>
                                <p>
                                    Last provider accepted:
                                    {{ ! empty($connection['last_provider_accepted_at']) ? $formatTime($connection['last_provider_accepted_at']) : 'Unavailable' }}
                                </p>
                                <p>
                                    Last delivered:
                                    {{ ! empty($connection['last_delivered_at']) ? $formatTime($connection['last_delivered_at']) : 'Unavailable' }}
                                </p>
                                <p class="text-helper">
                                    Failures (7d): webhook {{ (int) ($connection['recent_webhook_failures'] ?? 0) }}
                                    · outbound {{ (int) ($connection['recent_outbound_failures'] ?? 0) }}
                                </p>
                            </div>

                            <div class="mt-2 flex flex-wrap justify-end gap-2">
                                @if ($connection['status'] === 'disconnected')
                                    <span class="text-helper">Disconnected</span>
                                @elseif (auth()->user()->can('integrations.manage'))
                                    <form method="post" action="{{ route('chatbot.connections.verify', $connection['id']) }}">
                                        @csrf
                                        <x-ui.button type="submit" variant="ghost" size="sm">Verify</x-ui.button>
                                    </form>
                                    <form
                                        method="post"
                                        action="{{ route('chatbot.connections.disconnect', $connection['id']) }}"
                                        onsubmit="return confirm('Disconnect removes local credentials for this channel only. Remote Meta assets are not deleted. Continue?')"
                                    >
                                        @csrf
                                        <input type="hidden" name="confirm_disconnect" value="1">
                                        <x-ui.button type="submit" variant="ghost" size="sm">Disconnect</x-ui.button>
                                    </form>
                                @endif
                            </div>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </details>
</x-ui.card>

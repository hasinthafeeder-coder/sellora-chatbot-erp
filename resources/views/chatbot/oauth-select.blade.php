@php
    use App\Domain\Chatbot\Enums\PlatformIdentifier;
    $selectionMode = $selection_mode ?? 'page';
    $isInstagram = $platform === PlatformIdentifier::Instagram;
    $isWhatsApp = $platform === PlatformIdentifier::WhatsappBusiness || $selectionMode === 'phone';
    $assetField = $isWhatsApp ? 'phone_number_id' : 'page_id';
    $titleNoun = $isWhatsApp ? 'WhatsApp phone number' : ($isInstagram ? 'Instagram account' : 'Facebook Page');
@endphp

<x-layout.app title="Select {{ $platform->label() }} account">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Select {{ $titleNoun }}"
            description="Choose which asset {{ config('brand.product_name', 'BizBot') }} should use for {{ $business->name }}. Tokens stay on the server."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Chatbot', 'href' => route('chatbot.index')],
                ['label' => $platform->label().' setup', 'href' => route('chatbot.platforms.setup', $platform->value)],
                ['label' => 'Select account'],
            ]"
        />

        <x-ui.card>
            @if (count($pages) === 0)
                <x-feedback.empty-state
                    title="No eligible accounts"
                    description="Restart authorization after confirming you admin an eligible {{ $isWhatsApp ? 'WhatsApp Business phone number' : ('Page'.($isInstagram ? ' with a linked Instagram Professional account' : '')) }}."
                />
                <div class="mt-4">
                    <x-ui.button href="{{ route('chatbot.platforms.setup', $platform->value) }}" variant="secondary">
                        Back to setup
                    </x-ui.button>
                </div>
            @else
                <p class="text-sm text-foreground">
                    Authorization succeeded. Pick one {{ $titleNoun }} to bind to this business.
                    Nothing is marked Connected until you confirm.
                    @if ($isWhatsApp)
                        Other connected numbers on this business stay active.
                    @else
                        Other connected Pages on this business stay active.
                    @endif
                </p>

                <form
                    method="post"
                    action="{{ route('integrations.meta.oauth.select.submit', $platform->value) }}"
                    class="mt-4 space-y-3"
                >
                    @csrf
                    <input type="hidden" name="selection_token" value="{{ $selection_token }}">

                    <fieldset class="space-y-2">
                        <legend class="sr-only">Available accounts</legend>
                        @foreach ($pages as $page)
                            <label class="flex cursor-pointer items-start gap-3 rounded-lg border border-border p-3 hover:bg-secondary-50/60 has-[:checked]:border-primary-600 has-[:checked]:bg-primary-50/40">
                                <input
                                    type="radio"
                                    name="{{ $assetField }}"
                                    value="{{ $page['id'] }}"
                                    class="mt-1"
                                    @checked($loop->first)
                                    required
                                >
                                <span class="min-w-0">
                                    <span class="block font-medium text-foreground">{{ $page['name'] }}</span>
                                    <span class="text-helper block">
                                        @if ($isWhatsApp)
                                            Phone number ID: {{ $page['id'] }}
                                            @if (! empty($page['phone_number']))
                                                · {{ $page['phone_number'] }}
                                            @endif
                                            @if (! empty($page['waba_id']))
                                                · WABA: {{ $page['waba_id'] }}
                                            @endif
                                            @if (! empty($page['category']))
                                                · {{ $page['category'] }}
                                            @endif
                                        @else
                                            Page ID: {{ $page['id'] }}
                                            @if (! empty($page['instagram_username']))
                                                · Instagram @{{ $page['instagram_username'] }}
                                            @elseif (! empty($page['instagram_id']))
                                                · Instagram ID: {{ $page['instagram_id'] }}
                                            @endif
                                            @if (! empty($page['category']))
                                                · {{ $page['category'] }}
                                            @endif
                                        @endif
                                    </span>
                                </span>
                            </label>
                        @endforeach
                    </fieldset>

                    <div class="flex flex-wrap gap-2 pt-2">
                        <x-ui.button type="submit">
                            Connect selected account
                        </x-ui.button>
                        <x-ui.button href="{{ route('chatbot.platforms.setup', $platform->value) }}" variant="secondary">
                            Cancel
                        </x-ui.button>
                    </div>
                </form>
            @endif
        </x-ui.card>
    </x-layout.content-container>
</x-layout.app>

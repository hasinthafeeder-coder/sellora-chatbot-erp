<x-layout.app title="Feeder connection">
    <x-layout.content-container width="narrow">
        <x-layout.page-header
            title="Feeder connection"
            description="Connect {{ $business->name }} to a Feeder reseller company. Technical connection and eligibility are separate."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Settings', 'href' => \App\Support\Workspace\Navigation::routeAvailable('settings') ? route('settings') : null],
                ['label' => 'Feeder'],
            ]"
        />

        <div class="space-y-6">
            @if (session('success'))
                <x-feedback.alert tone="success">{{ session('success') }}</x-feedback.alert>
            @endif

            @if ($errors->any())
                <x-feedback.alert tone="danger">{{ $errors->first() }}</x-feedback.alert>
            @endif

            @if (! empty($status['remote_error']))
                <x-feedback.alert tone="warning">{{ $status['remote_error'] }}</x-feedback.alert>
            @endif

            <x-ui.card>
                <x-forms.form-section
                    title="Technical connection"
                    description="Whether this Sellora business holds an active Feeder grant. This is not package activation."
                >
                    @php
                        $connected = (bool) ($status['connection']['technically_connected'] ?? false);
                        $connectionTone = $connected ? 'success' : 'neutral';
                        $connectionLabel = $connected
                            ? 'Connected'
                            : (($status['connection']['status'] ?? null) === 'revoked' ? 'Revoked' : 'Not connected');
                    @endphp

                    <div class="mb-4 flex flex-wrap items-center gap-3">
                        <x-ui.badge :tone="$connectionTone">{{ $connectionLabel }}</x-ui.badge>
                        @if (! ($status['configured'] ?? false))
                            <span class="text-sm text-helper">Server Feeder client credentials are not configured.</span>
                        @endif
                    </div>

                    @if ($status['connection']['present'] ?? false)
                        <dl class="grid gap-3 text-sm sm:grid-cols-2">
                            <div>
                                <dt class="text-helper">Feeder company</dt>
                                <dd class="font-medium text-foreground">
                                    {{ $status['connection']['company_name'] ?: '—' }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-helper">Company UUID</dt>
                                <dd class="font-mono text-foreground">{{ $status['connection']['feeder_company_uuid'] ?: '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-helper">External business id</dt>
                                <dd class="font-mono text-foreground">{{ $status['connection']['external_business_id'] ?: '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-helper">Environment</dt>
                                <dd class="font-mono text-foreground">{{ $status['connection']['environment_namespace'] ?: '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-helper">Grant UUID</dt>
                                <dd class="font-mono text-foreground">{{ $status['connection']['grant_uuid'] ?: '—' }}</dd>
                            </div>
                            <div>
                                <dt class="text-helper">Last verified</dt>
                                <dd class="text-foreground">{{ $status['connection']['last_verified_at'] ?: '—' }}</dd>
                            </div>
                        </dl>
                    @else
                        <p class="text-sm text-helper">No Feeder grant is stored for this business yet.</p>
                    @endif
                </x-forms.form-section>
            </x-ui.card>

            <x-ui.card>
                <x-forms.form-section
                    title="Eligibility (separate from connection)"
                    description="Returned by Feeder. requires_review with PACKAGE_ENTITLEMENT_UNAVAILABLE does not activate a commercial package."
                >
                    @if ($status['eligibility'] ?? null)
                        @php
                            $elig = $status['eligibility'];
                            $eligStatus = $elig['status'] ?? '';
                            $eligTone = match ($eligStatus) {
                                'eligible' => 'success',
                                'requires_review' => 'warning',
                                'ineligible' => 'danger',
                                default => 'neutral',
                            };
                        @endphp

                        <div class="mb-4 flex flex-wrap items-center gap-3">
                            <x-ui.badge :tone="$eligTone">{{ $eligStatus !== '' ? $eligStatus : 'unknown' }}</x-ui.badge>
                            <span class="text-sm text-foreground">{{ $elig['summary'] }}</span>
                        </div>

                        <p class="mb-2 text-sm text-helper">
                            Package activated: <span class="font-medium text-foreground">no</span>
                            @if (! empty($elig['commercially_eligible']))
                                (Feeder marked eligible)
                            @endif
                        </p>

                        @if (! empty($elig['reason_codes']))
                            <ul class="list-disc space-y-1 pl-5 text-sm text-foreground">
                                @foreach ($elig['reason_codes'] as $code)
                                    <li class="font-mono">{{ $code }}</li>
                                @endforeach
                            </ul>
                        @endif
                    @else
                        <p class="text-sm text-helper">Eligibility is unavailable until a grant is connected and Feeder responds.</p>
                    @endif
                </x-forms.form-section>
            </x-ui.card>

            @if (auth()->user()->cannot('integrations.manage'))
                <p class="text-helper">Only the business owner can connect or revoke Feeder.</p>
            @elseif (! $connected)
                <x-ui.card>
                    <x-forms.form-section
                        title="Connect with grant token"
                        description="On Feeder, an authorized reseller user creates the Sellora grant (Integrations → Sellora → connect), optionally binding external tenant id {{ $expectedExternalTenantId }}. Paste the one-time grant token here. Tokens are never shown again after save."
                    >
                        <form
                            method="post"
                            action="{{ route('integrations.feeder.connect') }}"
                            class="space-y-4"
                            autocomplete="off"
                        >
                            @csrf

                            <x-forms.form-field
                                label="Grant token"
                                htmlFor="grant_token"
                                required
                                :error="$errors->first('grant_token')"
                                helper-text="Starts with igt_. Stored encrypted. Never share in chat logs."
                            >
                                <x-forms.input
                                    id="grant_token"
                                    name="grant_token"
                                    type="password"
                                    value=""
                                    required
                                    autocomplete="off"
                                    :invalid="$errors->has('grant_token')"
                                />
                            </x-forms.form-field>

                            <x-ui.button type="submit" variant="primary">
                                Connect Feeder company
                            </x-ui.button>
                        </form>
                    </x-forms.form-section>
                </x-ui.card>
            @else
                <x-ui.card>
                    <x-forms.form-section
                        title="Revoke connection"
                        description="Revokes this business's Feeder grant via the Integration API, then clears the local active connection. Idempotent if Feeder already revoked it."
                    >
                        <form
                            method="post"
                            action="{{ route('integrations.feeder.revoke') }}"
                            class="space-y-4"
                            onsubmit="return confirm('Revoke the Feeder connection for this business?');"
                        >
                            @csrf

                            <x-forms.form-field
                                label="Reason (optional)"
                                htmlFor="reason"
                                :error="$errors->first('revoke')"
                            >
                                <x-forms.input
                                    id="reason"
                                    name="reason"
                                    value="{{ old('reason') }}"
                                    maxlength="255"
                                />
                            </x-forms.form-field>

                            <x-ui.button type="submit" variant="danger">
                                Revoke Feeder connection
                            </x-ui.button>
                        </form>
                    </x-forms.form-section>
                </x-ui.card>
            @endif
        </div>
    </x-layout.content-container>
</x-layout.app>

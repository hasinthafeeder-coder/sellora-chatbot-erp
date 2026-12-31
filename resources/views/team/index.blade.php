@php
    use App\Domain\Users\Enums\BusinessRole;
@endphp

<x-layout.app title="Team">
    <x-layout.content-container>
        <x-layout.page-header
            title="Team"
            description="Invite people to this business and choose what they can do."
            :breadcrumbs="[
                ['label' => 'Dashboard', 'href' => route('dashboard')],
                ['label' => 'Team'],
            ]"
        />

        @if (session('success'))
            <x-feedback.alert tone="success" class="mb-4">{{ session('success') }}</x-feedback.alert>
        @endif
        @if ($errors->has('team'))
            <x-feedback.alert tone="danger" class="mb-4">{{ $errors->first('team') }}</x-feedback.alert>
        @endif

        <div class="space-y-8">
            <x-ui.card>
                <x-forms.form-section
                    title="Invite a team member"
                    description="We email a link that works once and expires in {{ \App\Domain\Users\Services\TeamInvitationService::EXPIRES_IN_DAYS }} days. Inviting the same email again sends a new link and ends the old one."
                >
                    <form method="post" action="{{ route('team.invitations.store') }}" class="grid gap-4 sm:grid-cols-[2fr_1fr_auto] sm:items-end">
                        @csrf
                        <x-forms.form-field label="Email" htmlFor="email" required :error="$errors->first('email')">
                            <x-forms.input
                                id="email"
                                name="email"
                                type="email"
                                autocomplete="off"
                                required
                                value="{{ old('email') }}"
                                :invalid="$errors->has('email')"
                            />
                        </x-forms.form-field>
                        <x-forms.form-field label="Role" htmlFor="role" required :error="$errors->first('role')">
                            <x-forms.select
                                id="role"
                                name="role"
                                :options="$roleOptions"
                                value="{{ old('role', BusinessRole::Agent->value) }}"
                                :invalid="$errors->has('role')"
                            />
                        </x-forms.form-field>
                        <x-ui.button type="submit">Send invitation</x-ui.button>
                    </form>

                    <dl class="mt-4 space-y-2 text-sm">
                        @foreach ($roles as $role)
                            <div>
                                <dt class="inline font-medium text-foreground">{{ $role->label() }}:</dt>
                                <dd class="inline text-muted">{{ $role->description() }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </x-forms.form-section>
            </x-ui.card>

            <section aria-label="Members">
                <h2 class="mb-3 text-lg font-semibold tracking-tight text-foreground">Members</h2>
                <x-tables.data-table :empty="false">
                    <x-tables.table>
                        <x-tables.table-header>
                            <x-tables.table-row>
                                <x-tables.table-cell header>Name</x-tables.table-cell>
                                <x-tables.table-cell header>Email</x-tables.table-cell>
                                <x-tables.table-cell header>Role</x-tables.table-cell>
                                <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                            </x-tables.table-row>
                        </x-tables.table-header>
                        <tbody>
                            @foreach ($members as $member)
                                @php
                                    $memberRole = $member->businessRole();
                                @endphp
                                <x-tables.table-row>
                                    <x-tables.table-cell>
                                        <span class="font-medium text-foreground">{{ $member->user->name }}</span>
                                    </x-tables.table-cell>
                                    <x-tables.table-cell>{{ $member->user->email }}</x-tables.table-cell>
                                    <x-tables.table-cell>
                                        @if ($memberRole === BusinessRole::Owner)
                                            <x-ui.badge tone="success">{{ $memberRole->label() }}</x-ui.badge>
                                        @else
                                            <form
                                                method="post"
                                                action="{{ route('team.members.update', $member->id) }}"
                                                class="flex items-center gap-2"
                                            >
                                                @csrf
                                                @method('PUT')
                                                <x-forms.select
                                                    name="role"
                                                    aria-label="Role for {{ $member->user->name }}"
                                                    :options="$roleOptions"
                                                    value="{{ $memberRole?->value }}"
                                                />
                                                <x-ui.button type="submit" variant="secondary" size="sm">Save</x-ui.button>
                                            </form>
                                        @endif
                                    </x-tables.table-cell>
                                    <x-tables.table-cell class="text-right">
                                        @if ($memberRole !== BusinessRole::Owner)
                                            <x-tables.table-actions>
                                                <x-ui.confirm-action
                                                    name="remove-member-{{ $member->id }}"
                                                    title="Remove team member?"
                                                    description="They lose access immediately. Their past work stays in this business."
                                                    :action="route('team.members.remove', $member->id)"
                                                    confirm-label="Remove"
                                                >
                                                    <x-slot:trigger>
                                                        <x-ui.button type="button" variant="ghost" size="sm">Remove</x-ui.button>
                                                    </x-slot:trigger>
                                                    Remove <span class="font-medium text-foreground">{{ $member->user->name }}</span> from this business?
                                                </x-ui.confirm-action>
                                            </x-tables.table-actions>
                                        @endif
                                    </x-tables.table-cell>
                                </x-tables.table-row>
                            @endforeach
                        </tbody>
                    </x-tables.table>
                </x-tables.data-table>
            </section>

            @if ($invitations->isNotEmpty())
                <section aria-label="Invitations">
                    <h2 class="mb-3 text-lg font-semibold tracking-tight text-foreground">Invitations</h2>
                    <x-tables.data-table :empty="false">
                        <x-tables.table>
                            <x-tables.table-header>
                                <x-tables.table-row>
                                    <x-tables.table-cell header>Email</x-tables.table-cell>
                                    <x-tables.table-cell header>Role</x-tables.table-cell>
                                    <x-tables.table-cell header>Status</x-tables.table-cell>
                                    <x-tables.table-cell header class="text-right">Actions</x-tables.table-cell>
                                </x-tables.table-row>
                            </x-tables.table-header>
                            <tbody>
                                @foreach ($invitations as $invitation)
                                    <x-tables.table-row>
                                        <x-tables.table-cell>{{ $invitation->email }}</x-tables.table-cell>
                                        <x-tables.table-cell>{{ $invitation->role->label() }}</x-tables.table-cell>
                                        <x-tables.table-cell>
                                            @if ($invitation->isExpired())
                                                <x-ui.badge tone="neutral">Expired</x-ui.badge>
                                            @elseif ($invitation->token_hash === null)
                                                <x-ui.badge tone="warning">Email not sent yet</x-ui.badge>
                                            @else
                                                <x-ui.badge tone="info">Waiting for reply</x-ui.badge>
                                            @endif
                                        </x-tables.table-cell>
                                        <x-tables.table-cell class="text-right">
                                            <form method="post" action="{{ route('team.invitations.revoke', $invitation->id) }}">
                                                @csrf
                                                <x-ui.button type="submit" variant="ghost" size="sm">Cancel invitation</x-ui.button>
                                            </form>
                                        </x-tables.table-cell>
                                    </x-tables.table-row>
                                @endforeach
                            </tbody>
                        </x-tables.table>
                    </x-tables.data-table>
                </section>
            @endif
        </div>
    </x-layout.content-container>
</x-layout.app>

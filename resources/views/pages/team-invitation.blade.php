@extends('layouts.guest')

@section('title', 'Team invitation · '.\App\Support\Brand::productName())

@section('content')
    <div class="relative min-h-screen overflow-hidden bg-background">
        <div
            class="pointer-events-none absolute inset-0 bg-[radial-gradient(ellipse_at_top,_var(--sellora-primary-50),_transparent_55%)]"
            aria-hidden="true"
        ></div>

        <x-layout.content-container narrow class="relative flex min-h-screen items-center py-10">
            <div class="auth-panel mx-auto max-w-md space-y-6">
                <div class="space-y-3 text-center">
                    <div class="flex justify-center">
                        <span class="shell-brand-mark h-10 w-10 text-base">{{ \App\Support\Brand::markLetter() }}</span>
                    </div>
                    <div class="space-y-1">
                        @if ($invitation === null)
                            <h1 class="text-page-title">This invitation is not valid</h1>
                            <p class="text-body text-muted">
                                The link was already used, cancelled or replaced, or it has expired. Ask the business owner to invite you again.
                            </p>
                        @else
                            <h1 class="text-page-title">Join {{ $invitation->business->name }}</h1>
                            <p class="text-body text-muted">
                                You are invited as <span class="font-medium text-foreground">{{ $invitation->role->label() }}</span>.
                                {{ $invitation->role->description() }}
                            </p>
                        @endif
                    </div>
                </div>

                @if ($invitation === null)
                    <x-ui.button href="{{ $user ? route('dashboard') : route('sign-in') }}" variant="secondary" class="w-full" size="lg">
                        {{ $user ? 'Go to dashboard' : 'Go to sign in' }}
                    </x-ui.button>
                @elseif ($user === null)
                    <p class="text-center text-helper">
                        Continue with <span class="font-medium text-foreground">{{ $invitation->email }}</span>.
                    </p>
                    <div class="space-y-3">
                        <x-ui.button href="{{ route('register') }}" class="w-full" size="lg">Create an account</x-ui.button>
                        <x-ui.button href="{{ route('sign-in') }}" variant="secondary" class="w-full" size="lg">I already have an account</x-ui.button>
                    </div>
                @elseif ($canAccept)
                    <form method="POST" action="{{ route('team-invitations.accept', ['token' => $token]) }}">
                        @csrf
                        <x-ui.button type="submit" class="w-full" size="lg">Accept invitation</x-ui.button>
                    </form>
                @else
                    <x-feedback.alert tone="warning" title="Signed in with a different email">
                        This invitation is for {{ $invitation->email }}, but you are signed in as {{ $user->email }}.
                        Sign out, then open the link from the email again.
                    </x-feedback.alert>
                    <form method="POST" action="{{ route('sign-out') }}">
                        @csrf
                        <x-ui.button type="submit" variant="secondary" class="w-full" size="lg">Sign out</x-ui.button>
                    </form>
                @endif

                @include('pages.partials.legal-footer-links')
            </div>
        </x-layout.content-container>
    </div>
@endsection

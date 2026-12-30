@extends('layouts.guest')

@section('title', 'Forgot password · '.\App\Support\Brand::productName())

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
                        <h1 class="text-page-title">Forgot your password?</h1>
                        <p class="text-body text-muted">
                            Enter your account email and we will send you a link to choose a new password.
                        </p>
                    </div>
                </div>

                @if (session('reset_link_requested'))
                    <x-feedback.alert tone="success" title="Check your email">
                        {{ session('reset_link_requested') }}
                    </x-feedback.alert>
                @endif

                @if ($errors->any())
                    <x-feedback.alert tone="danger" title="Could not send the link">
                        {{ $errors->first() }}
                    </x-feedback.alert>
                @endif

                <form method="POST" action="{{ route('password.email') }}" class="space-y-4" novalidate>
                    @csrf

                    <x-forms.form-field
                        label="Email"
                        htmlFor="email"
                        required
                        :error="$errors->first('email')"
                    >
                        <x-forms.input
                            id="email"
                            name="email"
                            type="email"
                            autocomplete="username"
                            required
                            autofocus
                            value="{{ old('email') }}"
                            :invalid="$errors->has('email')"
                            placeholder="you@example.com"
                        />
                    </x-forms.form-field>

                    <x-ui.button type="submit" variant="primary" class="w-full" size="lg">
                        Send reset link
                    </x-ui.button>
                </form>

                <p class="text-center text-helper">
                    <a href="{{ route('sign-in') }}" class="font-medium text-primary-700 hover:underline">
                        Back to sign in
                    </a>
                </p>

                @include('pages.partials.legal-footer-links')
            </div>
        </x-layout.content-container>
    </div>
@endsection

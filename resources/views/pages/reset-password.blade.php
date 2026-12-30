@extends('layouts.guest')

@section('title', 'Choose a new password · '.\App\Support\Brand::productName())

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
                        <h1 class="text-page-title">Choose a new password</h1>
                        <p class="text-body text-muted">
                            Changing your password signs you out on all devices.
                        </p>
                    </div>
                </div>

                @if ($errors->any())
                    <x-feedback.alert tone="danger" title="Could not change password">
                        {{ $errors->first() }}
                    </x-feedback.alert>
                @endif

                <form method="POST" action="{{ route('password.update') }}" class="space-y-4" novalidate>
                    @csrf
                    <input type="hidden" name="token" value="{{ $token }}">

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
                            value="{{ old('email', $email) }}"
                            :invalid="$errors->has('email')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field
                        label="New password"
                        htmlFor="password"
                        required
                        :error="$errors->first('password')"
                    >
                        <x-forms.input
                            id="password"
                            name="password"
                            type="password"
                            autocomplete="new-password"
                            required
                            autofocus
                            :invalid="$errors->has('password')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field
                        label="Confirm new password"
                        htmlFor="password_confirmation"
                        required
                        :error="$errors->first('password_confirmation')"
                    >
                        <x-forms.input
                            id="password_confirmation"
                            name="password_confirmation"
                            type="password"
                            autocomplete="new-password"
                            required
                            :invalid="$errors->has('password_confirmation')"
                        />
                    </x-forms.form-field>

                    <x-ui.button type="submit" variant="primary" class="w-full" size="lg">
                        Change password
                    </x-ui.button>
                </form>

                <p class="text-center text-helper">
                    Link not working?
                    <a href="{{ route('password.request') }}" class="font-medium text-primary-700 hover:underline">
                        Request a new one
                    </a>
                </p>

                @include('pages.partials.legal-footer-links')
            </div>
        </x-layout.content-container>
    </div>
@endsection

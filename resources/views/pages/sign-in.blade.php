@extends('layouts.guest')

@section('title', 'Tenant Owner sign in · '.\App\Support\Brand::productName())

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
                        <h1 class="text-page-title">Tenant Owner sign in</h1>
                        <p class="text-body text-muted">
                            Access your {{ \App\Support\Brand::productName() }} business workspace. Tenant access is resolved from your membership, not from browser-supplied business IDs.
                        </p>
                    </div>
                </div>

                @if ($errors->any())
                    <x-feedback.alert tone="danger" title="Sign in failed">
                        {{ $errors->first() }}
                    </x-feedback.alert>
                @endif

                <form method="POST" action="{{ route('sign-in.store') }}" class="space-y-4" novalidate>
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

                    <x-forms.form-field
                        label="Password"
                        htmlFor="password"
                        required
                        :error="$errors->first('password')"
                    >
                        <x-forms.input
                            id="password"
                            name="password"
                            type="password"
                            autocomplete="current-password"
                            required
                            :invalid="$errors->has('password')"
                        />
                    </x-forms.form-field>

                    <p class="text-right text-helper">
                        <a href="{{ route('password.request') }}" class="font-medium text-primary-700 hover:underline">
                            Forgot password?
                        </a>
                    </p>

                    <x-ui.button type="submit" variant="primary" class="w-full" size="lg">
                        Sign in to workspace
                    </x-ui.button>
                </form>

                <p class="text-center text-helper">
                    New to {{ \App\Support\Brand::productName() }}?
                    <a href="{{ route('register') }}" class="font-medium text-primary-700 hover:underline">
                        Create an account
                    </a>
                </p>

                <p class="text-center text-helper">
                    Platform operator?
                    <a href="{{ route('admin.sign-in') }}" class="font-medium text-primary-700 hover:underline">
                        System Admin sign in
                    </a>
                </p>

                @include('pages.partials.legal-footer-links')
            </div>
        </x-layout.content-container>
    </div>
@endsection

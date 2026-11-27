@extends('layouts.guest')

@section('title', 'System Admin sign in · '.config('app.name', 'Sellora'))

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
                        <span class="shell-brand-mark h-10 w-10 text-base">S</span>
                    </div>
                    <div class="space-y-1">
                        <p class="text-xs font-semibold tracking-wider text-muted uppercase">FeederDigital</p>
                        <h1 class="text-page-title">System Admin sign in</h1>
                        <p class="text-body text-muted">
                            Platform administration for Sellora operators. This is not a business workspace login.
                        </p>
                    </div>
                </div>

                @if ($errors->any())
                    <x-feedback.alert tone="danger" title="Sign in failed">
                        {{ $errors->first() }}
                    </x-feedback.alert>
                @endif

                <form method="POST" action="{{ route('admin.sign-in.store') }}" class="space-y-4" novalidate>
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
                            placeholder="admin@example.com"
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

                    <x-ui.button type="submit" variant="primary" class="w-full" size="lg">
                        Sign in to System Admin
                    </x-ui.button>
                </form>

                <p class="text-center text-helper">
                    Looking for a business workspace?
                    <a href="{{ route('sign-in') }}" class="font-medium text-primary-700 hover:underline">
                        Tenant Owner sign in
                    </a>
                </p>
            </div>
        </x-layout.content-container>
    </div>
@endsection

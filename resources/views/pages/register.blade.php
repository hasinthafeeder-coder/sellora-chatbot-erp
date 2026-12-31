@extends('layouts.guest')

@section('title', 'Create account · '.\App\Support\Brand::productName())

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
                        <h1 class="text-page-title">Create your {{ \App\Support\Brand::productName() }} account</h1>
                        <p class="text-body text-muted">
                            Sign up for a tenant workspace account. After signup you will create or join a business — {{ \App\Support\Brand::productName() }} never invents a tenant for you.
                        </p>
                        @if (! empty($billingIntent))
                            <p class="text-helper">
                                Selected intent: <span class="font-medium text-foreground">{{ $billingIntent }}</span> (prices are never taken from the browser).
                            </p>
                        @endif
                    </div>
                </div>

                @if ($errors->any())
                    <x-feedback.alert tone="danger" title="Could not create account">
                        {{ $errors->first() }}
                    </x-feedback.alert>
                @endif

                <form method="POST" action="{{ route('register.store') }}" class="space-y-4" novalidate>
                    @csrf
                    @if (! empty($billingIntent))
                        <input type="hidden" name="intent" value="{{ $billingIntent }}">
                    @endif

                    <x-forms.form-field
                        label="Full name"
                        htmlFor="name"
                        required
                        :error="$errors->first('name')"
                    >
                        <x-forms.input
                            id="name"
                            name="name"
                            type="text"
                            autocomplete="name"
                            required
                            autofocus
                            value="{{ old('name') }}"
                            :invalid="$errors->has('name')"
                            placeholder="Your name"
                        />
                    </x-forms.form-field>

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
                            value="{{ old('email', $invitedEmail) }}"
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
                            autocomplete="new-password"
                            required
                            :invalid="$errors->has('password')"
                        />
                    </x-forms.form-field>

                    <x-forms.form-field
                        label="Confirm password"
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
                        Create account
                    </x-ui.button>
                </form>

                <p class="text-center text-helper">
                    Already have an account?
                    <a href="{{ route('sign-in') }}" class="font-medium text-primary-700 hover:underline">
                        Tenant Owner sign in
                    </a>
                </p>

                <p class="text-center text-helper">
                    By creating an account you agree to the
                    <a href="{{ route('terms-of-service') }}" class="font-medium text-primary-700 hover:underline">Terms of Service</a>
                    and
                    <a href="{{ route('privacy-policy') }}" class="font-medium text-primary-700 hover:underline">Privacy Policy</a>.
                </p>
            </div>
        </x-layout.content-container>
    </div>
@endsection

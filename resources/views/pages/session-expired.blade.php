@extends('layouts.guest')

@section('title', 'Session expired · '.\App\Support\Brand::productName())

@section('content')
    <x-layout.content-container narrow class="flex min-h-screen items-center">
        <div class="w-full">
            <x-layout.page-header
                title="Session expired"
                description="Your session is no longer valid. Sign in again to continue."
            />
            <x-feedback.error-state
                title="Session expired"
                message="For security, continue only after authenticating again. No credentials are accepted on this placeholder screen."
                action-label="Go to sign in"
                :action-href="route('sign-in')"
            />

            <div class="mt-8">
                @include('pages.partials.legal-footer-links')
            </div>
        </div>
    </x-layout.content-container>
@endsection

@extends('layouts.guest')

@section('title', 'Session expired · '.config('app.name', 'Sellora'))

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
        </div>
    </x-layout.content-container>
@endsection

@extends('layouts.guest')

@section('title', 'Session expired · '.config('app.name', 'Sellora'))

@section('content')
    <x-layout.content-container narrow class="flex min-h-screen items-center">
        <x-feedback.error-state
            title="Session expired"
            message="Your session has expired or the form token is no longer valid. Refresh the page and try again."
            action-label="Go to sign in"
            :action-href="route('sign-in')"
        />
    </x-layout.content-container>
@endsection

@extends('layouts.guest')

@section('title', 'Page not found · '.config('app.name', 'Sellora'))

@section('content')
    <x-layout.content-container narrow class="flex min-h-screen items-center">
        <x-feedback.error-state
            title="Page not found"
            message="The page you requested does not exist or is no longer available."
            action-label="Back to dashboard"
            :action-href="route('dashboard')"
        />
    </x-layout.content-container>
@endsection

@extends('layouts.guest')

@section('title', 'Too many requests · '.config('app.name', 'Sellora'))

@section('content')
    <x-layout.content-container narrow class="flex min-h-screen items-center">
        <x-feedback.error-state
            title="Too many requests"
            message="You have made too many requests. Please wait a moment and try again."
            action-label="Back to dashboard"
            :action-href="route('dashboard')"
        />
    </x-layout.content-container>
@endsection

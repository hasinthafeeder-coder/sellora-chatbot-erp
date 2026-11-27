@extends('layouts.guest')

@section('title', 'Something went wrong · '.config('app.name', 'Sellora'))

@section('content')
    <x-layout.content-container narrow class="flex min-h-screen items-center">
        <x-feedback.error-state
            title="Something went wrong"
            message="An unexpected error occurred. Please try again later."
            action-label="Back to dashboard"
            :action-href="route('dashboard')"
        />
    </x-layout.content-container>
@endsection

@extends('layouts.guest')

@section('title', 'Access denied · '.config('app.name', 'Sellora'))

@section('content')
    <x-layout.content-container narrow class="flex min-h-screen items-center">
        <x-feedback.error-state
            title="Access denied"
            message="You do not have permission to access this resource."
            action-label="Back to dashboard"
            :action-href="route('dashboard')"
        />
    </x-layout.content-container>
@endsection

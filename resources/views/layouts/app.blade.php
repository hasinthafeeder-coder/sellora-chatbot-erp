{{--
    Document shell for @extends('layouts.app') usage (e.g. rare legacy pages).
    Authenticated workspace pages should prefer <x-layout.app>.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        @isset($workspaceBusinessId)
            <meta name="sellora-business-id" content="{{ $workspaceBusinessId }}">
        @endisset
        <title>@yield('title', config('app.name', 'Sellora'))</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <style>[x-cloak]{display:none!important}</style>
    </head>
    <body class="min-h-screen bg-background antialiased">
        @yield('body')
        @include('layouts.partials.flash')
    </body>
</html>

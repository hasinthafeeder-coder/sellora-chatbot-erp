@props([
    'title' => null,
])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>{{ $title ? $title.' · '.config('app.name', 'Sellora') : config('app.name', 'Sellora') }}</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <style>[x-cloak]{display:none!important}</style>
    </head>
    <body class="min-h-screen bg-background antialiased">
        <header class="border-b border-border bg-surface shadow-sm">
            <div class="mx-auto flex max-w-5xl items-center justify-between gap-4 px-4 py-4 sm:px-6">
                <div class="flex min-w-0 items-center gap-3">
                    <span class="shell-brand-mark" aria-hidden="true">S</span>
                    <div class="min-w-0">
                        <p class="text-xs font-semibold tracking-wider text-muted uppercase">FeederDigital</p>
                        <p class="truncate text-sm font-semibold text-foreground">Sellora System Administration</p>
                    </div>
                </div>
                <form method="POST" action="{{ route('sign-out') }}">
                    @csrf
                    <x-ui.button type="submit" variant="secondary" size="sm">
                        Sign out
                    </x-ui.button>
                </form>
            </div>
        </header>

        <main class="mx-auto max-w-5xl px-4 py-8 sm:px-6">
            {{ $slot }}
        </main>

        @include('layouts.partials.flash')
    </body>
</html>

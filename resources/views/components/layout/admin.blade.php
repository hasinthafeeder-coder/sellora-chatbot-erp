@props([
    'title' => null,
])

<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>{{ $title ? $title.' · '.\App\Support\Brand::productName() : \App\Support\Brand::productName() }}</title>
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <style>[x-cloak]{display:none!important}</style>
    </head>
    <body
        class="min-h-screen bg-background antialiased"
        x-data="appShell('sellora.adminSidebarCollapsed')"
        x-on:keydown.window="onShellKeydown($event)"
    >
        <div class="flex min-h-screen bg-background">
            {{-- Desktop sidebar — same shell tokens as tenant workspace --}}
            <div class="hidden lg:sticky lg:top-0 lg:flex lg:h-screen lg:shrink-0 lg:shadow-sm">
                <x-layout.admin-sidebar collapsible />
            </div>

            {{-- Mobile drawer --}}
            <div
                x-show="mobileOpen"
                x-cloak
                class="fixed inset-0 z-50 lg:hidden"
                x-transition.opacity
            >
                <button
                    type="button"
                    aria-label="Close navigation"
                    class="absolute inset-0 bg-secondary-900/45 backdrop-blur-[1px]"
                    x-on:click="closeMobile()"
                ></button>
                <div
                    x-ref="mobileDrawer"
                    role="dialog"
                    aria-modal="true"
                    aria-label="System administration navigation"
                    class="relative z-10 h-full w-[min(100%,var(--sellora-sidebar-width))] shadow-lg"
                    x-on:click.stop
                >
                    <x-layout.admin-sidebar mobile />
                </div>
            </div>

            <div class="flex min-w-0 flex-1 flex-col">
                <x-layout.admin-top-bar class="sticky top-0 z-30" />
                <main class="min-w-0 flex-1">
                    <x-layout.content-container>
                        {{ $slot }}
                    </x-layout.content-container>
                </main>
            </div>
        </div>

        @include('layouts.partials.flash')
    </body>
</html>

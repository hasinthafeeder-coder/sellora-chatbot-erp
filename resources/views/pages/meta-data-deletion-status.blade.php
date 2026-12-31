@extends('layouts.guest')

@section('title', 'Data deletion status · '.\App\Support\Brand::productName())
@section('meta_description', 'Status of a Meta data deletion request for BizBot by FeederGlobal.')

@section('content')
    <div class="relative min-h-screen overflow-hidden bg-background">
        <div
            class="pointer-events-none absolute inset-0 bg-[radial-gradient(ellipse_at_top,_var(--sellora-primary-50),_transparent_55%)]"
            aria-hidden="true"
        ></div>

        <x-layout.content-container narrow class="relative py-10 sm:py-12">
            <div class="mb-8 flex flex-wrap items-center justify-between gap-4">
                <div class="flex items-center gap-3">
                    <span class="shell-brand-mark h-10 w-10 text-base" aria-hidden="true">{{ \App\Support\Brand::markLetter() }}</span>
                    <div>
                        <p class="text-sm font-semibold tracking-tight text-foreground">
                            {{ \App\Support\Brand::productName() }}
                        </p>
                        <p class="text-helper">by {{ \App\Support\Brand::operatorName() }}</p>
                    </div>
                </div>
            </div>

            <article class="auth-panel space-y-6" aria-labelledby="deletion-status-title">
                <header class="space-y-3 border-b border-border pb-6">
                    <h1 id="deletion-status-title" class="text-page-title">Data deletion request status</h1>
                    <p class="text-body text-muted">
                        This page reports the status of a Meta data deletion request for
                        {{ \App\Support\Brand::productName() }}.
                    </p>
                </header>

                <dl class="space-y-3 text-body">
                    <div>
                        <dt class="text-label">Confirmation code</dt>
                        <dd class="font-medium text-foreground" data-testid="deletion-confirmation-code">{{ $deletion->confirmation_code }}</dd>
                    </div>
                    <div>
                        <dt class="text-label">Status</dt>
                        <dd class="font-medium text-foreground">{{ ucfirst($deletion->status) }}</dd>
                    </div>
                    @if ($deletion->completed_at)
                        <div>
                            <dt class="text-label">Completed</dt>
                            <dd>{{ $deletion->completed_at->timezone(config('app.timezone'))->toDayDateTimeString() }}</dd>
                        </div>
                    @endif
                </dl>

                <section class="space-y-3" aria-labelledby="deletion-detail-heading">
                    <h2 id="deletion-detail-heading" class="text-section-heading">What this request covered</h2>
                    <p class="text-body">{{ $deletion->status_detail }}</p>
                    <p class="text-body">
                        Facebook Login tokens and related connection credentials are removed when a matching
                        Meta user is found. Conversation history, orders, customers, and billing records stay
                        with the business workspace so historical transactions remain understandable. Those
                        records can be reviewed through the deletion process in the
                        <a href="{{ route('privacy-policy') }}" class="font-medium text-primary-700 hover:underline">Privacy Policy</a>.
                    </p>
                </section>
            </article>

            <div class="mt-8">
                @include('pages.partials.legal-footer-links')
            </div>
        </x-layout.content-container>
    </div>
@endsection

@extends('layouts.marketing')

@section('title', \App\Support\Brand::pageTitle('Enquiry received'))

@section('content')
    <header class="mkt-nav">
        <div class="mkt-container flex items-center justify-between gap-4 py-3.5">
            <a href="{{ route('home') }}" class="flex items-center gap-3" aria-label="{{ $brandName }} home">
                <span class="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-[color:var(--mkt-accent)] text-base font-bold text-white">
                    {{ \App\Support\Brand::markLetter() }}
                </span>
                <span class="block text-[0.95rem] font-semibold tracking-tight text-[color:var(--mkt-ink)]">{{ $brandName }}</span>
            </a>
        </div>
    </header>

    <main class="mkt-section">
        <div class="mkt-container max-w-2xl text-center">
            <p class="mkt-eyebrow justify-center">Enquiry received</p>
            <h1 class="mkt-h2 mt-4">Thank you — we'll be in touch.</h1>
            <p class="mkt-lead mx-auto mt-5">
                @if ($duplicate)
                    We already have a recent enquiry from you for this plan, so we haven't created a new one.
                @else
                    Your enquiry has been recorded.
                @endif
                Our team will contact you with bank transfer details. Your subscription is activated only after we manually verify the payment.
            </p>
            <p class="mt-8 text-sm text-[color:var(--mkt-muted)]">Your enquiry reference</p>
            <p class="mt-1 text-2xl font-bold tracking-wider text-[color:var(--mkt-ink)]">{{ $reference }}</p>
            <p class="mt-6 text-sm text-[color:var(--mkt-muted)]">
                Please quote this reference in any bank transfer description or message to our team.
                @if ($contactEmail)
                    Contact: <a href="mailto:{{ $contactEmail }}" class="font-semibold text-[color:var(--mkt-accent)] hover:underline">{{ $contactEmail }}</a>
                @endif
            </p>
            <div class="mt-10 flex flex-wrap justify-center gap-3">
                <a href="{{ route('home') }}" class="mkt-btn mkt-btn-secondary">Back to home</a>
                @auth
                    <a href="{{ route('billing.usage') }}" class="mkt-btn mkt-btn-primary">Go to billing</a>
                @endauth
            </div>
        </div>
    </main>
@endsection

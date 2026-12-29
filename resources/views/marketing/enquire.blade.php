@extends('layouts.marketing')

@section('title', \App\Support\Brand::pageTitle('Enquire about a plan'))
@section('canonical', route('subscription-enquiries.create'))

@php
    $fieldClass = 'mt-2 block w-full rounded-xl border border-[color:var(--mkt-line)] bg-white px-4 py-3 text-[0.975rem] text-[color:var(--mkt-ink)] focus:border-[color:var(--mkt-accent)] focus:outline-none';
    $labelClass = 'block text-sm font-semibold text-[color:var(--mkt-ink)]';
    $errorClass = 'mt-1.5 text-sm text-red-600';
@endphp

@section('content')
    <header class="mkt-nav">
        <div class="mkt-container flex items-center justify-between gap-4 py-3.5">
            <a href="{{ route('home') }}" class="flex items-center gap-3" aria-label="{{ $brandName }} home">
                <span class="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-[color:var(--mkt-accent)] text-base font-bold text-white">
                    {{ \App\Support\Brand::markLetter() }}
                </span>
                <span class="block text-[0.95rem] font-semibold tracking-tight text-[color:var(--mkt-ink)]">{{ $brandName }}</span>
            </a>
            <a href="{{ route('home') }}#pricing" class="mkt-nav-link">Back to pricing</a>
        </div>
    </header>

    <main class="mkt-section">
        <div class="mkt-container grid max-w-5xl gap-10 lg:grid-cols-[0.8fr_1.2fr]">
            <div>
                <p class="mkt-eyebrow">Plan enquiry</p>
                <h1 class="mkt-h2 mt-4">Enquire about this plan</h1>
                <p class="mkt-lead mt-5">
                    Tell us about your business. Our team will contact you, share bank transfer details,
                    and activate your subscription after we manually verify the payment.
                </p>
                <ul class="mt-8 space-y-3 text-[0.975rem] text-[color:var(--mkt-muted)]">
                    <li>No online card payment is taken on this page.</li>
                    <li>Submitting an enquiry does not activate a subscription or add AI credits.</li>
                    <li>Only transfer to the bank details our team sends you directly.</li>
                </ul>
                @if ($contactEmail)
                    <p class="mt-6 text-sm text-[color:var(--mkt-muted)]">
                        Prefer email? <a href="mailto:{{ $contactEmail }}" class="font-semibold text-[color:var(--mkt-accent)] hover:underline">{{ $contactEmail }}</a>
                    </p>
                @endif
            </div>

            <form method="post" action="{{ route('subscription-enquiries.store') }}" class="mkt-card space-y-5 rounded-[1.5rem] border border-[color:var(--mkt-line)] bg-white p-6 sm:p-8" novalidate>
                @csrf

                @if ($invalidPlanRequested)
                    <p class="rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-800" role="status">
                        The requested plan is not available. Please choose one of the plans below.
                    </p>
                @endif

                @if ($errors->any())
                    <p class="rounded-xl border border-red-300 bg-red-50 px-4 py-3 text-sm text-red-700" role="alert">
                        Please correct the highlighted fields and try again.
                    </p>
                @endif

                <div>
                    <label for="plan_code" class="{{ $labelClass }}">Plan</label>
                    <select id="plan_code" name="plan_code" required class="{{ $fieldClass }}">
                        @foreach ($plans as $plan)
                            <option value="{{ $plan['plan_code'] }}" @selected($selectedPlanCode === $plan['plan_code'])>
                                {{ $plan['product_name'] }} — {{ $plan['display_amount'] }} {{ $plan['currency'] }} / {{ $plan['interval_label'] }}
                            </option>
                        @endforeach
                    </select>
                    @error('plan_code') <p class="{{ $errorClass }}">{{ $message }}</p> @enderror
                </div>

                <div class="grid gap-5 sm:grid-cols-2">
                    <div>
                        <label for="full_name" class="{{ $labelClass }}">Full name</label>
                        <input id="full_name" name="full_name" type="text" required maxlength="120" autocomplete="name"
                            value="{{ old('full_name', $prefill['full_name']) }}" class="{{ $fieldClass }}">
                        @error('full_name') <p class="{{ $errorClass }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="business_name" class="{{ $labelClass }}">Business name</label>
                        <input id="business_name" name="business_name" type="text" required maxlength="160" autocomplete="organization"
                            value="{{ old('business_name', $prefill['business_name']) }}" class="{{ $fieldClass }}">
                        @error('business_name') <p class="{{ $errorClass }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="email" class="{{ $labelClass }}">Email</label>
                        <input id="email" name="email" type="email" required maxlength="191" autocomplete="email"
                            value="{{ old('email', $prefill['email']) }}" class="{{ $fieldClass }}">
                        @error('email') <p class="{{ $errorClass }}">{{ $message }}</p> @enderror
                    </div>
                    <div>
                        <label for="contact_number" class="{{ $labelClass }}">WhatsApp / contact number</label>
                        <input id="contact_number" name="contact_number" type="tel" required maxlength="40" autocomplete="tel"
                            value="{{ old('contact_number') }}" class="{{ $fieldClass }}">
                        @error('contact_number') <p class="{{ $errorClass }}">{{ $message }}</p> @enderror
                    </div>
                </div>

                <div>
                    <label for="estimated_requirements" class="{{ $labelClass }}">Estimated requirements <span class="font-normal text-[color:var(--mkt-muted)]">(optional)</span></label>
                    <textarea id="estimated_requirements" name="estimated_requirements" rows="3" maxlength="2000"
                        placeholder="For example: channels you use, monthly conversations, number of products"
                        class="{{ $fieldClass }}">{{ old('estimated_requirements') }}</textarea>
                    @error('estimated_requirements') <p class="{{ $errorClass }}">{{ $message }}</p> @enderror
                </div>

                <div>
                    <label for="message" class="{{ $labelClass }}">Message <span class="font-normal text-[color:var(--mkt-muted)]">(optional)</span></label>
                    <textarea id="message" name="message" rows="3" maxlength="2000" class="{{ $fieldClass }}">{{ old('message') }}</textarea>
                    @error('message') <p class="{{ $errorClass }}">{{ $message }}</p> @enderror
                </div>

                <div class="hidden" aria-hidden="true">
                    <label for="website">Website</label>
                    <input id="website" name="website" type="text" tabindex="-1" autocomplete="off">
                </div>
                @error('website') <p class="{{ $errorClass }}">{{ $message }}</p> @enderror

                <button type="submit" class="mkt-btn mkt-btn-primary w-full">Send enquiry</button>
            </form>
        </div>
    </main>
@endsection

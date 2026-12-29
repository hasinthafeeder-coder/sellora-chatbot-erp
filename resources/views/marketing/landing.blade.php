@extends('layouts.marketing')

@section('title', \App\Support\Brand::pageTitle('AI-assisted sales workspace'))
@section('meta_description', $description)
@section('og_title', $attribution)
@section('canonical', route('home'))

@php
    $primaryCta = auth()->check() ? route('dashboard') : route('register', ['intent' => 'subscribe']);
    $paymentMode = $paymentMode ?? 'bank_transfer';
    $enquiryCta = route('subscription-enquiries.create', ['plan' => $subscription['plan_code']]);
    $pricingCta = match (true) {
        $paymentMode === 'payhere', $paymentMode === 'stripe' => auth()->check() ? route('billing.usage') : route('register', ['intent' => 'subscribe']),
        $subscriptionEnquiryMode => $enquiryCta,
        default => auth()->check() ? route('billing.usage') : route('register', ['intent' => 'subscribe']),
    };
    $priceAvailable = ($subscription['display_amount'] ?? '') !== '';
    $topUpCta = auth()->check()
        ? ($creditTopUpAvailable ? route('billing.top-up') : route('billing.usage'))
        : route('register', ['intent' => $creditTopUpAvailable ? 'top_up' : 'subscribe']);

    $featureMap = collect($features)->keyBy('id');
    $featureIcons = [
        'ai-conversations' => 'sparkles',
        'languages' => 'message-square',
        'catalog' => 'package',
        'media' => 'inbox',
        'orders' => 'shopping-bag',
        'inventory' => 'boxes',
        'crm' => 'users',
        'delivery-fees' => 'truck',
        'follow-ups' => 'bell',
        'reports' => 'bar-chart-3',
        'attribution' => 'trending-up',
        'commerce' => 'shopping-cart',
        'couriers' => 'truck',
        'credits' => 'wallet',
    ];

    $bentoOrder = [
        'ai-conversations' => 'lg',
        'catalog' => 'md',
        'orders' => 'md',
        'media' => 'sm',
        'inventory' => 'sm',
        'crm' => 'sm',
        'delivery-fees' => 'sm',
        'follow-ups' => 'sm',
        'reports' => 'sm',
        'attribution' => 'narrow',
        'commerce' => 'wide',
        'credits' => 'md',
        'languages' => 'sm',
    ];
@endphp

@section('content')
    @if ($announcement)
        <div class="border-b border-[color:var(--mkt-line)] bg-[color:var(--mkt-surface)]" role="status">
            <div class="mkt-container flex items-start justify-center gap-2 px-1 py-2.5 text-center text-[13px] leading-5 text-[color:var(--mkt-muted)] sm:items-center sm:text-sm sm:leading-6">
                <span class="mt-1.5 inline-block h-1.5 w-1.5 shrink-0 rounded-full bg-[color:var(--mkt-mint)] sm:mt-0" aria-hidden="true"></span>
                <span>{{ $announcement }}</span>
            </div>
        </div>
    @endif

    {{-- Section A: Navigation --}}
    <header class="mkt-nav">
        <div class="mkt-container flex items-center justify-between gap-4 py-3.5">
            <a href="{{ route('home') }}" class="flex items-center gap-3" aria-label="{{ $brandName }} home">
                <span class="inline-flex h-10 w-10 items-center justify-center rounded-xl bg-[color:var(--mkt-accent)] text-base font-bold text-white shadow-[0_8px_20px_-10px_rgba(79,70,229,0.8)]">
                    {{ \App\Support\Brand::markLetter() }}
                </span>
                <span class="leading-tight">
                    <span class="block text-[0.95rem] font-semibold tracking-tight text-[color:var(--mkt-ink)]">{{ $brandName }}</span>
                    <span class="block text-xs text-[color:var(--mkt-muted)]">by {{ \App\Support\Brand::operatorName() }}</span>
                </span>
            </a>

            <nav class="hidden items-center gap-7 lg:flex" aria-label="Primary">
                <a href="#product" class="mkt-nav-link">Product</a>
                <a href="#features" class="mkt-nav-link">Features</a>
                <a href="#integrations" class="mkt-nav-link">Integrations</a>
                <a href="#pricing" class="mkt-nav-link">Pricing</a>
                <a href="#faq" class="mkt-nav-link">FAQ</a>
            </nav>

            <div class="hidden items-center gap-3 lg:flex">
                @auth
                    <a href="{{ route('dashboard') }}" class="mkt-nav-link">Dashboard</a>
                    <a href="{{ route('dashboard') }}" class="mkt-btn mkt-btn-primary !min-h-10 !px-4 !text-sm">Open workspace</a>
                @else
                    <a href="{{ route('sign-in') }}" class="mkt-nav-link">Log in</a>
                    <a href="{{ route('register', ['intent' => 'subscribe']) }}" class="mkt-btn mkt-btn-primary !min-h-10 !px-4 !text-sm">Get Started</a>
                @endauth
            </div>

            <button
                type="button"
                class="inline-flex h-10 w-10 items-center justify-center rounded-xl border border-[color:var(--mkt-line)] bg-white text-[color:var(--mkt-ink)] lg:hidden"
                x-on:click="mobileNav = !mobileNav"
                :aria-expanded="mobileNav.toString()"
                aria-controls="mobile-nav"
                aria-label="Toggle navigation"
            >
                <x-ui.icon name="menu" class="h-5 w-5" />
            </button>
        </div>

        <div
            id="mobile-nav"
            class="border-t border-[color:var(--mkt-line)] bg-[color:var(--mkt-surface)] lg:hidden"
            x-show="mobileNav"
            x-cloak
            x-transition.opacity.duration.150ms
        >
            <nav class="mkt-container flex flex-col gap-1 py-3" aria-label="Mobile">
                @foreach ([
                    ['#product', 'Product'],
                    ['#features', 'Features'],
                    ['#integrations', 'Integrations'],
                    ['#pricing', 'Pricing'],
                    ['#faq', 'FAQ'],
                ] as [$href, $label])
                    <a href="{{ $href }}" class="rounded-lg px-3 py-2.5 text-[0.975rem] font-medium text-[color:var(--mkt-ink)] hover:bg-[color:var(--mkt-bg-soft)]" x-on:click="mobileNav = false">{{ $label }}</a>
                @endforeach
                <div class="mt-2 flex flex-col gap-2 border-t border-[color:var(--mkt-line)] pt-3">
                    @auth
                        <a href="{{ route('dashboard') }}" class="mkt-btn mkt-btn-primary w-full">Open workspace</a>
                    @else
                        <a href="{{ route('sign-in') }}" class="mkt-btn mkt-btn-secondary w-full">Log in</a>
                        <a href="{{ route('register', ['intent' => 'subscribe']) }}" class="mkt-btn mkt-btn-primary w-full">Get Started</a>
                    @endauth
                </div>
            </nav>
        </div>
    </header>

    <main>
        {{-- Section B: Hero --}}
        <section class="relative overflow-hidden pt-10 pb-14 sm:pt-14 sm:pb-20 lg:pt-16 lg:pb-24" aria-labelledby="hero-heading">
            <div class="pointer-events-none absolute inset-x-0 top-0 h-[34rem] bg-[radial-gradient(ellipse_at_top,_rgba(79,70,229,0.09),_transparent_60%)]" aria-hidden="true"></div>

            <div class="mkt-container relative grid items-center gap-10 lg:grid-cols-[minmax(0,0.95fr)_minmax(0,1.2fr)] lg:gap-10 xl:gap-12">
                <div class="mkt-fade max-w-xl lg:max-w-none">
                    <p class="mkt-eyebrow">AI-powered sales workspace</p>
                    <h1 id="hero-heading" class="mkt-h1 mt-5">
                        Your next customer is already <span class="mkt-accent-text">messaging you.</span>
                    </h1>
                    <p class="mkt-lead mt-6">
                        Turn customer conversations into product discoveries, orders, and repeat sales. BizBot brings your messaging channels and sales workflows together in one intelligent workspace.
                    </p>
                    <div class="mt-8 flex flex-wrap items-center gap-3">
                        <a href="{{ $primaryCta }}" class="mkt-btn mkt-btn-primary">
                            {{ auth()->check() ? 'Open workspace' : 'Start for your business' }}
                        </a>
                        <a href="#product" class="mkt-btn mkt-btn-secondary">Explore the platform</a>
                    </div>
                    <p class="mt-5 text-sm leading-6 text-[color:var(--mkt-muted)]">
                        Create your workspace in minutes. Payment is only required when you choose a paid plan.
                    </p>
                </div>

                {{-- Large product visualization --}}
                <div class="mkt-fade-delay mkt-preview p-3 sm:p-4" aria-label="Simulated product preview of BizBot conversation workspace">
                    <div class="mkt-preview-glow" aria-hidden="true"></div>
                    <div class="mkt-preview-glow-2" aria-hidden="true"></div>

                    <div class="relative mb-3 flex items-center justify-between gap-3 px-1">
                        <div class="flex items-center gap-2">
                            <span class="inline-flex h-2.5 w-2.5 rounded-full bg-[#F87171]"></span>
                            <span class="inline-flex h-2.5 w-2.5 rounded-full bg-[#FBBF24]"></span>
                            <span class="inline-flex h-2.5 w-2.5 rounded-full bg-[#34D399]"></span>
                            <span class="ml-2 text-xs font-medium text-slate-400">BizBot workspace</span>
                        </div>
                        <span class="rounded-full bg-white/5 px-2.5 py-1 text-[11px] font-medium text-slate-300 ring-1 ring-white/10">Simulated product preview</span>
                    </div>

                    <div class="relative grid gap-3 md:grid-cols-[0.78fr_1.22fr]">
                        {{-- Inbox --}}
                        <div class="hidden rounded-2xl bg-[color:var(--mkt-navy-2)]/80 p-3 ring-1 ring-[color:var(--mkt-navy-line)] sm:block">
                            <div class="mb-3 flex items-center justify-between">
                                <p class="text-xs font-semibold tracking-wide text-slate-300 uppercase">Inbox</p>
                                <span class="rounded-full bg-emerald-500/15 px-2 py-0.5 text-[10px] font-semibold text-emerald-300">3 open</span>
                            </div>
                            <ul class="space-y-2">
                                <li class="rounded-xl bg-indigo-500/15 p-2.5 ring-1 ring-indigo-400/25">
                                    <div class="flex items-center justify-between gap-2">
                                        <p class="truncate text-sm font-medium text-white">Nimesha Perera</p>
                                        <span class="text-[10px] text-slate-400">2m</span>
                                    </div>
                                    <p class="mt-1 truncate text-xs text-slate-300">Do you have the blue dress in M?</p>
                                </li>
                                <li class="rounded-xl p-2.5 hover:bg-white/5">
                                    <div class="flex items-center justify-between gap-2">
                                        <p class="truncate text-sm font-medium text-slate-200">Kasun Silva</p>
                                        <span class="text-[10px] text-slate-500">18m</span>
                                    </div>
                                    <p class="mt-1 truncate text-xs text-slate-400">Price for delivery to Kandy?</p>
                                </li>
                                <li class="rounded-xl p-2.5 hover:bg-white/5">
                                    <div class="flex items-center justify-between gap-2">
                                        <p class="truncate text-sm font-medium text-slate-200">Amaya Fernando</p>
                                        <span class="text-[10px] text-slate-500">1h</span>
                                    </div>
                                    <p class="mt-1 truncate text-xs text-slate-400">Can I see other colours?</p>
                                </li>
                            </ul>
                        </div>

                        {{-- Conversation + order --}}
                        <div class="rounded-2xl bg-[color:var(--mkt-navy-2)]/80 p-3 ring-1 ring-[color:var(--mkt-navy-line)] sm:p-4">
                            <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
                                <div>
                                    <p class="text-sm font-semibold text-white">Nimesha Perera</p>
                                    <p class="text-xs text-slate-400">WhatsApp · illustrative example</p>
                                </div>
                                <span class="rounded-full bg-indigo-500/20 px-2.5 py-1 text-[11px] font-semibold text-indigo-200">AI assisted</span>
                            </div>

                            <div class="space-y-3">
                                <div class="max-w-[88%] rounded-2xl rounded-tl-md bg-white/8 px-3.5 py-2.5 text-sm leading-6 text-slate-200">
                                    Do you have the blue dress in M?
                                </div>

                                <div class="ml-auto max-w-[92%] space-y-2">
                                    <div class="rounded-2xl rounded-tr-md bg-indigo-500/20 px-3.5 py-2.5 text-sm leading-6 text-slate-100 ring-1 ring-indigo-400/20">
                                        Yes — Medium is in stock. Here’s the matching product from your catalog.
                                    </div>
                                    <div class="overflow-hidden rounded-2xl bg-[#0A1324] ring-1 ring-white/10">
                                        <div class="flex gap-3 p-3">
                                            <div class="h-16 w-14 shrink-0 rounded-xl bg-gradient-to-br from-indigo-400/40 via-sky-400/20 to-emerald-400/30 ring-1 ring-white/10" aria-hidden="true"></div>
                                            <div class="min-w-0">
                                                <p class="truncate text-sm font-semibold text-white">Azure Midi Dress</p>
                                                <p class="mt-0.5 text-xs text-slate-400">Variant M · In stock</p>
                                                <p class="mt-2 text-sm font-semibold text-emerald-300">LKR 4,900.00</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                <div class="rounded-2xl bg-[#0A1324] p-3 ring-1 ring-white/10">
                                    <div class="flex items-center justify-between gap-2">
                                        <p class="text-xs font-semibold tracking-wide text-slate-300 uppercase">Order proposal</p>
                                        <span class="rounded-full bg-amber-500/15 px-2 py-0.5 text-[10px] font-semibold text-amber-200">Awaiting confirmation</span>
                                    </div>
                                    <div class="mt-3 flex items-end justify-between gap-3">
                                        <div>
                                            <p class="text-sm text-white">1 × Azure Midi Dress (M)</p>
                                            <p class="mt-1 text-xs text-slate-400">Delivery fee resolved by business rules</p>
                                        </div>
                                        <p class="text-sm font-semibold text-white">LKR 5,400.00</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="relative mt-3 grid gap-3 sm:grid-cols-3">
                        <div class="rounded-xl bg-white/5 px-3 py-2.5 ring-1 ring-white/10">
                            <p class="text-[11px] text-slate-400">Sales activity</p>
                            <p class="mt-1 text-sm font-semibold text-white">Proposal ready</p>
                        </div>
                        <div class="rounded-xl bg-white/5 px-3 py-2.5 ring-1 ring-white/10">
                            <p class="text-[11px] text-slate-400">Stock</p>
                            <p class="mt-1 text-sm font-semibold text-emerald-300">Available</p>
                        </div>
                        <div class="rounded-xl bg-white/5 px-3 py-2.5 ring-1 ring-white/10">
                            <p class="text-[11px] text-slate-400">Confirmation</p>
                            <p class="mt-1 text-sm font-semibold text-slate-200">Business member</p>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- Section C: Integration strip --}}
        <section class="border-y border-[color:var(--mkt-line)] bg-[color:var(--mkt-surface)]/80" aria-label="Supported platforms">
            <div class="mkt-container py-7">
                <p class="mb-4 text-center text-xs font-semibold tracking-[0.14em] text-[color:var(--mkt-muted)] uppercase">Works with the channels your customers already use</p>
                <div class="flex flex-wrap items-center justify-center gap-x-8 gap-y-3">
                    @foreach ($integrations as $integration)
                        <div class="flex items-center gap-2 text-sm">
                            <span class="font-semibold text-[color:var(--mkt-ink)]">{{ $integration['name'] }}</span>
                            <span class="mkt-chip !py-0.5 !text-[11px]">{{ $integration['status_label'] }}</span>
                        </div>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- Section D: Benefits --}}
        <section id="product" class="mkt-section">
            <div class="mkt-container">
                <div class="mx-auto max-w-3xl text-center">
                    <p class="mkt-eyebrow justify-center">Why BizBot</p>
                    <h2 class="mkt-h2 mt-4">Every conversation has the potential to become a sale.</h2>
                    <p class="mkt-lead mx-auto mt-5">
                        {{ $tagline }} Bring messaging, catalog, and order workflows into one place your team can run with confidence.
                    </p>
                </div>

                {{-- Benefit 1 --}}
                <div class="mt-16 grid items-center gap-10 lg:grid-cols-2 lg:gap-14">
                    <div>
                        <span class="mkt-chip mkt-chip-soft">01 · Conversations</span>
                        <h3 class="mkt-h2 mt-4 !text-[clamp(1.6rem,2.4vw,2.35rem)]">Respond with context.</h3>
                        <p class="mkt-body mt-4 max-w-md">
                            Manage supported messaging conversations and product questions in one business workflow — with AI assistance and clear room for human takeover.
                        </p>
                    </div>
                    <div class="mkt-card overflow-hidden p-4 sm:p-5">
                        <div class="rounded-2xl bg-[color:var(--mkt-bg)] p-4">
                            <div class="flex items-center gap-3">
                                <span class="inline-flex h-10 w-10 items-center justify-center rounded-full bg-[color:var(--mkt-accent-soft)] text-[color:var(--mkt-accent)]">
                                    <x-ui.icon name="message-square" class="h-5 w-5" />
                                </span>
                                <div>
                                    <p class="text-sm font-semibold text-[color:var(--mkt-ink)]">Unified inbox</p>
                                    <p class="text-xs text-[color:var(--mkt-muted)]">Channel messages stay tied to the business</p>
                                </div>
                            </div>
                            <div class="mt-4 space-y-2">
                                <div class="rounded-xl bg-white px-3 py-2.5 text-sm shadow-sm ring-1 ring-[color:var(--mkt-line)]">Customer asks about size and colour</div>
                                <div class="rounded-xl bg-[color:var(--mkt-accent)] px-3 py-2.5 text-sm font-medium text-white">BizBot replies with matching catalog context</div>
                                <div class="rounded-xl bg-white px-3 py-2.5 text-sm shadow-sm ring-1 ring-[color:var(--mkt-line)]">Team can step in when the conversation needs a person</div>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Benefit 2 --}}
                <div class="mt-20 grid items-center gap-10 lg:grid-cols-2 lg:gap-14">
                    <div class="order-2 lg:order-1">
                        <div class="overflow-hidden rounded-[1.5rem] bg-[color:var(--mkt-navy)] p-5 text-white shadow-[var(--mkt-shadow-lg)] sm:p-6">
                            <p class="text-xs font-semibold tracking-[0.14em] text-indigo-200 uppercase">From interest to order</p>
                            <div class="mt-5 space-y-3">
                                <div class="flex items-center justify-between rounded-xl bg-white/5 px-4 py-3 ring-1 ring-white/10">
                                    <span class="text-sm">Product discovered</span>
                                    <span class="text-emerald-300 text-xs font-semibold">Done</span>
                                </div>
                                <div class="flex items-center justify-between rounded-xl bg-white/5 px-4 py-3 ring-1 ring-white/10">
                                    <span class="text-sm">Order proposed</span>
                                    <span class="text-amber-200 text-xs font-semibold">In progress</span>
                                </div>
                                <div class="flex items-center justify-between rounded-xl bg-indigo-500/20 px-4 py-3 ring-1 ring-indigo-300/30">
                                    <span class="text-sm font-medium">Member confirms sale</span>
                                    <span class="text-indigo-100 text-xs font-semibold">Required</span>
                                </div>
                            </div>
                            <p class="mt-5 text-sm leading-6 text-slate-300">AI proposes. Authorized members confirm. Inventory moves through the inventory domain at fulfilment.</p>
                        </div>
                    </div>
                    <div class="order-1 lg:order-2">
                        <span class="mkt-chip mkt-chip-mint">02 · Orders</span>
                        <h3 class="mkt-h2 mt-4 !text-[clamp(1.6rem,2.4vw,2.35rem)]">Move from interest to order.</h3>
                        <p class="mkt-body mt-4 max-w-md">
                            Turn product discovery into structured order proposals and supported order lifecycles — without treating AI as the system of record for sales confirmation.
                        </p>
                    </div>
                </div>

                {{-- Benefit 3 --}}
                <div class="mt-20 overflow-hidden rounded-[1.75rem] border border-[color:var(--mkt-line)] bg-[linear-gradient(135deg,#FFFFFF_0%,#F4F6FF_55%,#F8F9F6_100%)] p-6 sm:p-8 lg:p-10">
                    <div class="grid gap-8 lg:grid-cols-[1.1fr_0.9fr] lg:items-center">
                        <div>
                            <span class="mkt-chip">03 · Insight</span>
                            <h3 class="mkt-h2 mt-4 !text-[clamp(1.6rem,2.4vw,2.35rem)]">Understand your business.</h3>
                            <p class="mkt-body mt-4 max-w-lg">
                                Use available reporting, customer history, and configured sales workflows to make better decisions — scoped to your active business membership.
                            </p>
                        </div>
                        <div class="grid grid-cols-2 gap-3">
                            <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-[color:var(--mkt-line)]">
                                <x-ui.icon name="bar-chart-3" class="h-5 w-5 text-[color:var(--mkt-accent)]" />
                                <p class="mt-3 text-sm font-semibold text-[color:var(--mkt-ink)]">Workspace reports</p>
                                <p class="mt-1 text-xs leading-5 text-[color:var(--mkt-muted)]">Sales activity you can export</p>
                            </div>
                            <div class="rounded-2xl bg-white p-4 shadow-sm ring-1 ring-[color:var(--mkt-line)]">
                                <x-ui.icon name="users" class="h-5 w-5 text-[color:var(--mkt-accent)]" />
                                <p class="mt-3 text-sm font-semibold text-[color:var(--mkt-ink)]">Customer history</p>
                                <p class="mt-1 text-xs leading-5 text-[color:var(--mkt-muted)]">Purchase context per customer</p>
                            </div>
                            <div class="col-span-2 rounded-2xl bg-[color:var(--mkt-navy)] p-4 text-white">
                                <div class="flex items-center justify-between">
                                    <p class="text-sm font-semibold">Illustrative weekly trend</p>
                                    <span class="text-xs text-slate-400">Not live data</span>
                                </div>
                                <div class="mt-4 flex h-16 items-end gap-2" aria-hidden="true">
                                    @foreach ([28, 42, 36, 58, 49, 70, 64] as $h)
                                        <div class="flex-1 rounded-t-md bg-indigo-400/80" style="height: {{ $h }}%"></div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        {{-- Section E: Feature bento --}}
        <section id="features" class="mkt-section border-t border-[color:var(--mkt-line)] bg-[color:var(--mkt-bg-soft)]/60">
            <div class="mkt-container">
                <div class="max-w-2xl">
                    <p class="mkt-eyebrow">Platform</p>
                    <h2 class="mkt-h2 mt-4">Everything your sales workflow needs.</h2>
                    <p class="mkt-lead mt-5">Bring conversations, products, orders, and customer history into a connected workspace.</p>
                </div>

                <div class="mkt-bento mt-12">
                    @foreach ($bentoOrder as $featureId => $span)
                        @php $feature = $featureMap->get($featureId); @endphp
                        @continue(! $feature)
                        <article class="mkt-card mkt-bento-{{ $span }} group relative overflow-hidden p-5 transition duration-200 hover:-translate-y-0.5 hover:shadow-[var(--mkt-shadow-md)] sm:p-6">
                            @if ($span === 'lg')
                                <div class="absolute inset-x-0 top-0 h-28 bg-[radial-gradient(ellipse_at_top,_rgba(79,70,229,0.12),_transparent_70%)]" aria-hidden="true"></div>
                            @endif
                            <div class="relative">
                                <div class="flex items-start justify-between gap-3">
                                    <span class="inline-flex h-11 w-11 items-center justify-center rounded-2xl bg-[color:var(--mkt-accent-soft)] text-[color:var(--mkt-accent)]">
                                        <x-ui.icon :name="$featureIcons[$featureId] ?? 'sparkles'" class="h-5 w-5" />
                                    </span>
                                    <span class="mkt-chip !text-[11px]">{{ $feature['status_label'] }}</span>
                                </div>
                                <h3 class="mkt-h3 mt-4">{{ $feature['title'] }}</h3>
                                <p class="mt-2 text-[0.95rem] leading-6 text-[color:var(--mkt-muted)]">{{ $feature['summary'] }}</p>

                                @if ($featureId === 'ai-conversations')
                                    <div class="mt-6 rounded-2xl bg-[color:var(--mkt-bg)] p-4 ring-1 ring-[color:var(--mkt-line)]">
                                        <div class="space-y-2 text-sm">
                                            <div class="max-w-[85%] rounded-2xl rounded-tl-md bg-white px-3 py-2 text-[color:var(--mkt-muted)] shadow-sm">Any navy sneakers under 8k?</div>
                                            <div class="ml-auto max-w-[88%] rounded-2xl rounded-tr-md bg-[color:var(--mkt-accent)] px-3 py-2 text-white">Found 2 matches with sizes in stock.</div>
                                        </div>
                                    </div>
                                @elseif ($featureId === 'commerce')
                                    <div class="mt-5 flex flex-wrap gap-2">
                                        <span class="mkt-chip">Shopify sync</span>
                                        <span class="mkt-chip">WooCommerce sync</span>
                                        <span class="mkt-chip">Inventory stays in BizBot</span>
                                    </div>
                                @elseif ($featureId === 'credits')
                                    <div class="mt-5 h-2 overflow-hidden rounded-full bg-[color:var(--mkt-bg-soft)]">
                                        <div class="mkt-meter-fill h-full rounded-full" aria-hidden="true"></div>
                                    </div>
                                    <p class="mt-2 text-xs text-[color:var(--mkt-muted)]">Illustrative usage meter — not a live balance</p>
                                @elseif ($featureId === 'orders')
                                    <div class="mt-5 flex flex-wrap gap-2">
                                        <span class="mkt-chip">Proposed</span>
                                        <span class="mkt-chip mkt-chip-soft">Member confirms</span>
                                        <span class="mkt-chip mkt-chip-mint">Fulfilment-ready</span>
                                    </div>
                                @endif
                            </div>
                        </article>
                    @endforeach

                    @php $courier = $featureMap->get('couriers'); @endphp
                    @if ($courier)
                        <article class="mkt-card mkt-bento-sm p-5 sm:p-6">
                            <div class="flex items-start justify-between gap-3">
                                <span class="inline-flex h-11 w-11 items-center justify-center rounded-2xl bg-[color:var(--mkt-bg-soft)] text-[color:var(--mkt-muted)]">
                                    <x-ui.icon name="truck" class="h-5 w-5" />
                                </span>
                                <span class="mkt-chip !text-[11px]">{{ $courier['status_label'] }}</span>
                            </div>
                            <h3 class="mkt-h3 mt-4">{{ $courier['title'] }}</h3>
                            <p class="mt-2 text-[0.95rem] leading-6 text-[color:var(--mkt-muted)]">{{ $courier['summary'] }}</p>
                        </article>
                    @endif
                </div>
            </div>
        </section>

        {{-- Section F: How it works --}}
        <section id="how-it-works" class="mkt-section">
            <div class="mkt-container">
                <div class="max-w-2xl">
                    <p class="mkt-eyebrow">Onboarding</p>
                    <h2 class="mkt-h2 mt-4">Up and running in four clear steps.</h2>
                    <p class="mkt-lead mt-5">A practical path the application already supports — from account creation to monitored results.</p>
                </div>

                <ol class="relative mt-12 grid gap-6 md:grid-cols-4">
                    <div class="pointer-events-none absolute top-8 right-[12%] left-[12%] hidden h-px mkt-step-line md:block" aria-hidden="true"></div>
                    @foreach ([
                        ['Create your account', 'Register with your name, email, and password. No payment is required to create an account.', 'user'],
                        ['Set up your workspace', 'Create the business workspace your team will operate inside.', 'layout-dashboard'],
                        ['Connect channels & products', 'Connect supported messaging channels and prepare your catalog.', 'link'],
                        ['Configure & monitor', 'Tune the sales workflow, then monitor conversations, orders, and usage.', 'bar-chart-3'],
                    ] as $index => [$title, $copy, $icon])
                        <li class="relative rounded-[1.35rem] bg-white p-5 shadow-[var(--mkt-shadow-sm)] ring-1 ring-[color:var(--mkt-line)]">
                            <div class="flex h-12 w-12 items-center justify-center rounded-2xl bg-[color:var(--mkt-accent)] text-sm font-bold text-white shadow-[0_10px_20px_-12px_rgba(79,70,229,0.9)]">
                                {{ $index + 1 }}
                            </div>
                            <div class="mt-5 inline-flex h-9 w-9 items-center justify-center rounded-xl bg-[color:var(--mkt-accent-soft)] text-[color:var(--mkt-accent)]">
                                <x-ui.icon :name="$icon" class="h-4 w-4" />
                            </div>
                            <h3 class="mkt-h3 mt-3">{{ $title }}</h3>
                            <p class="mt-2 text-sm leading-6 text-[color:var(--mkt-muted)]">{{ $copy }}</p>
                        </li>
                    @endforeach
                </ol>
            </div>
        </section>

        {{-- Section G: Integrations --}}
        <section id="integrations" class="mkt-section border-y border-[color:var(--mkt-line)] bg-[color:var(--mkt-surface)]">
            <div class="mkt-container">
                <div class="max-w-2xl">
                    <p class="mkt-eyebrow">Integrations</p>
                    <h2 class="mkt-h2 mt-4">Connect the tools that already power your sales.</h2>
                    <p class="mkt-lead mt-5">Honest status for what the codebase supports today — no partner certification claims.</p>
                </div>

                <div class="mt-12 grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
                    @foreach ($integrations as $integration)
                        <article class="rounded-[1.25rem] border border-[color:var(--mkt-line)] bg-[color:var(--mkt-bg)]/70 p-5 transition hover:bg-white hover:shadow-[var(--mkt-shadow-md)]">
                            <div class="flex items-start justify-between gap-3">
                                <h3 class="mkt-h3">{{ $integration['name'] }}</h3>
                                <span class="mkt-chip shrink-0 !text-[11px]">{{ $integration['status_label'] }}</span>
                            </div>
                            <p class="mt-3 text-sm leading-6 text-[color:var(--mkt-muted)]">{{ $integration['note'] }}</p>
                        </article>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- Section H: Pricing --}}
        <section id="pricing" class="mkt-section">
            <div class="mkt-container">
                <div class="mx-auto max-w-2xl text-center">
                    <p class="mkt-eyebrow justify-center">Pricing</p>
                    <h2 class="mkt-h2 mt-4">Simple pricing. Clear usage.</h2>
                    <p class="mkt-lead mx-auto mt-5">
                        Subscribe for platform access. AI processing stays credit-metered, so usage remains visible and controllable.
                    </p>
                </div>

                <div class="mx-auto mt-12 grid max-w-5xl gap-6 lg:grid-cols-[1.15fr_0.85fr]">
                    <article class="relative overflow-hidden rounded-[1.75rem] border border-[color:var(--mkt-line)] bg-white p-7 shadow-[var(--mkt-shadow-md)] sm:p-9">
                        <div class="absolute inset-x-0 top-0 h-1.5 bg-[linear-gradient(90deg,var(--mkt-accent),#818CF8,var(--mkt-mint))]" aria-hidden="true"></div>
                        <div class="flex flex-wrap items-center justify-between gap-3">
                            <p class="text-sm font-semibold text-[color:var(--mkt-accent)]">{{ $subscription['product_name'] }}</p>
                            <span class="mkt-chip mkt-chip-soft">Most straightforward start</span>
                        </div>
                        <div class="mt-6 flex flex-wrap items-end gap-2">
                            @if ($priceAvailable)
                                <span class="text-5xl font-bold tracking-tight text-[color:var(--mkt-ink)]">{{ $subscription['display_amount'] }}</span>
                                <span class="pb-1.5 text-base text-[color:var(--mkt-muted)]">{{ $subscription['currency'] }} / {{ $subscription['interval_label'] }}</span>
                            @else
                                <span class="text-2xl font-bold tracking-tight text-[color:var(--mkt-ink)]">Pricing available on request</span>
                            @endif
                        </div>
                        <ul class="mt-8 space-y-3.5 text-[0.975rem] text-[color:var(--mkt-muted)]">
                            <li class="flex gap-3">
                                <x-ui.icon name="check-circle" class="mt-0.5 h-5 w-5 shrink-0 text-[color:var(--mkt-mint)]" />
                                <span>Access to available platform features for your business workspace</span>
                            </li>
                            <li class="flex gap-3">
                                <x-ui.icon name="check-circle" class="mt-0.5 h-5 w-5 shrink-0 text-[color:var(--mkt-mint)]" />
                                <span>One-time welcome AI credits of {{ $subscription['welcome_credits'] }} {{ $subscription['currency'] }} after verified paid activation</span>
                            </li>
                            <li class="flex gap-3">
                                <x-ui.icon name="check-circle" class="mt-0.5 h-5 w-5 shrink-0 text-[color:var(--mkt-mint)]" />
                                <span>AI processing remains usage-metered — not unlimited</span>
                            </li>
                            <li class="flex gap-3">
                                <x-ui.icon name="info" class="mt-0.5 h-5 w-5 shrink-0 text-[color:var(--mkt-accent)]" />
                                <span>
                                    @if ($paymentMode === 'stripe')
                                        Subscribe from your workspace through Stripe-hosted Checkout.
                                    @elseif ($paymentMode === 'payhere')
                                        Pay monthly by card through PayHere (renews automatically until you cancel), or pay by bank transfer — bank-transfer subscriptions are activated after we manually verify the payment and do not renew automatically.
                                    @else
                                        Send an enquiry and our team will contact you with bank transfer details. Your subscription is activated after we manually verify the payment.
                                    @endif
                                </span>
                            </li>
                        </ul>
                        <div class="mt-9 flex flex-wrap gap-3">
                            <a href="{{ $pricingCta }}" class="mkt-btn mkt-btn-primary">
                                @if ($paymentMode === 'payhere')
                                    {{ auth()->check() ? 'Subscribe from billing' : 'Create account to subscribe' }}
                                @elseif ($paymentMode === 'stripe')
                                    {{ auth()->check() ? 'Go to billing' : 'Start with this plan' }}
                                @else
                                    Enquire about this plan
                                @endif
                            </a>
                            @if ($paymentMode === 'payhere' && $subscriptionEnquiryMode)
                                <a href="{{ $enquiryCta }}" class="mkt-btn mkt-btn-secondary">Pay by bank transfer</a>
                            @endif
                            @guest
                                <a href="{{ route('sign-in') }}" class="mkt-btn mkt-btn-secondary">Log in</a>
                            @endguest
                        </div>
                    </article>

                    {{-- Section I: AI credits --}}
                    <article id="credits" class="rounded-[1.75rem] border border-[color:var(--mkt-line)] bg-[color:var(--mkt-bg-soft)] p-7 sm:p-8">
                        <h3 class="mkt-h3 !text-xl">Know what you use. Stay in control.</h3>
                        <p class="mt-3 text-sm leading-6 text-[color:var(--mkt-muted)]">
                            AI usage is metered against your business credit ledger. Credits are granted only after verified payment processing — never from a browser redirect alone.
                        </p>

                        <div class="mt-6 rounded-2xl bg-white p-4 ring-1 ring-[color:var(--mkt-line)]">
                            <div class="flex items-center justify-between gap-2">
                                <p class="text-sm font-semibold text-[color:var(--mkt-ink)]">Illustrative credit balance</p>
                                <span class="text-[11px] text-[color:var(--mkt-muted)]">Example only</span>
                            </div>
                            <div class="mt-4 h-2.5 overflow-hidden rounded-full bg-[color:var(--mkt-bg-soft)]">
                                <div class="mkt-meter-fill h-full rounded-full" aria-hidden="true"></div>
                            </div>
                            <div class="mt-3 flex justify-between text-xs text-[color:var(--mkt-muted)]">
                                <span>Used · 1,240.00 LKR</span>
                                <span>Remaining · 760.00 LKR</span>
                            </div>
                        </div>

                        @if ($creditTopUpAvailable)
                            <ul class="mt-6 space-y-3">
                                @foreach ($creditPacks as $pack)
                                    <li class="rounded-xl border border-[color:var(--mkt-line)] bg-white px-4 py-3">
                                        <p class="font-semibold text-[color:var(--mkt-ink)]">{{ $pack['label'] }}</p>
                                        <p class="mt-1 text-sm text-[color:var(--mkt-muted)]">
                                            {{ $pack['credit_amount'] }} {{ $pack['currency'] }} credits · {{ $pack['display_amount'] }} {{ $pack['currency'] }}
                                        </p>
                                    </li>
                                @endforeach
                            </ul>
                            <a href="{{ $topUpCta }}" class="mkt-btn mkt-btn-secondary mt-6 w-full">
                                {{ auth()->check() ? 'Open top-up' : 'Create account to top up' }}
                            </a>
                        @else
                            <p class="mt-6 rounded-xl border border-dashed border-[color:var(--mkt-line)] bg-white/70 px-4 py-5 text-sm leading-6 text-[color:var(--mkt-muted)]">
                                Self-serve prepaid credit packs are not offered on this deployment yet. Additional verified credits can be arranged with our team.
                            </p>
                            <a href="{{ auth()->check() ? route('billing.usage') : route('register') }}" class="mt-5 inline-flex text-sm font-semibold text-[color:var(--mkt-accent)] hover:underline">
                                {{ auth()->check() ? 'View AI credits in workspace' : 'Create an account anyway' }}
                            </a>
                        @endif
                    </article>
                </div>
            </div>
        </section>

        {{-- Section J: FAQ --}}
        <section id="faq" class="mkt-section border-t border-[color:var(--mkt-line)] bg-[color:var(--mkt-bg-soft)]/50">
            <div class="mkt-container">
                <div class="mx-auto max-w-2xl text-center">
                    <p class="mkt-eyebrow justify-center">FAQ</p>
                    <h2 class="mkt-h2 mt-4">Answers before you start.</h2>
                </div>

                <div class="mx-auto mt-10 max-w-3xl space-y-3">
                    @foreach ($faqs as $index => $faq)
                        <details class="mkt-faq-item group rounded-2xl border border-[color:var(--mkt-line)] bg-white open:shadow-[var(--mkt-shadow-sm)]">
                            <summary class="flex cursor-pointer items-center justify-between gap-4 px-5 py-4 text-left focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[color:var(--mkt-accent)]">
                                <span class="text-base font-semibold tracking-tight text-[color:var(--mkt-ink)]">{{ $faq['question'] }}</span>
                                <span class="mkt-faq-chevron inline-flex h-8 w-8 shrink-0 items-center justify-center rounded-full bg-[color:var(--mkt-bg-soft)] text-[color:var(--mkt-muted)] transition-transform duration-200" aria-hidden="true">
                                    <x-ui.icon name="chevron-right" class="h-4 w-4 rotate-90" />
                                </span>
                            </summary>
                            <div class="border-t border-[color:var(--mkt-line)] px-5 py-4">
                                <p class="text-[0.975rem] leading-7 text-[color:var(--mkt-muted)]">{{ $faq['answer'] }}</p>
                            </div>
                        </details>
                    @endforeach
                </div>
            </div>
        </section>

        {{-- Section K: Final CTA --}}
        <section class="mkt-section !pt-4 sm:!pt-8" aria-labelledby="final-cta-heading">
            <div class="mkt-container">
                <div class="relative overflow-hidden rounded-[2rem] bg-[color:var(--mkt-navy)] px-6 py-14 text-center text-white sm:px-10 sm:py-16 lg:px-16">
                    <div class="pointer-events-none absolute -left-10 top-0 h-56 w-56 rounded-full bg-indigo-500/25 blur-3xl" aria-hidden="true"></div>
                    <div class="pointer-events-none absolute right-0 bottom-0 h-64 w-64 rounded-full bg-emerald-400/15 blur-3xl" aria-hidden="true"></div>
                    <div class="relative mx-auto max-w-2xl">
                        <h2 id="final-cta-heading" class="text-[clamp(2rem,3.5vw,3rem)] font-bold tracking-tight">Turn more conversations into customers.</h2>
                        <p class="mx-auto mt-4 max-w-xl text-base leading-7 text-slate-300 sm:text-lg">
                            Bring your business conversations, products, and sales workflow together with BizBot.
                        </p>
                        <div class="mt-8 flex flex-wrap items-center justify-center gap-3">
                            <a href="{{ $primaryCta }}" class="mkt-btn mkt-btn-on-dark">Get Started</a>
                            <a href="#pricing" class="mkt-btn mkt-btn-ghost">Explore Pricing</a>
                        </div>
                    </div>
                </div>
            </div>
        </section>
    </main>

    {{-- Section L: Footer --}}
    <footer class="border-t border-[color:var(--mkt-line)] bg-[color:var(--mkt-surface)]">
        <div class="mkt-container grid gap-10 py-14 md:grid-cols-[1.4fr_1fr_1fr]">
            <div>
                <div class="flex items-center gap-3">
                    <span class="inline-flex h-9 w-9 items-center justify-center rounded-xl bg-[color:var(--mkt-accent)] text-sm font-bold text-white">
                        {{ \App\Support\Brand::markLetter() }}
                    </span>
                    <div>
                        <p class="text-sm font-semibold text-[color:var(--mkt-ink)]">{{ $attribution }}</p>
                        <p class="text-xs text-[color:var(--mkt-muted)]">AI-assisted sales workspace</p>
                    </div>
                </div>
                <p class="mt-4 max-w-sm text-sm leading-6 text-[color:var(--mkt-muted)]">{{ $description }}</p>
            </div>
            <div>
                <p class="text-xs font-semibold tracking-[0.14em] text-[color:var(--mkt-muted)] uppercase">Product</p>
                <ul class="mt-4 space-y-2.5 text-sm text-[color:var(--mkt-muted)]">
                    <li><a href="#product" class="hover:text-[color:var(--mkt-ink)]">Product</a></li>
                    <li><a href="#features" class="hover:text-[color:var(--mkt-ink)]">Features</a></li>
                    <li><a href="#pricing" class="hover:text-[color:var(--mkt-ink)]">Pricing</a></li>
                    <li><a href="{{ route('register') }}" class="hover:text-[color:var(--mkt-ink)]">Register</a></li>
                    <li><a href="{{ route('sign-in') }}" class="hover:text-[color:var(--mkt-ink)]">Log in</a></li>
                </ul>
            </div>
            <div>
                <p class="text-xs font-semibold tracking-[0.14em] text-[color:var(--mkt-muted)] uppercase">Legal</p>
                <ul class="mt-4 space-y-2.5 text-sm text-[color:var(--mkt-muted)]">
                    <li><a href="{{ route('privacy-policy') }}" class="hover:text-[color:var(--mkt-ink)]">Privacy Policy</a></li>
                    <li><a href="{{ route('terms-of-service') }}" class="hover:text-[color:var(--mkt-ink)]">Terms of Service</a></li>
                    @if ($contactEmail)
                        <li><a href="mailto:{{ $contactEmail }}" class="hover:text-[color:var(--mkt-ink)]">{{ $contactEmail }}</a></li>
                    @endif
                </ul>
            </div>
        </div>
        <div class="border-t border-[color:var(--mkt-line)] py-5 text-center text-xs text-[color:var(--mkt-muted)]">
            © {{ $year }} {{ $attribution }}. All rights reserved.
        </div>
    </footer>
@endsection

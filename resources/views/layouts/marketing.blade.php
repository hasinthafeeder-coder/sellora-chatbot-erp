<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="csrf-token" content="{{ csrf_token() }}">
        <title>@yield('title', \App\Support\Brand::pageTitle())</title>
        <meta name="description" content="@yield('meta_description', \App\Support\Brand::description())">
        <meta name="robots" content="index,follow">
        <link rel="canonical" href="@yield('canonical', url()->current())">
        <meta property="og:type" content="website">
        <meta property="og:title" content="@yield('og_title', \App\Support\Brand::attribution())">
        <meta property="og:description" content="@yield('meta_description', \App\Support\Brand::description())">
        <meta property="og:site_name" content="{{ \App\Support\Brand::productName() }}">
        <meta property="og:url" content="@yield('canonical', url()->current())">
        @vite(['resources/css/app.css', 'resources/js/app.js'])
        <style>
            /* Marketing-only design tokens — scoped to avoid app shell bleed. */
            .mkt {
                --mkt-bg: #F8F9F6;
                --mkt-bg-soft: #F1F3EE;
                --mkt-surface: #FFFFFF;
                --mkt-ink: #111827;
                --mkt-muted: #667085;
                --mkt-line: #E4E7EC;
                --mkt-line-soft: #EEF0EB;
                --mkt-accent: #4F46E5;
                --mkt-accent-deep: #3730A3;
                --mkt-accent-soft: #EEF2FF;
                --mkt-mint: #10B981;
                --mkt-mint-soft: #ECFDF5;
                --mkt-navy: #0B1220;
                --mkt-navy-2: #151F32;
                --mkt-navy-line: rgba(148, 163, 184, 0.22);
                --mkt-shadow-sm: 0 1px 2px rgba(17, 24, 39, 0.04);
                --mkt-shadow-md: 0 10px 30px -12px rgba(17, 24, 39, 0.14);
                --mkt-shadow-lg: 0 28px 60px -24px rgba(17, 24, 39, 0.28);
                --mkt-radius: 1rem;
                --mkt-radius-lg: 1.5rem;
                --mkt-max: 76rem;
                color: var(--mkt-ink);
                background:
                    radial-gradient(ellipse 80% 50% at 50% -10%, rgba(79, 70, 229, 0.08), transparent 55%),
                    linear-gradient(180deg, #FBFCF9 0%, var(--mkt-bg) 28%, #F5F6F2 100%);
                font-family: 'Plus Jakarta Sans', ui-sans-serif, system-ui, sans-serif;
                -webkit-font-smoothing: antialiased;
                overflow-x: clip;
            }

            .mkt a { color: inherit; text-decoration: none; }
            .mkt a.mkt-btn-primary,
            .mkt .mkt-btn-primary { color: #fff !important; }
            .mkt a.mkt-btn-on-dark,
            .mkt .mkt-btn-on-dark { color: var(--mkt-navy) !important; }
            .mkt a.mkt-btn-ghost,
            .mkt .mkt-btn-ghost { color: rgba(255,255,255,0.92) !important; }
            .mkt a.mkt-btn-secondary,
            .mkt .mkt-btn-secondary { color: var(--mkt-ink) !important; }
            .mkt ::selection { background: rgba(79, 70, 229, 0.18); }

            .mkt-container {
                width: min(100% - 2rem, var(--mkt-max));
                margin-inline: auto;
            }
            @media (min-width: 640px) {
                .mkt-container { width: min(100% - 3rem, var(--mkt-max)); }
            }

            .mkt-eyebrow {
                display: inline-flex;
                align-items: center;
                gap: 0.5rem;
                font-size: 0.8125rem;
                font-weight: 600;
                letter-spacing: 0.12em;
                text-transform: uppercase;
                color: var(--mkt-accent);
            }

            .mkt-h1 {
                font-size: clamp(2.5rem, 5.2vw, 4.75rem);
                font-weight: 700;
                letter-spacing: -0.04em;
                line-height: 1.05;
                color: var(--mkt-ink);
            }
            .mkt-h1 .mkt-accent-text { color: var(--mkt-accent); }

            .mkt-h2 {
                font-size: clamp(2rem, 3.4vw, 3.15rem);
                font-weight: 700;
                letter-spacing: -0.035em;
                line-height: 1.12;
                color: var(--mkt-ink);
            }

            .mkt-h3 {
                font-size: clamp(1.125rem, 1.4vw, 1.35rem);
                font-weight: 600;
                letter-spacing: -0.02em;
                line-height: 1.3;
                color: var(--mkt-ink);
            }

            .mkt-lead {
                font-size: clamp(1.05rem, 1.35vw, 1.2rem);
                line-height: 1.65;
                color: var(--mkt-muted);
                max-width: 38rem;
            }

            .mkt-body {
                font-size: 1.0625rem;
                line-height: 1.65;
                color: var(--mkt-muted);
            }

            .mkt-section {
                padding-block: clamp(4.5rem, 9vw, 7.5rem);
            }

            .mkt-btn {
                display: inline-flex;
                align-items: center;
                justify-content: center;
                gap: 0.5rem;
                min-height: 3rem;
                padding: 0.75rem 1.35rem;
                border-radius: 999px;
                font-size: 0.975rem;
                font-weight: 600;
                letter-spacing: -0.01em;
                transition: transform 160ms ease, box-shadow 160ms ease, background-color 160ms ease, border-color 160ms ease, color 160ms ease;
            }
            .mkt-btn:focus-visible {
                outline: 2px solid var(--mkt-accent);
                outline-offset: 3px;
            }
            .mkt-btn-primary {
                background: var(--mkt-accent);
                color: #fff;
                box-shadow: 0 10px 24px -10px rgba(79, 70, 229, 0.65);
            }
            .mkt-btn-primary:hover {
                background: var(--mkt-accent-deep);
                transform: translateY(-1px);
                box-shadow: 0 14px 28px -12px rgba(79, 70, 229, 0.7);
            }
            .mkt-btn-secondary {
                background: var(--mkt-surface);
                color: var(--mkt-ink);
                border: 1px solid var(--mkt-line);
                box-shadow: var(--mkt-shadow-sm);
            }
            .mkt-btn-secondary:hover {
                border-color: #D0D5DD;
                background: #FAFBFA;
                transform: translateY(-1px);
            }
            .mkt-btn-ghost {
                background: transparent;
                color: rgba(255,255,255,0.92);
                border: 1px solid rgba(255,255,255,0.22);
            }
            .mkt-btn-ghost:hover {
                background: rgba(255,255,255,0.08);
                transform: translateY(-1px);
            }
            .mkt-btn-on-dark {
                background: #fff;
                color: var(--mkt-navy);
            }
            .mkt-btn-on-dark:hover {
                background: #F3F4F6;
                transform: translateY(-1px);
            }

            .mkt-nav {
                position: sticky;
                top: 0;
                z-index: 50;
                background: rgba(248, 249, 246, 0.86);
                backdrop-filter: blur(14px);
                border-bottom: 1px solid rgba(228, 231, 236, 0.9);
            }
            .mkt-nav-link {
                font-size: 0.9375rem;
                font-weight: 500;
                color: var(--mkt-muted);
                transition: color 140ms ease;
            }
            .mkt-nav-link:hover { color: var(--mkt-ink); }

            .mkt-chip {
                display: inline-flex;
                align-items: center;
                gap: 0.4rem;
                padding: 0.3rem 0.7rem;
                border-radius: 999px;
                font-size: 0.75rem;
                font-weight: 600;
                letter-spacing: 0.01em;
                background: var(--mkt-bg-soft);
                color: var(--mkt-muted);
                border: 1px solid var(--mkt-line-soft);
            }
            .mkt-chip-mint {
                background: var(--mkt-mint-soft);
                color: #047857;
                border-color: #A7F3D0;
            }
            .mkt-chip-soft {
                background: var(--mkt-accent-soft);
                color: var(--mkt-accent-deep);
                border-color: #C7D2FE;
            }

            .mkt-card {
                background: var(--mkt-surface);
                border: 1px solid var(--mkt-line);
                border-radius: var(--mkt-radius-lg);
                box-shadow: var(--mkt-shadow-sm);
            }

            .mkt-bento {
                display: grid;
                gap: 1rem;
                grid-template-columns: 1fr;
            }
            @media (min-width: 768px) {
                .mkt-bento {
                    grid-template-columns: repeat(6, 1fr);
                    gap: 1.15rem;
                }
                .mkt-bento-lg { grid-column: span 3; grid-row: span 2; }
                .mkt-bento-md { grid-column: span 3; }
                .mkt-bento-sm { grid-column: span 2; }
                .mkt-bento-wide { grid-column: span 4; }
                .mkt-bento-narrow { grid-column: span 2; }
            }
            @media (min-width: 1100px) {
                .mkt-bento { gap: 1.25rem; }
            }

            .mkt-preview {
                position: relative;
                border-radius: 1.35rem;
                background: linear-gradient(165deg, #121C31 0%, #0B1220 100%);
                border: 1px solid rgba(255,255,255,0.08);
                box-shadow: var(--mkt-shadow-lg), 0 0 0 1px rgba(79, 70, 229, 0.08);
                overflow: hidden;
                color: #E5E7EB;
            }
            .mkt-preview-glow {
                position: absolute;
                inset: auto auto -20% -10%;
                width: 55%;
                height: 55%;
                background: radial-gradient(circle, rgba(79,70,229,0.35), transparent 70%);
                pointer-events: none;
            }
            .mkt-preview-glow-2 {
                position: absolute;
                inset: -15% -10% auto auto;
                width: 45%;
                height: 45%;
                background: radial-gradient(circle, rgba(16,185,129,0.22), transparent 70%);
                pointer-events: none;
            }

            .mkt-fade {
                animation: mktRise 720ms cubic-bezier(0.2, 0.8, 0.2, 1) both;
            }
            .mkt-fade-delay {
                animation: mktRise 820ms cubic-bezier(0.2, 0.8, 0.2, 1) 120ms both;
            }
            @keyframes mktRise {
                from { opacity: 0; transform: translateY(16px); }
                to { opacity: 1; transform: translateY(0); }
            }

            .mkt-faq-item[open] .mkt-faq-chevron { transform: rotate(180deg); }
            .mkt-faq-item summary { list-style: none; }
            .mkt-faq-item summary::-webkit-details-marker { display: none; }

            .mkt-meter-fill {
                width: 62%;
                background: linear-gradient(90deg, var(--mkt-accent), #818CF8);
            }

            .mkt-step-line {
                background: linear-gradient(90deg, var(--mkt-accent), rgba(79,70,229,0.15));
            }

            @media (prefers-reduced-motion: reduce) {
                .mkt-fade,
                .mkt-fade-delay,
                .mkt-btn { animation: none !important; transition: none !important; }
            }

        </style>
    </head>
    <body class="mkt min-h-screen antialiased" x-data="{ mobileNav: false, openFaq: null }">
        @yield('content')
    </body>
</html>

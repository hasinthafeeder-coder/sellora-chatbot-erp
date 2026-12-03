@extends('layouts.guest')

@section('title', 'Privacy Policy · '.config('app.name', 'Sellora'))

@section('content')
    <div class="relative min-h-screen overflow-hidden bg-background">
        <div
            class="pointer-events-none absolute inset-0 bg-[radial-gradient(ellipse_at_top,_var(--sellora-primary-50),_transparent_55%)]"
            aria-hidden="true"
        ></div>

        <x-layout.content-container narrow class="relative py-10 sm:py-12">
            <div class="mb-8 flex flex-wrap items-center justify-between gap-4">
                <div class="flex items-center gap-3">
                    <span class="shell-brand-mark h-10 w-10 text-base" aria-hidden="true">S</span>
                    <div>
                        <p class="text-sm font-semibold tracking-tight text-foreground">
                            {{ config('app.name', 'Sellora') }}
                        </p>
                        <p class="text-helper">by FeederDigital</p>
                    </div>
                </div>
                <a href="{{ route('sign-in') }}" class="text-sm font-medium text-primary-700 hover:underline">
                    Sign in
                </a>
            </div>

            <article class="auth-panel space-y-8" aria-labelledby="privacy-policy-title">
                <header class="space-y-3 border-b border-border pb-6">
                    <h1 id="privacy-policy-title" class="text-page-title">Privacy Policy</h1>
                    <p class="text-body text-muted">
                        This Privacy Policy explains how Sellora by FeederDigital (“Sellora”, “we”, “us”)
                        collects, uses, stores, and shares information when you use the Sellora service at
                        <span class="font-medium text-foreground">sellora.feederglobal.tech</span>
                        and related messaging integrations.
                    </p>
                    <p class="text-helper">
                        <span class="font-medium text-foreground">Effective date:</span>
                        1 December 2026
                    </p>
                </header>

                <nav aria-label="Privacy Policy sections" class="space-y-2">
                    <p class="text-label">On this page</p>
                    <ul class="grid gap-2 text-sm text-primary-700 sm:grid-cols-2">
                        <li><a class="hover:underline" href="#who-we-are">Who we are</a></li>
                        <li><a class="hover:underline" href="#information-we-collect">Information we collect</a></li>
                        <li><a class="hover:underline" href="#messaging-and-ai">Messaging and AI processing</a></li>
                        <li><a class="hover:underline" href="#how-we-use-information">How we use information</a></li>
                        <li><a class="hover:underline" href="#sharing-and-processors">Sharing and processors</a></li>
                        <li><a class="hover:underline" href="#retention-and-security">Retention and security</a></li>
                        <li><a class="hover:underline" href="#your-rights">Your privacy rights</a></li>
                        <li><a class="hover:underline" href="#data-deletion">Data deletion requests</a></li>
                        <li><a class="hover:underline" href="#contact">Contact</a></li>
                        <li><a class="hover:underline" href="#updates">Policy updates</a></li>
                    </ul>
                </nav>

                <section id="who-we-are" class="space-y-3" aria-labelledby="who-we-are-heading">
                    <h2 id="who-we-are-heading" class="text-section-heading">1. Who we are</h2>
                    <p class="text-body">
                        Sellora is a multi-business commerce and messaging workspace operated by FeederDigital.
                        Businesses use Sellora to manage catalog, customers, conversations, and related
                        operational records. Sellora keeps each business’s data isolated through server-side
                        membership and business context checks.
                    </p>
                    <p class="text-body">
                        This policy covers personal information processed by Sellora as the service operator.
                        When a business uses Sellora to communicate with its own customers (for example over
                        WhatsApp), that business may also act as an independent controller of customer message
                        content it chooses to collect and retain in its workspace.
                    </p>
                </section>

                <section id="information-we-collect" class="space-y-3" aria-labelledby="information-we-collect-heading">
                    <h2 id="information-we-collect-heading" class="text-section-heading">2. Information we collect</h2>
                    <p class="text-body">Depending on how Sellora is used, we may process:</p>
                    <ul class="list-disc space-y-2 pl-5 text-body">
                        <li>
                            <span class="font-medium text-foreground">Account information:</span>
                            name, email address, and a hashed password for workspace or platform-admin users.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Business configuration:</span>
                            business name, slug, currency (default LKR), timezone (default Asia/Colombo),
                            membership roles, chatbot settings, business knowledge content, FAQs, and related
                            workspace configuration entered by authorized members.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Operational business records:</span>
                            products, categories, inventory movements, customers (including name and phone),
                            suppliers, purchases, expenses, and draft or proposed orders, including customer
                            fulfilment contact details collected for an order.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Conversation and message data:</span>
                            customer display name and phone where provided by a channel, message content,
                            delivery and read status metadata, internal staff notes, handover events, and
                            related conversation state.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Messaging platform connection data:</span>
                            WhatsApp Business Account identifiers, phone number identifiers, display names,
                            connection status, and encrypted access credentials needed to send and receive
                            messages through Meta’s WhatsApp Cloud API (and other connected Meta messaging
                            channels when configured).
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Usage and technical data:</span>
                            authentication sessions, application logs, queue and cache operational data,
                            and AI usage/billing ledger entries needed to operate and meter the service.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Optional Feeder integration data:</span>
                            connection tokens and company identifiers when a business connects an optional
                            Feeder integration from within Sellora.
                        </li>
                    </ul>
                    <p class="text-body">
                        Sellora does not use public self-serve visitor registration as the primary account path.
                        User accounts and business memberships are created through authorized onboarding and
                        administration workflows.
                    </p>
                </section>

                <section id="messaging-and-ai" class="space-y-3" aria-labelledby="messaging-and-ai-heading">
                    <h2 id="messaging-and-ai-heading" class="text-section-heading">3. Customer messages, WhatsApp, and AI processing</h2>
                    <p class="text-body">
                        When a business connects WhatsApp (or another supported Meta messaging channel), Meta
                        delivers inbound customer messages to Sellora’s webhook endpoints. Sellora verifies
                        webhook signatures, stores durable conversation and message records for the owning
                        business, and may queue outbound replies.
                    </p>
                    <p class="text-body">
                        Sellora may use AI-assisted processing to draft or send customer-facing replies, extract
                        proposed order details, and support staff review workflows. In the current product phase,
                        AI generation is provided through Google Gemini under FeederDigital’s centralized
                        provider configuration. Message content and relevant business knowledge/catalog context
                        for the active business may be sent to that AI provider solely to generate responses or
                        structured proposals for that business.
                    </p>
                    <p class="text-body">
                        AI suggestions and proposed orders are not the system of record for confirmed sales,
                        inventory deductions, or payments. Authorized human members validate and persist business
                        outcomes through Sellora’s domain services.
                    </p>
                </section>

                <section id="how-we-use-information" class="space-y-3" aria-labelledby="how-we-use-information-heading">
                    <h2 id="how-we-use-information-heading" class="text-section-heading">4. How we use information</h2>
                    <p class="text-body">We process information to:</p>
                    <ul class="list-disc space-y-2 pl-5 text-body">
                        <li>authenticate users and enforce multi-business access boundaries;</li>
                        <li>provide workspace features such as catalog, customers, conversations, and settings;</li>
                        <li>connect and operate messaging channels requested by a business;</li>
                        <li>generate AI-assisted replies and order proposals for the relevant business only;</li>
                        <li>meter AI usage, support billing administration, and maintain service reliability;</li>
                        <li>secure the platform, prevent abuse, diagnose faults, and comply with legal obligations;</li>
                        <li>respond to privacy, support, and deletion requests.</li>
                    </ul>
                </section>

                <section id="sharing-and-processors" class="space-y-3" aria-labelledby="sharing-and-processors-heading">
                    <h2 id="sharing-and-processors-heading" class="text-section-heading">5. Sharing and third-party service providers</h2>
                    <p class="text-body">
                        We do not sell personal information. We share information only as needed to operate
                        Sellora, including with:
                    </p>
                    <ul class="list-disc space-y-2 pl-5 text-body">
                        <li>
                            <span class="font-medium text-foreground">Meta Platforms</span>
                            for WhatsApp Cloud API / Meta messaging connection, webhook delivery, and message
                            send/receive when a business connects those channels.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Google (Gemini)</span>
                            for AI-assisted reply generation and related structured extraction.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Infrastructure providers</span>
                            used to host Sellora, including database, cache/queue, and application hosting
                            components required to run the production service.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Feeder systems</span>
                            when a business explicitly connects an optional Feeder integration.
                        </li>
                        <li>
                            Professional advisers or authorities where disclosure is required by law or necessary
                            to protect the rights, security, or integrity of Sellora, its users, or others.
                        </li>
                    </ul>
                    <p class="text-body">
                        Authorized members of a business can access that business’s workspace data. Platform
                        administrators may access limited operational and billing administration surfaces, and
                        platform analytics views are designed not to expose message bodies, customer names,
                        phones, or credentials.
                    </p>
                </section>

                <section id="retention-and-security" class="space-y-3" aria-labelledby="retention-and-security-heading">
                    <h2 id="retention-and-security-heading" class="text-section-heading">6. Retention and security</h2>
                    <p class="text-body">
                        Sellora retains account, business, conversation, order, and related operational records
                        for as long as needed to provide the service, preserve historical business integrity,
                        meet billing/audit needs, and handle disputes or legal requirements. A single fixed
                        retention period is not published in this policy because retention depends on the record
                        type, business relationship, and legal or operational needs.
                    </p>
                    <p class="text-body">
                        Where master data such as products, categories, suppliers, or customers has been
                        referenced by historical records, Sellora generally soft-deactivates rather than
                        permanently erasing those records, so historical transactions remain understandable.
                    </p>
                    <p class="text-body">
                        We apply technical and organizational measures appropriate to the service, including
                        hashed passwords, encrypted messaging credentials at rest, server-side authorization,
                        CSRF protection on browser session routes, signed webhook verification for Meta
                        callbacks, and separation of tenant data by business membership. No method of
                        transmission or storage is perfectly secure, and we do not claim absolute security.
                    </p>
                </section>

                <section id="your-rights" class="space-y-3" aria-labelledby="your-rights-heading">
                    <h2 id="your-rights-heading" class="text-section-heading">7. Your privacy rights</h2>
                    <p class="text-body">
                        Subject to applicable law and the nature of your relationship with Sellora, you may
                        request to:
                    </p>
                    <ul class="list-disc space-y-2 pl-5 text-body">
                        <li>access personal information we hold about you;</li>
                        <li>correct inaccurate personal information;</li>
                        <li>request deletion or restriction of personal information;</li>
                        <li>ask how your information is processed and with whom it is shared.</li>
                    </ul>
                    <p class="text-body">
                        We may need to verify your identity and the scope of the request before acting. Some
                        information may be retained where required for security, billing, legal compliance, or
                        historical integrity of business records. Deletion is not claimed to be immediate in all
                        cases.
                    </p>
                </section>

                <section id="data-deletion" class="space-y-3" aria-labelledby="data-deletion-heading">
                    <h2 id="data-deletion-heading" class="text-section-heading">8. Data deletion request procedure</h2>
                    <p class="text-body">
                        To request deletion of personal information associated with a Sellora user account,
                        business workspace, or customer messaging record processed by Sellora:
                    </p>
                    <ol class="list-decimal space-y-2 pl-5 text-body">
                        <li>
                            Send a written deletion request to FeederDigital using the privacy contact method
                            described in the Contact section below.
                        </li>
                        <li>
                            Include the email address used for the Sellora account (if any), the business name,
                            and enough detail to identify the data in scope (for example a WhatsApp phone number
                            or conversation reference).
                        </li>
                        <li>
                            FeederDigital will review the request, verify authority where needed, and confirm
                            what can be deleted, anonymized, deactivated, or retained for legitimate operational
                            or legal reasons.
                        </li>
                    </ol>
                    <p class="text-body">
                        Sellora does not currently expose a separate automated Meta “Data Deletion Request”
                        callback URL or self-serve deletion API endpoint. Deletion requests are handled through
                        the manual procedure above. If Meta App settings require a dedicated callback URL in
                        addition to this Privacy Policy URL, that endpoint must be implemented and published
                        separately before it can be claimed.
                    </p>
                </section>

                <section id="contact" class="space-y-3" aria-labelledby="contact-heading">
                    <h2 id="contact-heading" class="text-section-heading">9. Contact for privacy inquiries</h2>
                    <p class="text-body">
                        Privacy inquiries and requests to access, correct, or delete information should be
                        directed to FeederDigital, the operator of Sellora.
                    </p>
                    <p class="text-body">
                        A dedicated privacy contact email address has not yet been published in application
                        configuration or product documentation. Until FeederDigital publishes a dedicated
                        privacy email for Sellora, submit privacy or deletion requests through your FeederDigital
                        account representative or the commercial support channel provided with your Sellora
                        subscription, and clearly mark the message as a privacy request.
                    </p>
                    <p class="text-body">
                        Service URL:
                        <a class="font-medium text-primary-700 hover:underline" href="https://sellora.feederglobal.tech">
                            https://sellora.feederglobal.tech
                        </a>
                    </p>
                </section>

                <section id="updates" class="space-y-3" aria-labelledby="updates-heading">
                    <h2 id="updates-heading" class="text-section-heading">10. Policy updates</h2>
                    <p class="text-body">
                        We may update this Privacy Policy from time to time. The effective date at the top of
                        this page will be revised when changes are published. Continued use of Sellora after an
                        update means the revised policy applies to subsequent processing, except where
                        applicable law requires additional notice or consent.
                    </p>
                </section>
            </article>

            <p class="mt-8 text-center text-helper">
                <a href="{{ route('privacy-policy') }}" class="font-medium text-primary-700 hover:underline">
                    Privacy Policy
                </a>
                <span aria-hidden="true"> · </span>
                <a href="{{ route('sign-in') }}" class="font-medium text-primary-700 hover:underline">
                    Sign in to Sellora
                </a>
            </p>
        </x-layout.content-container>
    </div>
@endsection

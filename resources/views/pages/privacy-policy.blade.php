@extends('layouts.guest')

@section('title', 'Privacy Policy · '.\App\Support\Brand::productName())
@section('meta_description', 'Privacy Policy for BizBot by FeederGlobal: account and business data, WhatsApp messages and media, Meta integrations, AI-assisted processing, retention, security, and how to request access or deletion.')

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
                <a href="{{ route('sign-in') }}" class="text-sm font-medium text-primary-700 hover:underline">
                    Sign in
                </a>
            </div>

            <article class="auth-panel space-y-8" aria-labelledby="privacy-policy-title">
                <header class="space-y-3 border-b border-border pb-6">
                    <h1 id="privacy-policy-title" class="text-page-title">Privacy Policy</h1>
                    <p class="text-body text-muted">
                        This Privacy Policy explains how BizBot by FeederGlobal (“BizBot”, “we”, “us”)
                        collects, uses, stores, and shares information when you use the BizBot service and
                        related messaging integrations. See also our
                        <a href="{{ route('terms-of-service') }}" class="font-medium text-primary-700 hover:underline">Terms of Service</a>.
                    </p>
                    <p class="text-helper">
                        <span class="font-medium text-foreground">Effective date:</span>
                        31 December 2026
                    </p>
                    <p class="text-helper">
                        Production service hostname is configured per deployment via
                        <span class="font-medium text-foreground">APP_URL</span>. Confirm the live hostname with
                        FeederGlobal for the environment you use; this policy applies to that BizBot deployment.
                    </p>
                </header>

                <nav aria-label="Privacy Policy sections" class="space-y-2">
                    <p class="text-label">On this page</p>
                    <ul class="grid gap-2 text-sm text-primary-700 sm:grid-cols-2">
                        <li><a class="hover:underline" href="#who-we-are">Who we are</a></li>
                        <li><a class="hover:underline" href="#information-we-collect">Information we collect</a></li>
                        <li><a class="hover:underline" href="#messaging-and-ai">Messaging, media, and AI</a></li>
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
                        BizBot is a multi-business commerce and messaging workspace operated by FeederGlobal.
                        Businesses use BizBot to manage catalog, customers, conversations, orders, and related
                        operational records. BizBot keeps each business’s data isolated through server-side
                        membership and business context checks.
                    </p>
                    <p class="text-body">
                        This policy covers personal information processed by BizBot as the service operator.
                        When a business uses BizBot to communicate with its own customers (for example over
                        WhatsApp), that business may also act as an independent controller of customer message
                        and media content it chooses to collect and retain in its workspace.
                    </p>
                </section>

                <section id="information-we-collect" class="space-y-3" aria-labelledby="information-we-collect-heading">
                    <h2 id="information-we-collect-heading" class="text-section-heading">2. Information we collect</h2>
                    <p class="text-body">Depending on how BizBot is used, we may process:</p>
                    <ul class="list-disc space-y-2 pl-5 text-body">
                        <li>
                            <span class="font-medium text-foreground">Account information:</span>
                            name, email address, and a hashed password for workspace or platform-admin users.
                            Password-reset requests store a hashed, expiring token. Team invitations store the
                            invited email address, role, and invitation status for the inviting business.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Business configuration:</span>
                            business name, slug, currency (default LKR), timezone (default Asia/Colombo),
                            membership roles, chatbot settings, business knowledge content, FAQs, and related
                            workspace configuration entered by authorized members.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Operational business records:</span>
                            products and product images, categories, inventory movements, customers (including
                            name and phone), suppliers, purchases, expenses, and draft, proposed, or confirmed
                            orders, including customer fulfilment contact details collected for an order.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Conversation and message data:</span>
                            customer display name and phone where provided by a channel, message content,
                            delivery and read status metadata, internal staff notes, handover events, and
                            related conversation state.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Inbound messaging media:</span>
                            images and audio/voice media downloaded through authenticated provider APIs when a
                            customer sends them on a connected channel, plus related metadata such as MIME type
                            and temporary storage path references. Media may be analyzed (for example image
                            interpretation) or transcribed when those capabilities are enabled for the
                            deployment.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Messaging platform connection data:</span>
                            WhatsApp Business Account identifiers, phone number identifiers, display names,
                            connection status, webhook subscription state, and encrypted access credentials
                            needed to send and receive messages through Meta’s WhatsApp Cloud API (and other
                            connected Meta messaging channels when configured). When a member authorizes
                            BizBot with Facebook Login, we also store the Meta app-scoped user ID so
                            deauthorize and data-deletion callbacks can find the matching connection.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Advertising, attribution, and conversion data:</span>
                            when a business connects Meta ads reporting, we store the ad account identifier,
                            encrypted access credentials, campaign/ad names and identifiers, daily spend
                            figures, and Conversions API dataset settings if enabled. Click-to-WhatsApp,
                            Click-to-Messenger, and Click-to-Instagram referrals may store ad identifiers and
                            click identifiers such as <span class="font-medium text-foreground">ctwa_clid</span>. Instant Form lead ads may
                            store <span class="font-medium text-foreground">leadgen_id</span> and the name, phone, or email submitted on the
                            form when Meta returns those fields. Those first-contact records can be linked to a
                            later order for that business.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Store integration data:</span>
                            when a business connects Shopify or WooCommerce, we store the shop domain,
                            encrypted store credentials, webhook secrets, and product-sync event records
                            for that business.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Usage and technical data:</span>
                            authentication sessions, application logs, queue and cache operational data,
                            AI request telemetry, AI usage/billing ledger entries, security audit events
                            (including IP address and user agent for recorded actions), staff inbox items,
                            and scheduled follow-up records needed to operate and meter the service.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Meta deletion request records:</span>
                            confirmation codes and completion status for data-deletion callbacks, without
                            storing Meta access tokens on the public status page.
                        </li>
                        <li data-testid="privacy-enquiry-data">
                            <span class="font-medium text-foreground">Subscription enquiry data:</span>
                            when you request a subscription from the pricing page we collect your full name,
                            business name, email address, WhatsApp/contact number, the selected plan and quoted
                            price, and any requirements or message you choose to include. Our team uses these
                            details to contact you about the subscription and bank transfer.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Billing verification records:</span>
                            for bank transfers, the bank transaction reference, the amount and currency received,
                            verification timestamps, and the administrator who verified the payment. For card
                            subscriptions through PayHere, PayHere order, payment and subscription identifiers,
                            payment status, amounts, the card type reported by PayHere, and renewal dates.
                            BizBot does not receive or store card numbers, card expiry dates, or card security
                            codes. The name, phone, and address you enter for a PayHere card subscription are
                            forwarded to PayHere and are not stored by BizBot.
                            @if (app(\App\Domain\Marketing\Services\MarketingFeatureCatalog::class)->paymentMode() === 'stripe')
                                For Stripe Checkout, BizBot stores Stripe customer, checkout-session, and
                                payment identifiers and does not receive or store card numbers.
                            @endif
                            Bank-transfer payments may include a payment-slip upload, bank transaction
                            reference, verified amount, and verification timestamps.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Billing notifications:</span>
                            records of billing emails we send or attempt to send to you (recipient, subject,
                            delivery status).
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Optional Feeder integration data:</span>
                            connection tokens and company identifiers when a business connects an optional
                            Feeder integration from within BizBot.
                        </li>
                    </ul>
                    <p class="text-body">
                        Accounts may be created through self-serve registration where enabled, or through
                        authorized onboarding and administration workflows. Business membership is established
                        separately from basic user registration.
                    </p>
                </section>

                <section id="messaging-and-ai" class="space-y-3" aria-labelledby="messaging-and-ai-heading">
                    <h2 id="messaging-and-ai-heading" class="text-section-heading">3. Customer messages, WhatsApp media, and AI processing</h2>
                    <p class="text-body">
                        When a business connects WhatsApp (or another supported Meta messaging channel), Meta
                        delivers inbound customer messages to BizBot’s webhook endpoints. BizBot verifies
                        webhook signatures, stores durable conversation and message records for the owning
                        business, and may queue outbound replies.
                    </p>
                    <p class="text-body">
                        Inbound images and voice messages may be downloaded only through authenticated Graph
                        media adapters (not by fetching arbitrary customer URLs), validated against allow-listed
                        MIME types and size limits, and stored temporarily on a private disk. Successful analysis
                        results may be converted into customer-turn text for the ordinary conversation pipeline
                        (FAQ matching, sales assistance, and soft order-proposal validation). Failed or
                        unsupported media handling may produce a customer-safe explanation and staff handover.
                    </p>
                    <p class="text-body">
                        BizBot may use AI-assisted processing to draft or send customer-facing replies, interpret
                        images when vision is enabled, transcribe audio when a transcription driver is configured
                        and available, extract proposed order details, and support staff review workflows. In the
                        current product architecture, AI text/vision generation is provided through Google Gemini
                        under FeederGlobal’s centralized provider configuration when keys and models are
                        configured. Message content, media-derived interpretation text, and relevant business
                        knowledge/catalog context for the active business may be sent to that AI provider solely
                        to generate responses or structured proposals for that business.
                    </p>
                    <p class="text-body">
                        Live speech-to-text is not claimed as generally available unless a transcription driver
                        is explicitly configured for the deployment. The default transcription configuration is
                        unavailable until FeederGlobal enables a supported driver.
                    </p>
                    <p class="text-body">
                        AI suggestions and proposed orders are not the system of record for confirmed sales,
                        inventory deductions, or payments. Authorized human members validate and persist business
                        outcomes through BizBot’s domain services.
                    </p>
                </section>

                <section id="how-we-use-information" class="space-y-3" aria-labelledby="how-we-use-information-heading">
                    <h2 id="how-we-use-information-heading" class="text-section-heading">4. How we use information</h2>
                    <p class="text-body">We process information to:</p>
                    <ul class="list-disc space-y-2 pl-5 text-body">
                        <li>authenticate users and enforce multi-business access boundaries;</li>
                        <li>provide workspace features such as catalog, customers, conversations, orders, and settings;</li>
                        <li>connect and operate messaging channels requested by a business;</li>
                        <li>process inbound media safely and generate AI-assisted replies or order proposals for the relevant business only;</li>
                        <li>meter AI usage, support billing administration, and maintain service reliability;</li>
                        <li>respond to subscription enquiries, verify bank transfers and card payments, activate and renew subscriptions, and send billing notices such as renewal reminders and failed-payment alerts;</li>
                        <li>secure the platform, prevent abuse, diagnose faults, and comply with legal obligations;</li>
                        <li>respond to privacy, support, and deletion requests.</li>
                    </ul>
                </section>

                <section id="sharing-and-processors" class="space-y-3" aria-labelledby="sharing-and-processors-heading">
                    <h2 id="sharing-and-processors-heading" class="text-section-heading">5. Sharing and third-party service providers</h2>
                    <p class="text-body">
                        We do not sell personal information. We share information only as needed to operate
                        BizBot, including with:
                    </p>
                    <ul class="list-disc space-y-2 pl-5 text-body">
                        <li>
                            <span class="font-medium text-foreground">Meta Platforms</span>
                            for WhatsApp Cloud API / Meta messaging connection, webhook delivery, media
                            download/upload, message send/receive, ads reporting, and conversion events when
                            a business connects those products.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Shopify or WooCommerce</span>
                            when a business connects that store for product pull and webhooks.
                        </li>
                        @if (app(\App\Domain\Marketing\Services\MarketingFeatureCatalog::class)->paymentMode() === 'stripe')
                            <li>
                                <span class="font-medium text-foreground">Stripe</span>
                                when card checkout through Stripe is enabled for the deployment. Stripe processes
                                card details under its own policy.
                            </li>
                        @endif
                        <li>
                            <span class="font-medium text-foreground">Google (Gemini)</span>
                            for AI-assisted reply generation, vision interpretation when enabled, and related
                            structured extraction.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">PayHere (PayHere (Private) Limited)</span>
                            when you choose a card subscription. PayHere processes your card payment and the
                            billing details you enter on its checkout page under its own privacy policy, and
                            sends BizBot payment status notifications.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Email delivery providers</span>
                            used to send billing notifications, when billing email is enabled for the deployment.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Infrastructure providers</span>
                            used to host BizBot, including database, cache/queue, object/file storage, and
                            application hosting components required to run the production service.
                        </li>
                        <li>
                            <span class="font-medium text-foreground">Feeder systems</span>
                            when a business explicitly connects an optional Feeder integration.
                        </li>
                        <li>
                            Professional advisers or authorities where disclosure is required by law or necessary
                            to protect the rights, security, or integrity of BizBot, its users, or others.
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
                        BizBot retains account, business, conversation, order, and related operational records
                        for as long as needed to provide the service, preserve historical business integrity,
                        meet billing/audit needs, and handle disputes or legal requirements. A single fixed
                        retention period for all record types is not published in this policy because retention
                        depends on the record type, business relationship, and legal or operational needs.
                    </p>
                    <p class="text-body">
                        Subscription enquiries, payment verification records, and billing notification records are
                        retained as billing and audit records. A specific retention period for these records has
                        not yet been set by FeederGlobal; until it is published here, they are kept for as long as
                        needed for billing, accounting, dispute handling, and legal obligations, and you may request
                        deletion of enquiry details that are not required for those purposes.
                    </p>
                    <p class="text-body">
                        Temporary inbound chat media files are stored on a private disk and are intended for
                        short-lived operational use. The application configuration default for inbound media
                        retention is
                        {{ (int) config('BizBot.media.inbound_retention_hours', 72) }}
                        hours and may be changed per deployment. A scheduled purge command can delete expired
                        inbound media files by path age. Conversation text and analysis metadata retained in the
                        database may outlive the temporary media binary.
                    </p>
                    <p class="text-body">
                        Where master data such as products, categories, suppliers, or customers has been
                        referenced by historical records, BizBot generally soft-deactivates rather than
                        permanently erasing those records, so historical transactions remain understandable.
                    </p>
                    <p class="text-body">
                        We apply technical and organizational measures appropriate to the service, including
                        hashed passwords, encrypted messaging credentials at rest, server-side authorization,
                        CSRF protection on browser session routes, signed webhook verification for Meta
                        callbacks, private storage for inbound media and product images, and separation of
                        tenant data by business membership. No method of transmission or storage is perfectly
                        secure, and we do not claim absolute security or any specific compliance certification
                        (including GDPR certification) in this policy.
                    </p>
                </section>

                <section id="your-rights" class="space-y-3" aria-labelledby="your-rights-heading">
                    <h2 id="your-rights-heading" class="text-section-heading">7. Your privacy rights</h2>
                    <p class="text-body">
                        Subject to applicable law and the nature of your relationship with BizBot, you may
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
                        To request deletion of personal information associated with a BizBot user account,
                        business workspace, or customer messaging record processed by BizBot:
                    </p>
                    <ol class="list-decimal space-y-2 pl-5 text-body">
                        <li>
                            Send a written deletion request to FeederGlobal using the privacy contact method
                            described in the Contact section below.
                        </li>
                        <li>
                            Include the email address used for the BizBot account (if any), the business name,
                            and enough detail to identify the data in scope (for example a WhatsApp phone number
                            or conversation reference).
                        </li>
                        <li>
                            FeederGlobal will review the request, verify authority where needed, and confirm
                            what can be deleted, anonymized, deactivated, or retained for legitimate operational
                            or legal reasons.
                        </li>
                    </ol>
                    <p class="text-body">
                        If you authorized BizBot with Facebook Login, you can also remove the app from
                        Facebook Apps and Websites and send a data deletion request. Meta then calls BizBot’s
                        signed deauthorize and data-deletion callbacks. Those callbacks clear Facebook Login
                        credentials and pending authorization sessions for the matching Meta app-scoped user.
                        The deletion callback returns a confirmation code and a status page that explains
                        what was cleared.
                    </p>
                    <p class="text-body">
                        Conversation, order, customer, and billing records belong to the business workspace
                        and are retained so historical transactions remain understandable, unless a verified
                        deletion request covering those records is completed through the contact process
                        above. Manual WhatsApp, ads, or store tokens that were pasted without Facebook Login
                        are not matched by the Meta user ID in those callbacks; disconnect those channels in
                        the workspace or use the written request process.
                    </p>
                </section>

                <section id="contact" class="space-y-3" aria-labelledby="contact-heading">
                    <h2 id="contact-heading" class="text-section-heading">9. Contact for privacy inquiries</h2>
                    <p class="text-body">
                        Privacy inquiries and requests to access, correct, or delete information should be
                        directed to FeederGlobal, the operator of BizBot.
                    </p>
                    @php
                        $privacyEmail = \App\Support\Brand::privacyContactEmail();
                    @endphp
                    @if ($privacyEmail)
                        <p class="text-body" data-testid="privacy-contact-email">
                            Email privacy requests to
                            <a class="font-medium text-primary-700 hover:underline" href="mailto:{{ $privacyEmail }}">{{ $privacyEmail }}</a>
                            and clearly mark the message as a privacy request.
                        </p>
                    @else
                        <p class="text-body" data-testid="privacy-contact-missing">
                            A dedicated privacy contact email address has not yet been published in application
                            configuration. Until FeederGlobal publishes it for BizBot, submit privacy or deletion
                            requests through your FeederGlobal account representative or the commercial support
                            channel provided with your BizBot subscription, and clearly mark the message as a
                            privacy request.
                        </p>
                    @endif
                </section>

                <section id="updates" class="space-y-3" aria-labelledby="updates-heading">
                    <h2 id="updates-heading" class="text-section-heading">10. Policy updates</h2>
                    <p class="text-body">
                        We may update this Privacy Policy from time to time. The effective date at the top of
                        this page will be revised when changes are published. Continued use of BizBot after an
                        update means the revised policy applies to subsequent processing, except where
                        applicable law requires additional notice or consent.
                    </p>
                </section>
            </article>

            <div class="mt-8">
                @include('pages.partials.legal-footer-links', ['showSignIn' => true])
            </div>
        </x-layout.content-container>
    </div>
@endsection

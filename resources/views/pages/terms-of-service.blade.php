@extends('layouts.guest')

@section('title', 'Terms of Service · '.\App\Support\Brand::productName())
@section('meta_description', 'Terms of Service for BizBot by FeederGlobal: account responsibilities, permitted use, messaging integrations, AI-assisted features, billing foundations, and service limitations.')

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

            <article class="auth-panel space-y-8" aria-labelledby="terms-of-service-title">
                <header class="space-y-3 border-b border-border pb-6">
                    <h1 id="terms-of-service-title" class="text-page-title">Terms of Service</h1>
                    <p class="text-body text-muted">
                        These Terms of Service (“Terms”) govern access to and use of BizBot by FeederGlobal
                        (“BizBot”, “we”, “us”, “FeederGlobal”). By creating an account, signing in, or otherwise
                        using BizBot, you agree to these Terms and the
                        <a href="{{ route('privacy-policy') }}" class="font-medium text-primary-700 hover:underline">Privacy Policy</a>.
                    </p>
                    <p class="text-helper">
                        <span class="font-medium text-foreground">Effective date:</span>
                        31 December 2026
                    </p>
                </header>

                <nav aria-label="Terms of Service sections" class="space-y-2">
                    <p class="text-label">On this page</p>
                    <ul class="grid gap-2 text-sm text-primary-700 sm:grid-cols-2">
                        <li><a class="hover:underline" href="#service">The BizBot service</a></li>
                        <li><a class="hover:underline" href="#accounts">Accounts and access</a></li>
                        <li><a class="hover:underline" href="#responsibilities">Your responsibilities</a></li>
                        <li><a class="hover:underline" href="#prohibited-use">Prohibited use</a></li>
                        <li><a class="hover:underline" href="#customer-data">Business and customer data</a></li>
                        <li><a class="hover:underline" href="#integrations">Third-party integrations</a></li>
                        <li><a class="hover:underline" href="#ai">AI-assisted features</a></li>
                        <li><a class="hover:underline" href="#billing">Plans, metering, and payment</a></li>
                        <li><a class="hover:underline" href="#availability">Availability and changes</a></li>
                        <li><a class="hover:underline" href="#ip">Intellectual property</a></li>
                        <li><a class="hover:underline" href="#suspension">Suspension and termination</a></li>
                        <li><a class="hover:underline" href="#liability">Liability limitations</a></li>
                        <li><a class="hover:underline" href="#contact">Contact</a></li>
                    </ul>
                </nav>

                <section id="service" class="space-y-3" aria-labelledby="service-heading">
                    <h2 id="service-heading" class="text-section-heading">1. The BizBot service</h2>
                    <p class="text-body">
                        BizBot is a multi-business commerce and messaging workspace. Authorized members can
                        manage catalog and inventory records, customers, conversations, proposed and confirmed
                        orders, fulfilment and payment records where enabled, expenses and purchases, chatbot
                        settings and knowledge, and messaging-channel connections for a business they belong to.
                    </p>
                    <p class="text-body">
                        BizBot enforces multi-business isolation server-side: access to a business’s records
                        depends on authenticated membership and business context, not on client-supplied business
                        identifiers. Defaults used by the product include currency
                        <span class="font-medium text-foreground">LKR</span> and timezone
                        <span class="font-medium text-foreground">Asia/Colombo</span> unless configured otherwise
                        for a business.
                    </p>
                </section>

                <section id="accounts" class="space-y-3" aria-labelledby="accounts-heading">
                    <h2 id="accounts-heading" class="text-section-heading">2. Accounts and access</h2>
                    <p class="text-body">
                        You must provide accurate account information and keep credentials confidential. You are
                        responsible for activity under your account. Workspace access requires an authenticated
                        session and, for business-scoped features, verified membership in that business.
                    </p>
                    <p class="text-body">
                        Platform administration (system admin) is a separate capability and is never granted by
                        ordinary business membership roles. FeederGlobal may provision, restrict, or remove
                        accounts and memberships as needed to operate the service securely.
                    </p>
                    <p class="text-body">
                        Where self-serve registration is enabled, registering creates a user account only.
                        Creating or joining a business workspace is a separate step and is not invented
                        automatically for you.
                    </p>
                    <p class="text-body">
                        You may reset a forgotten password through the emailed reset process. Business
                        owners may invite team members and assign the owner, manager, or agent role for
                        that business. Invitations do not grant access until the invited account accepts.
                    </p>
                </section>

                <section id="responsibilities" class="space-y-3" aria-labelledby="responsibilities-heading">
                    <h2 id="responsibilities-heading" class="text-section-heading">3. Your responsibilities</h2>
                    <p class="text-body">You agree to:</p>
                    <ul class="list-disc space-y-2 pl-5 text-body">
                        <li>use BizBot only for lawful business purposes and in accordance with these Terms;</li>
                        <li>ensure that people you invite or authorize as members act in compliance with these Terms;</li>
                        <li>
                            obtain any notices, consents, and lawful bases required for customer messaging,
                            marketing, and processing of customer personal data through channels you connect;
                        </li>
                        <li>
                            keep catalog, pricing, stock, customer, and fulfilment information accurate for the
                            operations you run through BizBot;
                        </li>
                        <li>
                            review AI-assisted suggestions and proposed orders before relying on them for
                            customer commitments;
                        </li>
                        <li>
                            comply with Meta, WhatsApp, and other third-party platform rules that apply to
                            channels you connect.
                        </li>
                    </ul>
                </section>

                <section id="prohibited-use" class="space-y-3" aria-labelledby="prohibited-use-heading">
                    <h2 id="prohibited-use-heading" class="text-section-heading">4. Prohibited use</h2>
                    <p class="text-body">You must not:</p>
                    <ul class="list-disc space-y-2 pl-5 text-body">
                        <li>attempt to access another business’s data or bypass authentication or authorization controls;</li>
                        <li>probe, scan, or overload the service except through authorized security testing agreed with FeederGlobal;</li>
                        <li>upload malware, or use BizBot to distribute spam, fraud, or illegal content;</li>
                        <li>misrepresent AI-generated output as a confirmed sale, payment, shipment, or stock commitment when BizBot has not recorded that outcome;</li>
                        <li>reverse engineer the service except to the limited extent permitted by applicable law;</li>
                        <li>resell or provide BizBot as a competing hosted service without FeederGlobal’s prior written agreement.</li>
                    </ul>
                </section>

                <section id="customer-data" class="space-y-3" aria-labelledby="customer-data-heading">
                    <h2 id="customer-data-heading" class="text-section-heading">5. Business and customer data responsibilities</h2>
                    <p class="text-body">
                        Content and records you or your customers place in a business workspace (including
                        catalog data, customer details, messages, media, orders, and operational notes) remain
                        associated with that business. You are responsible for the lawfulness and accuracy of
                        that content and for how your business uses it.
                    </p>
                    <p class="text-body">
                        FeederGlobal processes such data to provide BizBot as described in the Privacy Policy.
                        Where master data has been referenced by historical records, BizBot may soft-deactivate
                        rather than hard-delete it so historical transactions remain understandable.
                    </p>
                </section>

                <section id="integrations" class="space-y-3" aria-labelledby="integrations-heading">
                    <h2 id="integrations-heading" class="text-section-heading">6. Third-party integrations</h2>
                    <p class="text-body">
                        BizBot can connect to third-party platforms you choose to enable, including Meta’s
                        WhatsApp Cloud API and related Meta messaging products when configured, Meta ads
                        reporting and Conversions API when enabled, Shopify or WooCommerce store sync when
                        connected, Google Gemini for AI-assisted features when enabled,
                        @if (app(\App\Domain\Marketing\Services\MarketingFeatureCatalog::class)->paymentMode() === 'stripe')
                            Stripe for card billing when that mode is enabled,
                        @elseif (app(\App\Domain\Marketing\Services\MarketingFeatureCatalog::class)->paymentMode() === 'payhere')
                            PayHere for card billing when that mode is enabled,
                        @endif
                        infrastructure providers that host
                        the service, and optional Feeder integrations when a business explicitly connects them.
                    </p>
                    <p class="text-body">
                        If you remove BizBot from Facebook Apps and Websites, Meta may notify BizBot through
                        deauthorize and data-deletion callbacks. Those callbacks clear matching Facebook Login
                        credentials. They do not by themselves erase the business workspace’s historical
                        conversation, order, customer, or billing records. See the Privacy Policy for the
                        deletion request process.
                    </p>
                    <p class="text-body">
                        Third-party services are governed by their own terms and privacy policies. FeederGlobal
                        does not control Meta outages, Graph API policy changes, WhatsApp messaging windows,
                        provider rate limits, or Google AI availability. Features that depend on those providers
                        may be limited, delayed, or unavailable without breach of these Terms solely because of
                        third-party conditions.
                    </p>
                </section>

                <section id="ai" class="space-y-3" aria-labelledby="ai-heading">
                    <h2 id="ai-heading" class="text-section-heading">7. AI-assisted features</h2>
                    <p class="text-body">
                        BizBot may use AI to draft customer-facing replies, interpret inbound media when vision
                        or transcription capabilities are enabled for the deployment, match FAQs, and extract
                        structured order proposals. AI output is assistance only. AI is not the system of record
                        for confirming sales, deducting inventory, collecting payment, or mutating finance records.
                    </p>
                    <p class="text-body">
                        Authorized authenticated business members remain responsible for confirming orders and
                        other operational outcomes through BizBot’s domain workflows. You should not treat AI
                        suggestions as guaranteed accuracy regarding product identity, stock, pricing, or
                        customer intent.
                    </p>
                </section>

                <section id="billing" class="space-y-3" aria-labelledby="billing-heading">
                    <h2 id="billing-heading" class="text-section-heading">8. Plans, metering, and payment</h2>
                    <p class="text-body">
                        BizBot includes AI usage metering and billing-plan assignment foundations operated by
                        FeederGlobal. A business may be assigned a plan that includes allowance units and optional
                        extra-unit rates. When eligibility enforcement is enabled for a deployment, AI generation
                        may be withheld if a business has no active plan or has exhausted a hard-capped allowance.
                    </p>
                    @php
                        $termsPaymentMode = app(\App\Domain\Marketing\Services\MarketingFeatureCatalog::class)->paymentMode();
                    @endphp
                    <p class="text-body" data-testid="terms-payment-methods">
                        @if ($termsPaymentMode === 'stripe')
                            Subscriptions are paid through Stripe-hosted Checkout. Card details are handled by Stripe
                            and are not stored by BizBot.
                        @elseif ($termsPaymentMode === 'payhere')
                            Subscriptions can be paid monthly by card through PayHere, a third-party payment gateway,
                            or by bank transfer. Card details are entered on PayHere’s hosted page and are not stored
                            by BizBot.
                        @else
                            Subscriptions are paid by bank transfer following an enquiry. FeederGlobal activates a
                            subscription only after manually verifying that the exact quoted amount was received.
                        @endif
                    </p>
                    @if ($termsPaymentMode === 'payhere')
                        <ul class="list-disc space-y-1 pl-5 text-body">
                            <li>
                                <strong>Recurring authorization.</strong> By starting a card subscription you authorize
                                PayHere to charge the displayed monthly amount to your card once every month until you
                                cancel automatic renewal.
                            </li>
                            <li>
                                <strong>Renewal.</strong> Each successful, verified payment extends your subscription by
                                one month from the end of your current paid period.
                            </li>
                            <li>
                                <strong>Failed payments.</strong> A failed charge does not extend your subscription.
                                PayHere may retry failed charges. Paid access ends at the end of the last paid period;
                                automated AI replies pause until a payment succeeds.
                            </li>
                            <li>
                                <strong>Cancellation.</strong> You can cancel automatic renewal from your billing page.
                                Cancellation stops future charges; access continues until the end of the period already
                                paid for.
                            </li>
                        </ul>
                    @endif
                    @if ($termsPaymentMode !== 'stripe')
                        <p class="text-body">
                            <strong>Bank transfer.</strong> Bank-transfer subscriptions are activated only after
                            FeederGlobal verifies that the exact quoted amount was received in its bank account, and
                            they do not renew automatically. Underpayments and overpayments are not activated until
                            resolved with you.
                        </p>
                    @endif
                    <p class="text-body">
                        Refunds, chargebacks, invoicing, and tax treatment—where applicable—are handled under the
                        commercial arrangement FeederGlobal provides for your account. Those commercial terms are not
                        invented by this page; ask FeederGlobal for the agreement that applies to you.
                    </p>
                </section>

                <section id="availability" class="space-y-3" aria-labelledby="availability-heading">
                    <h2 id="availability-heading" class="text-section-heading">9. Service availability and changes</h2>
                    <p class="text-body">
                        We aim to keep BizBot available and reliable, but we do not guarantee uninterrupted or
                        error-free operation. We may modify, suspend, or discontinue features, including
                        experimental or incomplete messaging-channel onboarding paths, with reasonable notice
                        where practical.
                    </p>
                    <p class="text-body">
                        Maintenance, security updates, queue processing delays, and dependency outages can affect
                        webhook ingestion, AI replies, and outbound message delivery.
                    </p>
                </section>

                <section id="ip" class="space-y-3" aria-labelledby="ip-heading">
                    <h2 id="ip-heading" class="text-section-heading">10. Intellectual property</h2>
                    <p class="text-body">
                        FeederGlobal and its licensors own BizBot’s software, branding, and documentation.
                        These Terms do not transfer ownership of BizBot to you. You retain rights in content you
                        submit to your workspace, and you grant FeederGlobal a limited licence to host, process,
                        transmit, and display that content solely to operate BizBot for you.
                    </p>
                </section>

                <section id="suspension" class="space-y-3" aria-labelledby="suspension-heading">
                    <h2 id="suspension-heading" class="text-section-heading">11. Suspension and termination</h2>
                    <p class="text-body">
                        FeederGlobal may suspend or terminate access if you materially breach these Terms, create
                        security risk, fail to meet applicable commercial obligations, or if continued operation
                        would violate law or third-party platform rules. You may stop using BizBot at any time.
                        Provisions that by nature should survive (including intellectual property, liability
                        limitations, and data responsibilities) continue after termination.
                    </p>
                </section>

                <section id="liability" class="space-y-3" aria-labelledby="liability-heading">
                    <h2 id="liability-heading" class="text-section-heading">12. Disclaimers and liability limitations</h2>
                    <p class="text-body">
                        BizBot is provided on an “as available” basis to the fullest extent permitted by
                        applicable law. FeederGlobal does not warrant that AI outputs, third-party messaging
                        delivery, or catalog matches are complete or error-free.
                    </p>
                    <p class="text-body">
                        To the fullest extent permitted by applicable law, FeederGlobal is not liable for
                        indirect, incidental, special, consequential, or lost-profit damages arising from use of
                        BizBot, third-party platforms, or reliance on AI-assisted suggestions. FeederGlobal’s
                        aggregate liability arising out of these Terms is limited to the amounts you paid to
                        FeederGlobal for BizBot in the three (3) months before the claim, or if you have paid
                        nothing, to the minimum amount required by applicable law.
                    </p>
                    <p class="text-body">
                        Nothing in these Terms excludes liability that cannot be excluded under applicable law.
                        A governing-law and venue clause has not been published in application configuration; the
                        commercial agreement FeederGlobal provides for your account may specify jurisdiction.
                    </p>
                </section>

                <section id="contact" class="space-y-3" aria-labelledby="contact-heading">
                    <h2 id="contact-heading" class="text-section-heading">13. Changes and contact</h2>
                    <p class="text-body">
                        We may update these Terms from time to time. The effective date above will change when
                        updates are published. Continued use of BizBot after an update constitutes acceptance of
                        the revised Terms, except where applicable law requires additional notice or consent.
                    </p>
                    <p class="text-body">
                        Questions about these Terms should be directed to FeederGlobal through the commercial
                        support channel provided with your BizBot subscription or account relationship. A
                        dedicated public legal contact email and registered office address have not yet been
                        published in application configuration.
                    </p>
                    <p class="text-body">
                        Related:
                        <a href="{{ route('privacy-policy') }}" class="font-medium text-primary-700 hover:underline">Privacy Policy</a>.
                    </p>
                </section>
            </article>

            <div class="mt-8">
                @include('pages.partials.legal-footer-links', ['showSignIn' => true])
            </div>
        </x-layout.content-container>
    </div>
@endsection

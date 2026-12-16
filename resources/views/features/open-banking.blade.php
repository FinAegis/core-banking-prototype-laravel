@extends('layouts.public')

@section('title', 'Open Banking Modules - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Open Banking Modules - ' . config('brand.name', 'Zelta'),
        'description' => 'A reference implementation of open banking modelled on the European Union\'s second Payment Services Directive. It covers the consent lifecycle, account information and payment initiation, and formats for Berlin Group NextGenPSD2 and the United Kingdom Open Banking standard. It runs in demo mode and has no live bank connections.',
        'keywords' => 'Open Banking, Payment Services Directive, account information service, payment initiation service, consent lifecycle, Berlin Group, NextGenPSD2, UK Open Banking, third-party providers, payment initiation, account information, reference implementation',
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Open Banking', 'url' => url('/features/open-banking')]
    ]" />
@endsection

@section('content')

    <x-site.hero title="Open Banking">
        <x-slot:before>
            <p class="text-sm text-slate-400">Reference implementation</p>
        </x-slot:before>
        <p>
            These modules show how open banking works under the European Union's second Payment Services Directive. Third-party providers read account data or start payments only after the customer gives consent. Responses can follow the Berlin Group NextGenPSD2 format or the United Kingdom Open Banking format. This is a reference implementation at the message and logic layer. It runs in demo mode, is switched off on the production site and has no live bank connections. They do not by themselves make a deployment compliant.
        </p>
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Get Started
            </a>
            <a href="#adapters" class="btn-outline btn-lg">
                View Adapters
            </a>
        </x-slot:actions>
    </x-site.hero>

    <!-- Consent Lifecycle -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Consent Lifecycle</h2>
            <p class="site-lead max-w-2xl mb-12">
                Every data request and every payment needs a consent that the customer gave and that can be audited. A consent is created, then authorised, and finally expires or is revoked.
            </p>

            <div class="max-w-2xl space-y-6">
                <div class="flex items-start gap-5">
                    <span class="step-num">1</span>
                    <div class="pt-1">
                        <h3 class="font-display text-lg font-bold mb-1">Create Consent</h3>
                        <p class="text-slate-500 text-sm">The third-party provider asks for a consent. The request names the data it wants, such as accounts, balances or transactions, and an expiry date. The provider uses the returned consent identifier in every later request.</p>
                    </div>
                </div>
                <div class="flex items-start gap-5">
                    <span class="step-num">2</span>
                    <div class="pt-1">
                        <h3 class="font-display text-lg font-bold mb-1">Authorize Consent</h3>
                        <p class="text-slate-500 text-sm">The customer approves the consent. Its status then changes to AUTHORISED. The customer can also reject it.</p>
                    </div>
                </div>
                <div class="flex items-start gap-5">
                    <span class="step-num">3</span>
                    <div class="pt-1">
                        <h3 class="font-display text-lg font-bold mb-1">Use Consent</h3>
                        <p class="text-slate-500 text-sm">An authorised consent allows account queries and payment requests. Each use is logged with the time and the provider's identity, which gives a full audit trail.</p>
                    </div>
                </div>
                <div class="flex items-start gap-5">
                    <span class="step-num">4</span>
                    <div class="pt-1">
                        <h3 class="font-display text-lg font-bold mb-1">Expire or Revoke</h3>
                        <p class="text-slate-500 text-sm">A consent expires on its date. The customer can also revoke it at any time. After that, every request that uses it is rejected.</p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- AISP & PISP -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Account Information and Payment Initiation</h2>
            <p class="site-lead max-w-2xl mb-12">
                The two modules follow the account information and payment initiation roles from the directive. Each one needs its own consent permission.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-2xl font-bold mb-2">Account Information</h3>
                    <p class="text-slate-500 mb-5">This module gives read-only access to account data when a consent allows it. It returns the list of accounts, the balances and the transaction history.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>List of accounts with international account number and currency</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Current and available balances</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Transaction history for a date range</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>A daily limit on how often a consent can be used</li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-2xl font-bold mb-2">Payment Initiation</h3>
                    <p class="text-slate-500 mb-5">This module lets a provider start a payment for the customer. It checks the consent before it accepts the request. The payment and its status are simulated, and no money moves.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Payment requests with an end-to-end identifier</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Consent check before the request is accepted</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>An endpoint to check the payment status</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Every request is logged against the consent</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Adapters -->
    <section id="adapters" class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Format Adapters</h2>
            <p class="site-lead max-w-2xl mb-12">
                The adapters format responses for the two main open banking standards. You can switch the format without changing your business logic.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-4">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                        </div>
                        <h3 class="font-display text-xl font-bold">Berlin Group NextGenPSD2</h3>
                    </div>
                    <p class="text-slate-500 mb-4">This adapter shapes responses like the NextGenPSD2 framework that many European banks use. It covers accounts, balances, transactions, consents, payments and errors.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Consent responses</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Account information and payment responses</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Error responses in the standard format</li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <div class="flex items-center mb-4">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 21v-4m0 0V5a2 2 0 012-2h6.5l1 1H21l-3 6 3 6h-8.5l-1-1H5a2 2 0 00-2 2zm9-13.5V9"></path></svg>
                        </div>
                        <h3 class="font-display text-xl font-bold">United Kingdom Open Banking</h3>
                    </div>
                    <p class="text-slate-500 mb-4">This adapter shapes responses like version 3.1 of the Open Banking Read/Write API in the United Kingdom. Banks and third-party providers in the United Kingdom use this specification.</p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Account and transaction resources</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Domestic payment resources</li>
                        <li class="flex items-start"><svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>Account access consent resources</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Security -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Security and Controls</h2>
            <p class="site-lead max-w-2xl mb-12">
                The modules check who the provider is and whether its consent is valid. These checks run on every API call.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <div class="card-feature !p-8">
                    <div class="icon-box mb-4">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path></svg>
                    </div>
                    <h3 class="font-display font-bold text-lg mb-2">Provider Certificates</h3>
                    <p class="text-slate-500 text-sm">Each third-party provider registers with a certificate issued under the European Union rules on electronic identification and trust services. The module stores it and checks that it is a well-formed certificate. It does not yet check it against the European Union trust lists.</p>
                </div>
                <div class="card-feature !p-8">
                    <div class="icon-box mb-4">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"></path></svg>
                    </div>
                    <h3 class="font-display font-bold text-lg mb-2">Consent Enforcement</h3>
                    <p class="text-slate-500 text-sm">Every account information and payment request goes through the consent check. A consent that has expired, was revoked or does not cover the request is refused at once.</p>
                </div>
                <div class="card-feature !p-8">
                    <div class="icon-box mb-4">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path></svg>
                    </div>
                    <h3 class="font-display font-bold text-lg mb-2">Frequency Limiting</h3>
                    <p class="text-slate-500 text-sm">Each consent has a daily limit on how often it can be used. The default is four times a day, modelled on the European Banking Authority guidelines under the directive.</p>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Study Open Banking in the Sandbox">
        The consent engine, the adapters and the consent checks are included. They do not by themselves make a deployment compliant.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">Create a Sandbox Account</a>
            <a href="{{ route('developers') }}" class="btn-outline-dark btn-lg">View API Docs</a>
        </x-slot:actions>
    </x-site.cta>

@endsection

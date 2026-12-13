@extends('layouts.public')

@section('title', config('brand.name', 'Zelta') . ' - Open Source Core Banking Infrastructure')

@section('seo')
    @include('partials.seo', [
        'title' => config('brand.name', 'Zelta') . ' - Open Source Core Banking Infrastructure',
        'description' => config('brand.name', 'Zelta') . ' is an open-source reference platform for core banking, built with Laravel. Its modules cover SEPA payments, lending, compliance tooling, digital assets and AI agents.',
        'keywords' => config('brand.name', 'Zelta') . ', open source banking, core banking reference platform, ISO 20022, open banking, SEPA, Interledger, microfinance, event sourcing, decentralised finance, regulatory reporting, banking API, Laravel fintech, Model Context Protocol',
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="organization" />
    <x-schema type="website" />
@endsection

@php
    $brand = config('brand.name', 'Zelta');

    /*
     * One outgoing SEPA payment as the connector records it. The statuses are
     * the real ones from App\Domain\Sepa\Enums\SepaPaymentStatus; the payment
     * itself is an example from the built-in CENTROlink simulator.
     */
    $journal = [
        ['time' => '09:14:02', 'step' => 'Payee name checked', 'text' => 'The name matches the account.', 'status' => 'Passed', 'tone' => 'neutral'],
        ['time' => '09:14:02', 'step' => 'Sanctions list checked', 'text' => 'The payee is not on the list, so the payment can go.', 'status' => 'Passed', 'tone' => 'neutral'],
        ['time' => '09:14:03', 'step' => 'Booked in the ledger', 'text' => 'The customer account is debited €1,250.00.', 'status' => 'Pending', 'tone' => 'wait'],
        ['time' => '09:14:03', 'step' => 'Sent to CENTROlink', 'text' => 'The payment leaves as an ISO 20022 message.', 'status' => 'Submitted', 'tone' => 'wait'],
        ['time' => '09:14:09', 'step' => 'Settled', 'text' => 'The payment system confirms the transfer.', 'status' => 'Settled', 'tone' => 'done'],
    ];

    $facts = [
        ['value' => (string) config('brand.domain_count'), 'label' => 'domain modules in one codebase'],
        ['value' => '43', 'label' => 'domains in the GraphQL API'],
        ['value' => '1,000+', 'label' => 'API routes, described in OpenAPI'],
        ['value' => 'Free', 'label' => 'Apache 2.0 licence'],
    ];

    $mcpToolCount = count((array) config('mcp.tools'));

    $moduleGroups = [
        'Payments' => [
            ['route' => 'features.show', 'slug' => 'payment-rails', 'anchor' => 'sepa', 'title' => 'SEPA Payments', 'desc' => 'The SEPA connector sends and receives euro transfers and instant payments through CENTROlink, the payment system of the Bank of Lithuania. Every payment is booked in the ledger. Every customer is checked against a sanctions list each day, and ordinary payments are also checked one by one. It works against a built-in simulator and has no live connection.'],
            ['route' => 'features.show', 'slug' => 'mobile-payments', 'title' => 'Mobile Payments', 'desc' => 'The mobile backend signs people in with passkeys and sends push notifications. The person holds the wallet keys, and the server never sees them. The wallet sends stablecoins on Polygon, Base, Arbitrum and Solana. Network fees are sponsored, so people do not need to hold gas tokens.'],
            ['route' => 'features.show', 'slug' => 'x402-protocol', 'title' => 'x402 Micropayments', 'desc' => 'An API can ask for a small USDC payment before it answers a request. Payments run on Base, Ethereum, Avalanche and Solana. AI agents pay per call within their own spending limits.'],
            ['route' => 'features.show', 'slug' => 'bank-integration', 'title' => 'Banking API Patterns', 'desc' => 'The banking modules follow open banking API patterns. They include adapters for third-party services such as Ondato identity checks, Chainalysis sanctions screening and card issuers. These are integration adapters, with no partnership or endorsement implied.'],
        ],
        'Accounts and ledger' => [
            ['route' => 'features.show', 'slug' => 'settlements', 'title' => 'Event-Sourced Ledger', 'desc' => 'Every transaction is stored as an event that cannot change. You can rebuild an account as it was at any point in time and replay its history.'],
            ['route' => 'features.show', 'slug' => 'multi-asset', 'title' => 'Multi-Asset Accounts', 'desc' => 'One account can hold balances in several currencies, crypto assets and commodities. The module converts between them and tracks the portfolio.'],
            ['route' => 'gcu', 'slug' => null, 'title' => 'Global Currency Unit Demo', 'desc' => 'The Global Currency Unit demo shows a unit valued against a basket of currencies and gold. It is a software demonstration, and its basket votes are simulated.'],
            ['route' => 'features.show', 'slug' => 'governance', 'title' => 'Governance Module', 'desc' => 'The governance module runs proposals and weighted votes. The Global Currency Unit demo uses it with simulated basket votes.'],
        ],
        'Compliance and privacy' => [
            ['route' => 'features.show', 'slug' => 'regtech-compliance', 'title' => 'Regulatory Reporting Tooling', 'desc' => 'The reporting modules build reports in the formats that European Union and international rules ask for, such as the Markets in Crypto-Assets Regulation and the Travel Rule. They check formats and do not connect to any regulator.'],
            ['route' => 'features.show', 'slug' => 'privacy-identity', 'title' => 'Privacy and Identity', 'desc' => 'Zero-knowledge proofs let a person prove an identity fact without showing documents. The module also issues verifiable credentials and splits keys with Shamir secret sharing. Private RAILGUN transfers are moving onto the device and are not live yet.'],
        ],
        'Digital assets and AI agents' => [
            ['route' => 'features.show', 'slug' => 'crosschain-defi', 'title' => 'Cross-Chain and Decentralised Finance', 'desc' => 'Bridge adapters connect to Wormhole, LayerZero and Axelar. The module works with Ethereum-compatible networks and Solana, and it can route swaps across decentralised exchanges. These are integration adapters, with no partnership or endorsement implied.'],
            ['route' => 'features.show', 'slug' => 'mcp', 'title' => 'Model Context Protocol Server', 'desc' => 'Claude Desktop, Cursor and other Model Context Protocol clients can connect to the server. The catalog has ' . $mcpToolCount . ' tools. On the public server at mcp.zelta.app, the tools that move money inside the platform are switched off. Each sign-in token has a spending limit, and a repeated write never runs twice.'],
            ['route' => 'ai-framework', 'slug' => null, 'title' => 'AI Agent Protocol', 'desc' => 'AI agents can find each other and trade through Google\'s Agent2Agent protocol. Escrow and spending limits keep each agent within its budget.'],
        ],
        'Developer platform' => [
            ['route' => 'features.show', 'slug' => 'api', 'title' => 'REST, GraphQL and OpenAPI', 'desc' => 'The REST API is described in OpenAPI. GraphQL covers 43 domains and supports live subscriptions. Webhooks report events to your own systems.'],
            ['route' => 'features.show', 'slug' => 'baas-platform', 'title' => 'Banking-as-a-Service', 'desc' => 'Partners can run the platform under their own brand. The module generates client libraries, embeddable widgets and usage-based bills for each partner.'],
        ],
    ];
@endphp

@section('content')

    {{-- ═══ Hero: what it is, and one payment as the ledger stores it ═══ --}}
    <section class="relative bg-fa-navy overflow-hidden">
        <div class="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 pt-16 pb-20 lg:pt-24 lg:pb-28">
            <div class="grid lg:grid-cols-12 gap-14 lg:gap-12 items-center">
                <div class="lg:col-span-6">
                    <h1 class="font-display text-[2.5rem] leading-[1.08] sm:text-6xl lg:text-[4rem] font-extrabold tracking-[-0.03em] text-white">
                        Open-source core banking software for developers
                    </h1>
                    <p class="mt-6 text-lg sm:text-xl leading-relaxed text-slate-300 max-w-xl">
                        {{ $brand }} is an open-source reference platform for core banking. Every money movement is stored as an event, so you can replay and audit the history of any account.
                    </p>
                    <p class="mt-4 text-base leading-relaxed text-slate-400 max-w-xl">
                        Its {{ config('brand.domain_count') }} modules cover accounts, SEPA payments, lending, compliance tooling, digital assets and AI agents. You can study the code, try the demo, or reuse the modules in your own product.
                    </p>

                    <div class="mt-9 flex flex-col sm:flex-row gap-3">
                        <a href="{{ route('register') }}" class="inline-flex items-center justify-center px-7 py-3.5 rounded-lg bg-blue-500 text-white font-semibold hover:bg-blue-400 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-300 focus-visible:ring-offset-2 focus-visible:ring-offset-fa-navy transition-colors">
                            Try the Sandbox
                        </a>
                        <a href="{{ config('brand.github_url') }}" target="_blank" rel="noopener" class="inline-flex items-center justify-center gap-2 px-7 py-3.5 rounded-lg border border-white/20 text-white font-semibold hover:bg-white/[0.06] hover:border-white/40 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-300 transition-colors">
                            <svg class="w-5 h-5" fill="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path fill-rule="evenodd" d="M12 2C6.477 2 2 6.484 2 12.017c0 4.425 2.865 8.18 6.839 9.504.5.092.682-.217.682-.483 0-.237-.008-.868-.013-1.703-2.782.605-3.369-1.343-3.369-1.343-.454-1.158-1.11-1.466-1.11-1.466-.908-.62.069-.608.069-.608 1.003.07 1.531 1.032 1.531 1.032.892 1.53 2.341 1.088 2.91.832.092-.647.35-1.088.636-1.338-2.22-.253-4.555-1.113-4.555-4.951 0-1.093.39-1.988 1.029-2.688-.103-.253-.446-1.272.098-2.65 0 0 .84-.27 2.75 1.026A9.564 9.564 0 0112 6.844c.85.004 1.705.115 2.504.337 1.909-1.296 2.747-1.027 2.747-1.027.546 1.379.202 2.398.1 2.651.64.7 1.028 1.595 1.028 2.688 0 3.848-2.339 4.695-4.566 4.943.359.309.678.92.678 1.855 0 1.338-.012 2.419-.012 2.747 0 .268.18.58.688.482A10.019 10.019 0 0022 12.017C22 6.484 17.522 2 12 2z" clip-rule="evenodd"/></svg>
                            View on GitHub
                        </a>
                    </div>

                    {{-- Disclaimer (F1, docs/REGULATORY-CLAIMS.md) --}}
                    <p class="mt-8 text-sm leading-relaxed text-slate-400 max-w-xl">
                        {{ $brand }} is open-source software. Using it does not make a deployment compliant. Licensing and regulatory compliance are the responsibility of the operator of each deployment. Nothing here is legal advice.
                    </p>
                </div>

                {{-- One SEPA payment, step by step --}}
                <figure class="lg:col-span-6 lg:pl-6" aria-labelledby="ledger-title">
                    <div class="rounded-2xl bg-white shadow-[0_30px_80px_-20px_rgba(0,0,0,0.6)] ring-1 ring-white/10 overflow-hidden">
                        <div class="flex items-start justify-between gap-4 px-6 pt-6 pb-5 border-b border-slate-200">
                            <div>
                                <p id="ledger-title" class="font-display text-base font-bold text-slate-900">One SEPA payment, as the ledger stores it</p>
                                <p class="mt-1 text-sm text-slate-500">An ordinary euro transfer to a German account.</p>
                            </div>
                            <p class="font-display text-xl font-bold text-slate-900 tabular-nums whitespace-nowrap">€1,250.00</p>
                        </div>
                        <ol class="divide-y divide-slate-100">
                            @foreach ($journal as $i => $row)
                                <li class="ledger-row grid grid-cols-[3.5rem_1fr_auto] sm:grid-cols-[4.5rem_1fr_auto] items-start gap-x-3 sm:gap-x-4 px-5 sm:px-6 py-4" style="--i: {{ $i }}">
                                    <span class="pt-0.5 text-sm text-slate-400 tabular-nums">{{ $row['time'] }}</span>
                                    <span>
                                        <span class="block text-[0.95rem] font-semibold text-slate-900">{{ $row['step'] }}</span>
                                        <span class="block mt-0.5 text-sm text-slate-500 leading-snug">{{ $row['text'] }}</span>
                                    </span>
                                    <span @class([
                                        'mt-0.5 inline-flex items-center gap-1.5 rounded-full px-2.5 py-0.5 text-xs font-semibold whitespace-nowrap',
                                        'bg-slate-100 text-slate-600' => $row['tone'] === 'neutral',
                                        'bg-blue-50 text-blue-700' => $row['tone'] === 'wait',
                                        'bg-emerald-50 text-emerald-700' => $row['tone'] === 'done',
                                    ])>
                                        @if ($row['tone'] === 'done')
                                            <svg class="w-3 h-3" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="3" d="M5 13l4 4L19 7"/></svg>
                                        @endif
                                        {{ $row['status'] }}
                                    </span>
                                </li>
                            @endforeach
                        </ol>
                    </div>
                    <figcaption class="mt-4 text-sm leading-relaxed text-slate-400">
                        This is an example from the built-in simulator of CENTROlink, the payment system of the Bank of Lithuania. No real money moves.
                    </figcaption>
                </figure>
            </div>
        </div>
    </section>

    {{-- ═══ Facts ═══ --}}
    <section class="bg-white border-b border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <dl class="grid grid-cols-2 lg:grid-cols-4">
                @foreach ($facts as $i => $fact)
                    <div @class([
                        'flex flex-col py-8 lg:py-10 pr-6',
                        'lg:pl-8 lg:border-l lg:border-slate-200' => $i > 0,
                        'border-t border-slate-200 lg:border-t-0' => $i > 1,
                    ])>
                        <dt class="text-sm text-slate-500 leading-snug">{{ $fact['label'] }}</dt>
                        <dd class="order-first font-display text-3xl lg:text-4xl font-extrabold tracking-tight text-slate-900 tabular-nums mb-1">{{ $fact['value'] }}</dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </section>

    {{-- ═══ What it is, and who it is for ═══ --}}
    <section class="py-20 lg:py-28 bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid lg:grid-cols-12 gap-12 lg:gap-16">
                <div class="lg:col-span-5">
                    <h2 class="font-display text-3xl lg:text-[2.75rem] lg:leading-[1.1] font-bold tracking-tight text-slate-900">
                        What Is {{ $brand }}?
                    </h2>
                    <p class="mt-6 text-lg leading-relaxed text-slate-600">
                        {{ $brand }} is an open-source reference platform for core banking, built with Laravel. The code is split into {{ config('brand.domain_count') }} domain modules. Every money movement is stored as an event, so the full history can be replayed and audited.
                    </p>
                    <p class="mt-4 text-lg leading-relaxed text-slate-600">
                        It is a platform to learn from and build on, not a bank. This site is a sandbox, and every transaction uses test data.
                    </p>
                    <div class="mt-8 flex flex-col sm:flex-row gap-3">
                        <a href="{{ route('developers') }}" class="inline-flex items-center justify-center px-6 py-3 rounded-lg bg-slate-900 text-white font-semibold hover:bg-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 transition-colors">Developer Docs</a>
                        <a href="{{ route('register') }}" class="inline-flex items-center justify-center px-6 py-3 rounded-lg border border-slate-300 text-slate-800 font-semibold hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 transition-colors">Explore Demo</a>
                    </div>
                </div>

                <div class="lg:col-span-7">
                    <ul class="divide-y divide-slate-200 border-y border-slate-200">
                        @foreach ([
                            'A SEPA connector sends and receives euro payments. It is tested against a simulator of CENTROlink, the payment system of the Bank of Lithuania.',
                            'Every change to a custodial balance goes through one ledger service, so a retried payment is booked only once.',
                            'Adapters connect to cross-chain bridges and decentralised finance protocols.',
                            'Zero-knowledge proofs and verifiable credentials protect personal data.',
                            'Compliance tooling, a mobile wallet backend and banking-as-a-service APIs are included.',
                            'A provider-neutral card layer issues virtual cards. They run only in a closed pilot in the Zelta app.',
                        ] as $item)
                            <li class="flex gap-4 py-4">
                                <svg class="mt-1 w-5 h-5 flex-shrink-0 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                <span class="text-slate-700 leading-relaxed">{{ $item }}</span>
                            </li>
                        @endforeach
                    </ul>
                </div>
            </div>

            <div class="mt-20 lg:mt-24">
                <h3 class="font-display text-2xl font-bold text-slate-900">Who It Is For</h3>
                <div class="mt-8 grid md:grid-cols-3 gap-10 md:gap-8">
                    @foreach ([
                        ['title' => 'Developers and Architects', 'desc' => 'See how event sourcing and domain-driven design work in a real financial system. Every pattern described here is running code that you can read and test.'],
                        ['title' => 'Fintech Founders', 'desc' => 'Fork the code and use the modules you need in your own product. Licences and compliance in your market stay your responsibility.'],
                        ['title' => 'AI Engineers', 'desc' => 'Connect AI agents to financial workflows. The platform has a Model Context Protocol server, support for Google\'s Agent2Agent protocol and transaction queries in plain language.'],
                    ] as $persona)
                        <div class="border-t-2 border-slate-900 pt-5">
                            <h4 class="font-semibold text-lg text-slate-900">{{ $persona['title'] }}</h4>
                            <p class="mt-2 text-slate-600 leading-relaxed">{{ $persona['desc'] }}</p>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </section>

    {{-- ═══ SEPA ═══ --}}
    <section id="sepa" class="py-20 lg:py-28 bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="max-w-3xl">
                <h2 class="font-display text-3xl lg:text-[2.75rem] lg:leading-[1.1] font-bold tracking-tight text-slate-900">How a SEPA Payment Works</h2>
                <p class="mt-5 text-lg leading-relaxed text-slate-600">
                    SEPA, the Single Euro Payments Area, is how banks send euro transfers across Europe. {{ $brand }} has a SEPA connector for CENTROlink, the payment system of the Bank of Lithuania. It sends and receives euro payments and books each one in the ledger.
                </p>
            </div>

            <div class="mt-14 grid md:grid-cols-3 gap-px bg-slate-200 rounded-2xl overflow-hidden ring-1 ring-slate-200">
                @foreach ([
                    ['title' => 'Send', 'desc' => 'Each customer account gets its own Lithuanian international bank account number (IBAN). Before a payment goes out, the customer sees whether the payee name matches the account.', 'items' => ['Ordinary and instant transfers', 'Payee name check before sending', 'An instant payment gets its answer within ten seconds']],
                    ['title' => 'Screen', 'desc' => 'Customers are checked against a sanctions list every day. Ordinary payments are checked one by one. A hit stops the money until an operator decides.', 'items' => ['Daily check of every customer', 'Payments to a listed name are held', 'Money from a listed name is frozen']],
                    ['title' => 'Reconcile', 'desc' => 'Every day the bank statement is compared with our own payments. Each difference opens a case for an operator.', 'items' => ['Returns and recalls', 'Daily statement check', 'Every step stored as an event']],
                ] as $step)
                    <div class="bg-white p-8 lg:p-10">
                        <h3 class="font-display text-xl font-bold text-slate-900">{{ $step['title'] }}</h3>
                        <p class="mt-3 text-slate-600 leading-relaxed">{{ $step['desc'] }}</p>
                        <ul class="mt-6 space-y-2.5">
                            @foreach ($step['items'] as $item)
                                <li class="flex gap-3 text-sm text-slate-700">
                                    <svg class="mt-0.5 w-4 h-4 flex-shrink-0 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.5" d="M5 13l4 4L19 7"/></svg>
                                    {{ $item }}
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>

            <div class="mt-10 flex flex-col lg:flex-row lg:items-center lg:justify-between gap-6">
                <p class="text-slate-600 leading-relaxed max-w-2xl">
                    The connector works against a built-in simulator of CENTROlink and moves no real money. It has no live connection to the Bank of Lithuania. A company that uses it needs its own licence and its own connection.
                </p>
                <div class="flex flex-col sm:flex-row gap-3 flex-shrink-0">
                    <a href="{{ route('features.show', 'payment-rails') }}#sepa" class="inline-flex items-center justify-center px-6 py-3 rounded-lg bg-slate-900 text-white font-semibold hover:bg-slate-700 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 transition-colors">Read About the Connector</a>
                    @if (config('sepa.enabled'))
                        <a href="{{ route('wallet.sepa.index') }}" class="inline-flex items-center justify-center px-6 py-3 rounded-lg border border-slate-300 bg-white text-slate-800 font-semibold hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 transition-colors">Try It in the Demo Wallet</a>
                    @endif
                </div>
            </div>
        </div>
    </section>

    {{-- ═══ Modules, grouped ═══ --}}
    <section id="features" class="py-20 lg:py-28 bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col lg:flex-row lg:items-end lg:justify-between gap-6">
                <div class="max-w-3xl">
                    <h2 class="font-display text-3xl lg:text-[2.75rem] lg:leading-[1.1] font-bold tracking-tight text-slate-900">{{ config('brand.domain_count') }} Open-Source Modules</h2>
                    <p class="mt-5 text-lg leading-relaxed text-slate-600">
                        One codebase holds modules for payments, lending, compliance tooling, digital assets, privacy, mobile wallets and AI agents. Fifteen of them are listed here, grouped by area.
                    </p>
                </div>
                <a href="{{ route('features') }}" class="inline-flex items-center justify-center self-start lg:self-auto px-6 py-3 rounded-lg border border-slate-300 text-slate-800 font-semibold hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 transition-colors">See All {{ config('brand.domain_count') }} Domains</a>
            </div>

            <div class="mt-14 border-t border-slate-900">
                @foreach ($moduleGroups as $group => $modules)
                    <div class="grid lg:grid-cols-12 gap-x-12 py-10 border-b border-slate-200">
                        <h3 class="lg:col-span-3 font-display text-lg font-bold text-slate-900 mb-6 lg:mb-0">{{ $group }}</h3>
                        <div class="lg:col-span-9 grid sm:grid-cols-2 gap-x-10 gap-y-8">
                            @foreach ($modules as $module)
                                <a href="{{ ($module['slug'] ? route($module['route'], $module['slug']) : route($module['route'])) . (isset($module['anchor']) ? '#' . $module['anchor'] : '') }}"
                                   class="group block rounded-md focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-4">
                                    <span class="block font-semibold text-slate-900 group-hover:text-blue-700 group-hover:underline underline-offset-4 decoration-blue-300">{{ $module['title'] }}</span>
                                    <span class="block mt-1.5 text-[0.95rem] text-slate-600 leading-relaxed">{{ $module['desc'] }}</span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    {{-- ═══ Architecture ═══ --}}
    <section class="py-20 lg:py-28 bg-fa-navy">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid lg:grid-cols-12 gap-12 lg:gap-16 items-start">
                <div class="lg:col-span-5">
                    <h2 class="font-display text-3xl lg:text-[2.75rem] lg:leading-[1.1] font-bold tracking-tight text-white">Platform Architecture</h2>
                    <p class="mt-5 text-lg leading-relaxed text-slate-300">
                        The platform has {{ config('brand.domain_count') }} domain modules. Each module keeps its own data and events, and you can switch it on or off on its own.
                    </p>
                    <p class="mt-4 text-slate-400 leading-relaxed">
                        You can use each module on its own. Read the code to learn the patterns, or fork it and build on them.
                    </p>
                </div>

                {{-- Three layers, top to bottom: how requests come in, the modules, and the store under them --}}
                <div class="lg:col-span-7 space-y-3">
                    <div class="rounded-xl border border-white/10 bg-white/[0.04] p-6">
                        <p class="text-sm font-semibold text-slate-300">How other systems connect</p>
                        <p class="mt-2 text-white leading-relaxed">A REST API described in OpenAPI, a GraphQL API, webhooks, and a Model Context Protocol server for AI agents.</p>
                    </div>
                    <div class="rounded-xl border border-blue-400/30 bg-blue-500/[0.08] p-6">
                        <p class="text-sm font-semibold text-blue-200">Domain modules</p>
                        <div class="mt-4 grid grid-cols-2 sm:grid-cols-4 gap-3">
                            @foreach ([
                                ['title' => 'Exchange', 'desc' => 'The exchange module matches limit and market orders.'],
                                ['title' => 'Lending', 'desc' => 'The lending module runs peer-to-peer loans with credit scoring.'],
                                ['title' => 'Stablecoin', 'desc' => 'The stablecoin module models minting, burning and the peg.'],
                                ['title' => 'Treasury', 'desc' => 'The treasury module models portfolios and cash positions.'],
                            ] as $module)
                                <div class="rounded-lg bg-fa-navy/60 border border-white/10 p-4">
                                    <h3 class="text-sm font-semibold text-white">{{ $module['title'] }}</h3>
                                    <p class="mt-1 text-xs leading-relaxed text-slate-400">{{ $module['desc'] }}</p>
                                </div>
                            @endforeach
                        </div>
                        <p class="mt-4 text-sm text-slate-300">These four sit next to SEPA, the ledger, compliance and the other modules.</p>
                    </div>
                    <div class="rounded-xl border border-white/10 bg-white/[0.04] p-6">
                        <p class="text-sm font-semibold text-slate-300">Event store and ledger</p>
                        <p class="mt-2 text-white leading-relaxed">Every change is stored as an event that cannot change. One ledger service is the only way to change a custodial balance.</p>
                    </div>
                </div>
            </div>

            {{-- Global Currency Unit demo --}}
            <div class="mt-16 rounded-2xl border border-white/10 p-8 lg:p-10">
                <div class="grid lg:grid-cols-12 gap-8">
                    <div class="lg:col-span-4">
                        <div class="flex items-center gap-4">
                            <span class="flex items-center justify-center w-12 h-12 rounded-xl bg-white/[0.06] border border-white/10 font-display text-2xl font-bold text-white" aria-hidden="true">&#x01E4;</span>
                            <div>
                                <h3 class="font-display text-xl font-bold text-white">Global Currency Unit</h3>
                                <p class="text-sm text-slate-400">Software demo</p>
                            </div>
                        </div>
                        <a href="{{ route('gcu') }}" class="mt-6 inline-flex text-sm font-semibold text-blue-300 hover:text-blue-200 underline underline-offset-4 decoration-blue-300/40">See how the demo works</a>
                    </div>
                    <div class="lg:col-span-8">
                        <p class="text-slate-300 leading-relaxed">
                            The Global Currency Unit demo is a reference implementation of a unit valued against a basket of currencies, built with FinAegis. Its simulated basket holds six assets: USD, EUR, GBP, CHF, JPY and gold. It is not issued, offered or sold to anyone, and it has no monetary value. Balances, conversions and basket votes in the demo are simulated.
                        </p>
                        {{-- GCU disclaimer (F4) --}}
                        <p class="text-xs text-slate-400 mt-5 leading-relaxed">
                            The Global Currency Unit (GCU) is a software demonstration — a reference implementation built with FinAegis. It is not issued, offered or sold to anyone and has no monetary value. Any GCU balances, conversions or basket "votes" shown in the demo are simulated. Offering to the public in the EU a token that references a basket of currencies and/or commodities would require authorisation as an asset-referenced token issuer under MiCA (Title III); no such authorisation is held.
                        </p>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- ═══ Call to action ═══ --}}
    <section class="py-20 lg:py-24 bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-col lg:flex-row lg:items-center lg:justify-between gap-8">
                <div class="max-w-2xl">
                    <h2 class="font-display text-3xl lg:text-[2.75rem] lg:leading-[1.1] font-bold tracking-tight text-slate-900">Try the Platform</h2>
                    <p class="mt-4 text-lg leading-relaxed text-slate-600">
                        Create a free sandbox account to try the platform with test data. You can also read the API documentation or the source code on GitHub.
                    </p>
                </div>
                <div class="flex flex-col sm:flex-row gap-3 flex-shrink-0">
                    <a href="{{ route('register') }}" class="inline-flex items-center justify-center px-7 py-3.5 rounded-lg bg-blue-600 text-white font-semibold hover:bg-blue-500 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 focus-visible:ring-offset-2 transition-colors">Try the Sandbox</a>
                    <a href="{{ config('brand.github_url') }}" target="_blank" rel="noopener" class="inline-flex items-center justify-center px-7 py-3.5 rounded-lg border border-slate-300 text-slate-800 font-semibold hover:bg-slate-50 focus:outline-none focus-visible:ring-2 focus-visible:ring-blue-500 transition-colors">View Source</a>
                </div>
            </div>
        </div>
    </section>

@endsection

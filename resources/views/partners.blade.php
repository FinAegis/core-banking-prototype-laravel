@extends('layouts.public')

@section('title', 'Bank Connector Architecture | ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Bank Connector Architecture | ' . config('brand.name', 'Zelta'),
        'description' => config('brand.name', 'Zelta') . ' can work with several banks at once. Each bank is reached through its own connector, and the connectors in the codebase are reference implementations.',
        'keywords' => config('brand.name', 'Zelta') . ', bank connectors, multi-bank architecture, integration adapters, open banking',
    ])

    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Bank Connectors', 'url' => url('/partners')]
    ]" />
@endsection

@section('content')
    <x-site.hero title="Multi-Bank Architecture">
        <x-slot:before>
            @include('partials.breadcrumb', ['items' => [['name' => 'Bank Connectors', 'url' => url('/partners')]]])
        </x-slot:before>
        <p>
            {{ config('brand.name', 'Zelta') }} reaches each bank through its own connector. The connectors are reference implementations that show how a bank integration works. Integration adapters for third-party APIs; no partnership or endorsement implied.
        </p>
        <x-slot:note>
            <div class="notice-demo flex items-start gap-3" role="note">
                <svg class="w-5 h-5 text-amber-300 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/>
                </svg>
                <div>
                    <h3 class="font-display text-sm font-semibold text-white">Multi-Bank Architecture</h3>
                    <p class="mt-0.5">
                        {{ config('brand.name', 'Zelta') }} uses a <strong>multi-bank architecture</strong>. You can add or remove a bank connector without changing the rest of the system.
                        The connectors in the codebase are reference implementations, not live bank connections.
                        Integration adapters for third-party APIs; no partnership or endorsement implied.
                    </p>
                    <p class="mt-1">
                        FinAegis is open-source software. Using it does not make a deployment compliant. Licensing and regulatory compliance are the responsibility of the operator of each deployment. Nothing here is legal advice.
                        FinAegis is a software project and does not hold any banking, e-money, payment-institution, crypto-asset service provider or token-issuer licence or authorisation.
                    </p>
                </div>
            </div>
        </x-slot:note>
    </x-site.hero>

    <!-- Why Multi-Bank -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Why a Multi-Bank Architecture?">
                These are the design goals behind the bank connectors.
            </x-site.section-head>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
                @php
                    $benefits = [
                        ['title' => 'Pluggable Connectors', 'desc' => 'Each bank or electronic money institution gets its own connector. All connectors follow one shared interface, so the rest of the system does not change when you add one.', 'color' => 'teal', 'icon' => 'M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z'],
                        ['title' => 'Health-Based Routing', 'desc' => 'A health monitor checks every connector. The routing service scores each bank by its health and sends a transfer to a connector that is working.', 'color' => 'amber', 'icon' => 'M13 10V3L4 14h7v7l9-11h-7z'],
                    ];
                @endphp

                @foreach($benefits as $b)
                <div class="card-feature !p-8">
                    <div class="icon-box mb-5">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="{{ $b['icon'] }}"/></svg>
                    </div>
                    <h3 class="font-display text-xl font-bold text-slate-900 mb-3">{{ $b['title'] }}</h3>
                    <p class="text-slate-500 leading-relaxed">{{ $b['desc'] }}</p>
                </div>
                @endforeach
            </div>
        </div>
    </section>

    <x-site.cta title="Explore the Architecture">
        The bank connectors are reference implementations in the open-source codebase. You can read them and use them as a starting point for your own connector.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Get Started
            </a>
            <a href="{{ route('compliance') }}" class="btn-outline-dark btn-lg">
                View Compliance Tooling
            </a>
        </x-slot:actions>
    </x-site.cta>
@endsection

@extends('layouts.public')

@section('title', 'Governance Module Demo - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Governance Module Demo - ' . config('brand.name', 'Zelta'),
        'description' => 'The governance module runs proposals with weighted voting and counts the votes. The GCU demo shows it with simulated votes.',
        'keywords' => 'governance module, weighted voting, proposals, GCU demo, ' . config('brand.name', 'Zelta'),
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Governance Module', 'url' => url('/features/governance')]
    ]" />
@endsection


@section('content')

    <x-site.hero title="Governance Module">
        <p>
            The governance module runs proposals with weighted voting and counts the votes openly. All votes in the demo are simulated.
        </p>
        <x-slot:note>
            {{-- F4 GCU disclaimer (see docs/REGULATORY-CLAIMS.md) --}}
            <div class="notice-demo" role="note">
                The Global Currency Unit (GCU) is a software demonstration — a reference implementation built with FinAegis. It is not issued, offered or sold to anyone and has no monetary value. Any GCU balances, conversions or basket "votes" shown in the demo are simulated. Offering to the public in the EU a token that references a basket of currencies and/or commodities would require authorisation as an asset-referenced token issuer under MiCA (Title III); no such authorisation is held.
            </div>
        </x-slot:note>
    </x-site.hero>

    <!-- Overview Section -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-1 gap-12 max-w-3xl">
                <div>
                    <h2 class="font-display site-h2 mb-6">Overview</h2>
                    <p class="site-lead">
                        The governance module lets a deployment run weighted-voting proposals. In the GCU demo, all votes are simulated.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <!-- How Voting Works -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="font-display site-h2 mb-12">How Voting Works</h2>
            
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <div class="card-feature !p-8">
                    <div class="step-num mb-5">1</div>
                    <h3 class="font-display text-xl font-bold mb-3">Proposal Creation</h3>
                    <p class="text-slate-500">
                        A proposal has a description, a reason and the proposed weights for the demo basket.
                    </p>
                </div>
                
                <div class="card-feature !p-8">
                    <div class="step-num mb-5">2</div>
                    <h3 class="font-display text-xl font-bold mb-3">Preview Period</h3>
                    <p class="text-slate-500">
                        Upcoming proposals can be previewed before voting opens.
                    </p>
                </div>
                
                <div class="card-feature !p-8">
                    <div class="step-num mb-5">3</div>
                    <h3 class="font-display text-xl font-bold mb-3">Simulated Voting & Tallying</h3>
                    <p class="text-slate-500">
                        Demo accounts cast simulated votes. The module counts them against the participation and approval thresholds you set.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <!-- What You Vote On -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="font-display site-h2 mb-12">Example Proposal Types (demo)</h2>
            
            <div class="grid grid-cols-1 gap-8 max-w-3xl">
                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6 text-slate-900">Demo Basket</h3>
                    <ul class="space-y-4">
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">GCU Demo Basket Composition</h4>
                                <p class="text-slate-600">A proposal sets new currency weights for the demo basket. The votes are simulated and have no monetary effect.</p>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Transparency -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="font-display site-h2 mb-12">Transparency in the Demo</h2>
            
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <div>
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-3 7h3m-3 4h3m-6-4h.01M9 16h.01"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Public Proposals</h3>
                    <p class="text-slate-500">Anyone can read every proposal before, during and after the vote.</p>
                </div>
                
                <div>
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Recorded Votes</h3>
                    <p class="text-slate-500">Demo votes are stored in the application database with a hash signature. They are not recorded on a blockchain.</p>
                </div>
                
                <div>
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6V4m0 2a2 2 0 100 4m0-4a2 2 0 110 4m-6 8a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4m6 6v10m6-2a2 2 0 100-4m0 4a2 2 0 110-4m0 4v2m0-6V4"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-3">Demo Execution</h3>
                    <p class="text-slate-500">Approved demo proposals update the simulated demo basket only.</p>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Explore the governance demo">
        Votes in the GCU demo are simulated and have no monetary effect.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Try the demo
            </a>
        </x-slot:actions>
    </x-site.cta>

@endsection

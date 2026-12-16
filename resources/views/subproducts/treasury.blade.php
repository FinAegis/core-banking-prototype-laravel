@extends('layouts.public')

@section('title', config('brand.name', 'Zelta') . ' Treasury - Treasury Module Demo')

@section('seo')
    @include('partials.seo', [
        'title' => config('brand.name', 'Zelta') . ' Treasury - Treasury Module Demo',
        'description' => 'The ' . config('brand.name', 'Zelta') . ' treasury module models cash allocation, portfolios, cash flow forecasts and risk for a business treasury. The sandbox runs it with test data only.',
        'keywords' => config('brand.name', 'Zelta') . ' Treasury, cash management, portfolio management, corporate treasury',
    ])

    <x-schema type="breadcrumb" :data="[['name' => 'Home', 'url' => url('/')], ['name' => 'Treasury', 'url' => url('/subproducts/treasury')]]" />
@endsection


@section('content')

        <x-site.hero :title="config('brand.name', 'Zelta') . ' Treasury'">
            <x-slot:before>
                <p class="text-sm text-slate-400">Sandbox Demo</p>
            </x-slot:before>
            <p>
                The treasury module models cash allocation, portfolios and cash flow forecasts. The sandbox runs it with test data only.
            </p>
        </x-site.hero>

        <!-- Features Preview -->
        <section class="site-section bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <x-site.section-head title="Treasury Module Features">
                    The module covers portfolio management, risk and treasury reporting.
                </x-site.section-head>

                <div class="grid md:grid-cols-3 gap-8">
                    <div class="card-feature !p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-4">Portfolio Management</h3>
                        <ul class="space-y-2 text-slate-600">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Cash allocation strategies
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Portfolio rebalancing with approval steps
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Asset valuation
                            </li>
                        </ul>
                    </div>

                    <div class="card-feature !p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-4">Risk Management</h3>
                        <ul class="space-y-2 text-slate-600">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Risk monitoring
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Hedging strategy modelling
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Performance tracking
                            </li>
                        </ul>
                    </div>

                    <div class="card-feature !p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-4">Analytics & Reporting</h3>
                        <ul class="space-y-2 text-slate-600">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Cash flow forecasting
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Treasury reports
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Dashboards
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </section>

        <!-- Multi-Chain Portfolio Callout -->
        <section class="site-section bg-slate-50 border-y border-slate-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="card-feature !p-8 flex flex-col md:flex-row md:items-center justify-between gap-6">
                    <div>
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-2">Multi-Chain Portfolio</h3>
                        <p class="text-slate-500 max-w-xl">
                            The cross-chain module tracks positions on several blockchains. It reads them through adapters for decentralised finance protocols.
                        </p>
                    </div>
                    <a href="{{ route('features.show', 'crosschain-defi') }}" class="btn-primary flex-shrink-0 self-start md:self-auto">
                        Explore Decentralised Finance
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                        </svg>
                    </a>
                </div>
            </div>
        </section>

        <x-site.cta title="Explore the Treasury Module">
            You can try cash allocation and portfolio management in the sandbox. It uses test data only.
            <x-slot:actions>
                <a href="{{ route('dashboard') }}" class="btn-primary btn-lg">
                    Explore Treasury
                </a>
                <a href="{{ route('gcu') }}" class="btn-outline-dark btn-lg">
                    GCU demo
                </a>
            </x-slot:actions>
        </x-site.cta>

@endsection
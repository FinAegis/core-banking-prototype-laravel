@extends('layouts.public')

@section('title', config('brand.name', 'Zelta') . ' Exchange - Exchange Module Demo')

@section('seo')
    @include('partials.seo', [
        'title' => config('brand.name', 'Zelta') . ' Exchange - Exchange Module Demo',
        'description' => 'The ' . config('brand.name', 'Zelta') . ' exchange module matches buy and sell orders for digital and traditional assets. The sandbox runs it with test data only.',
        'keywords' => config('brand.name', 'Zelta') . ' Exchange, exchange module, order matching, open-source trading engine',
    ])

    <x-schema type="breadcrumb" :data="[['name' => 'Home', 'url' => url('/')], ['name' => 'Exchange', 'url' => url('/subproducts/exchange')]]" />
@endsection


@section('content')

        <x-site.hero :title="config('brand.name', 'Zelta') . ' Exchange'">
            <x-slot:before>
                <p class="text-sm text-slate-400">Sandbox Demo</p>
            </x-slot:before>
            <p>
                The exchange module matches buy and sell orders for digital and traditional assets. The sandbox runs it with test data only.
            </p>
            <x-slot:actions>
                @if(config('trading.enabled'))
                @auth
                    <a href="{{ route('exchange.index') }}" class="btn-primary btn-lg">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16V4m0 0L3 8m4-4l4 4m6 0v12m0 0l4-4m-4 4l-4-4"></path>
                        </svg>
                        Explore the Exchange Demo
                    </a>
                @else
                    <a href="{{ route('login') }}" class="btn-primary btn-lg">
                        <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 16l-4-4m0 0l4-4m-4 4h14m-5 4v1a3 3 0 01-3 3H6a3 3 0 01-3-3V7a3 3 0 013-3h7a3 3 0 013 3v1"></path>
                        </svg>
                        Sign In to the Sandbox
                    </a>
                @endauth
                @endif
                <a href="#features" class="btn-outline btn-lg">
                    Learn More
                </a>
            </x-slot:actions>
        </x-site.hero>

        <!-- Features Preview -->
        <section id="features" class="site-section bg-white scroll-mt-24">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <x-site.section-head title="Module Features">
                    The open-source exchange module covers order matching and trading workflows.
                </x-site.section-head>

                <div class="grid md:grid-cols-3 gap-8">
                    <div class="card-feature !p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-4">Multi-Asset Trading</h3>
                        <ul class="space-y-2 text-slate-600">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Cryptocurrencies such as Bitcoin and Ether
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Commodities and precious metals
                            </li>
                        </ul>
                    </div>

                    <div class="card-feature !p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-4">Wallet Security</h3>
                        <ul class="space-y-2 text-slate-600">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Adapters for Ledger and Trezor hardware wallets. No partnership or endorsement is implied.
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Multi-signature wallet support
                            </li>
                        </ul>
                    </div>

                    <div class="card-feature !p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-4">Trading Tools</h3>
                        <ul class="space-y-2 text-slate-600">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Limit, market and stop orders
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Trading API
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Real-time market data
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </section>

        <!-- Decentralised Finance Integration Callout -->
        <section class="site-section bg-slate-50 border-y border-slate-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="card-feature !p-8 flex flex-col md:flex-row md:items-center justify-between gap-6">
                    <div>
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-2">Decentralised Exchange Quotes</h3>
                        <p class="text-slate-500 max-w-xl">
                            The decentralised finance module has adapters for decentralised exchanges such as Uniswap and Curve. It asks each one for a quote and picks the best route. Integration adapters for third-party APIs; no partnership or endorsement implied.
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

        <x-site.cta title="Explore the Exchange Demo">
            You can try order matching in the sandbox. It uses test data only.
            <x-slot:actions>
                @if(config('trading.enabled'))
                @auth
                    <a href="{{ route('exchange.index') }}" class="btn-primary btn-lg">
                        Explore the Exchange Demo
                    </a>
                @else
                    <a href="{{ route('login') }}" class="btn-primary btn-lg">
                        Sign In to the Sandbox
                    </a>
                @endauth
                @endif
                <a href="{{ route('gcu') }}" class="btn-outline-dark btn-lg">
                    GCU demo
                </a>
            </x-slot:actions>
        </x-site.cta>

@endsection
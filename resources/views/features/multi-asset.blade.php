@extends('layouts.public')

@section('title', 'Multi-Asset Support - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Multi-Asset Support - ' . config('brand.name', 'Zelta'),
        'description' => 'The multi-asset module keeps balances in fiat currencies, crypto-assets and commodities in one ledger account. It converts between them at current exchange rates.',
        'keywords' => 'multi-asset, multiple currencies, crypto, fiat, commodities, ' . config('brand.name', 'Zelta'),
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Multi-Asset Support', 'url' => url('/features/multi-asset')]
    ]" />
@endsection


@section('content')

    <x-site.hero title="Multi-Asset Support">
        <p>
            The multi-asset module keeps balances in fiat currencies, crypto-assets and commodities in one ledger account. The sandbox uses test data only.
        </p>
    </x-site.hero>

    <!-- Overview Section -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Multiple Asset Types, One Ledger">
                One ledger account can hold several kinds of assets. Each asset keeps its own balance and its own precision.
            </x-site.section-head>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <!-- Fiat Currencies -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-2xl font-bold mb-4">Fiat Currencies</h3>
                    <p class="text-slate-500 mb-6">
                        Major currencies are kept with two decimal places, as in ordinary banking.
                    </p>
                    <div class="space-y-2">
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">$</span>
                            <span>USD - US Dollar</span>
                        </div>
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">€</span>
                            <span>EUR - Euro</span>
                        </div>
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">£</span>
                            <span>GBP - British Pound</span>
                        </div>
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">¥</span>
                            <span>JPY - Japanese Yen</span>
                        </div>
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">Fr</span>
                            <span>CHF - Swiss Franc</span>
                        </div>
                    </div>
                </div>

                <!-- Cryptocurrencies -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-2xl font-bold mb-4">Cryptocurrencies</h3>
                    <p class="text-slate-500 mb-6">
                        Common crypto-assets are kept with eight decimal places, so small amounts stay exact.
                    </p>
                    <div class="space-y-2">
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">₿</span>
                            <span>BTC - Bitcoin</span>
                        </div>
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">Ξ</span>
                            <span>ETH - Ethereum</span>
                        </div>
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">₮</span>
                            <span>USDT - Tether</span>
                        </div>
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">$</span>
                            <span>USDC - USD Coin</span>
                        </div>
                        <div class="text-slate-500 text-sm mt-2">Administrators can add more assets</div>
                    </div>
                </div>

                <!-- Commodities -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-2xl font-bold mb-4">Commodities</h3>
                    <p class="text-slate-500 mb-6">
                        Precious metals can be modelled as assets too.
                    </p>
                    <div class="space-y-2">
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">Au</span>
                            <span>XAU - Gold</span>
                        </div>
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">Ag</span>
                            <span>XAG - Silver</span>
                        </div>
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">Pt</span>
                            <span>XPT - Platinum</span>
                        </div>
                        <div class="flex items-center">
                            <span class="w-8 h-8 bg-slate-100 rounded-full flex items-center justify-center text-sm font-bold mr-3">Pd</span>
                            <span>XPD - Palladium</span>
                        </div>
                        <div class="text-slate-500 text-sm mt-2">Other commodities can be added as assets</div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Features Section -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Multi-Asset Platform Features</h2>
            
            <div class="grid grid-cols-1 md:grid-cols-2 gap-12">
                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6">Conversion</h3>
                    <ul class="space-y-4">
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Asset Conversion</h4>
                                <p class="text-slate-500">The module converts an amount from one supported asset to another. It uses the current exchange rate.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Rate Provider Integration</h4>
                                <p class="text-slate-500">You choose which exchange-rate providers the module uses.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Fee Display</h4>
                                <p class="text-slate-500">The fee is shown before a conversion runs.</p>
                            </div>
                        </li>
                    </ul>
                </div>

                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-6">Portfolio Management</h3>
                    <ul class="space-y-4">
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Unified Dashboard</h4>
                                <p class="text-slate-500">The dashboard shows all assets in one place. It values them at current rates and tracks how they perform.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Portfolio Rebalancing</h4>
                                <p class="text-slate-500">The treasury module lets you set target weights for a portfolio. It can then rebalance the portfolio back to those weights.</p>
                            </div>
                        </li>
                        <li class="flex items-start">
                            <svg class="w-6 h-6 text-blue-600 mr-3 mt-1 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            <div>
                                <h4 class="font-semibold mb-1">Performance Analytics</h4>
                                <p class="text-slate-500">Reports show returns and volatility for each asset over time.</p>
                            </div>
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Technical Implementation -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">How It Works</h2>
            
            <div class="max-w-4xl">
                <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                    <div>
                        <h3 class="font-display text-xl font-bold mb-4">Asset Management</h3>
                        <ul class="space-y-3 text-slate-500">
                            <li>• Each asset has its own balance</li>
                            <li>• Two to eight decimal places, depending on the asset</li>
                            <li>• Balances change in single, complete steps</li>
                            <li>• Balance history for every asset</li>
                        </ul>
                    </div>
                    <div>
                        <h3 class="font-display text-xl font-bold mb-4">Exchange Rate Engine</h3>
                        <ul class="space-y-3 text-slate-500">
                            <li>• Several rate providers to compare prices</li>
                            <li>• Rates are checked for errors and for age</li>
                            <li>• Recent rates are cached, so conversions are fast</li>
                            <li>• A second provider is used when the first one fails</li>
                        </ul>
                    </div>
                    <div>
                        <h3 class="font-display text-xl font-bold mb-4">Transaction Processing</h3>
                        <ul class="space-y-3 text-slate-500">
                            <li>• Conversion between supported assets</li>
                            <li>• Related transactions are linked for the audit trail</li>
                            <li>• Every change is stored as an event, so the full history is kept</li>
                            <li>• Batch operations can be reversed to correct errors</li>
                        </ul>
                    </div>
                    <div>
                        <h3 class="font-display text-xl font-bold mb-4">Security & Compliance</h3>
                        <ul class="space-y-3 text-slate-500">
                            <li>• Validation rules for each asset</li>
                            <li>• Each asset type is stored separately</li>
                            <li>• An audit trail for every operation</li>
                        </ul>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- API Integration -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Multi-Asset API</h2>
            
            <div class="max-w-4xl bg-slate-900 rounded-xl p-8 text-slate-300 font-mono text-sm overflow-x-auto">
                <div class="mb-4">
                    <span class="text-slate-400"># Get all asset balances</span><br>
                    GET /api/accounts/{uuid}/balances
                </div>
                <div class="mb-4">
                    <span class="text-slate-400"># Get the balances of all your accounts</span><br>
                    GET /api/balances
                </div>
                <div class="mb-4">
                    <span class="text-slate-400"># Convert an amount at the current rate</span><br>
                    GET /api/exchange-rates/USD/BTC/convert?amount=1000
                </div>
                <div>
                    <span class="text-slate-400"># Transfer one asset between two accounts</span><br>
                    POST /api/transfers<br>
                    {<br>
                    &nbsp;&nbsp;"from_account_uuid": "uuid-1",<br>
                    &nbsp;&nbsp;"to_account_uuid": "uuid-2",<br>
                    &nbsp;&nbsp;"amount": "500.00",<br>
                    &nbsp;&nbsp;"asset_code": "EUR"<br>
                    }
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Explore the Multi-Asset Module">
        You can try the multi-asset module in the {{ config('brand.name', 'Zelta') }} sandbox with test data.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Get Started
            </a>
            <a href="{{ route('features') }}" class="btn-outline-dark btn-lg">
                Explore Features
            </a>
        </x-slot:actions>
    </x-site.cta>

@endsection
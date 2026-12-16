@extends('layouts.public')

@section('title', 'Sub-Products - Optional Modules | ' . config('brand.name'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Sub-Products - Optional Modules | ' . config('brand.name'),
        'description' => config('brand.name') . ' has four optional demo modules for exchange, lending, stablecoins and treasury. Each one is a reference implementation in the open-source software.',
        'keywords' => config('brand.name') . ' sub-products, exchange module, lending module, stablecoin module, treasury module, open-source modules',
        'canonical' => url('/sub-products'),
    ])
@endsection

@section('content')
        <x-site.hero title="Optional Sub-Products">
            <p>
                These are optional modules of the open-source software. You can switch each one on in your own deployment.
            </p>
            <x-slot:actions>
                <a href="{{ route('dashboard') }}" class="btn-primary btn-lg">
                    Explore the Sandbox
                </a>
                <a href="#products" class="btn-outline btn-lg">
                    Explore Modules
                </a>
            </x-slot:actions>
        </x-site.hero>

        <!-- Products Overview Section -->
        <section id="products" class="site-section bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <x-site.section-head title="Demo Modules">
                    Each module is a reference implementation. The sandbox shows it with test data only.
                </x-site.section-head>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                    <!-- Exchange -->
                    <div class="card-feature !p-8 flex flex-col">
                        <div class="flex items-start justify-between mb-6">
                            <div class="icon-box">
                                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path>
                                </svg>
                            </div>
                            <span class="badge badge-warning">Demo module</span>
                        </div>
                        
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-4">{{ config('brand.name', 'Zelta') }} Exchange</h3>
                        <p class="text-slate-500 mb-6">
                            The exchange module matches buy and sell orders for crypto and fiat currency pairs. The sandbox runs it with test data only.
                        </p>
                        
                        <div class="space-y-3 mb-6">
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Order matching engine</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Limit & market orders</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>API access</span>
                            </div>
                        </div>
                        
                        <div class="mt-auto flex items-center justify-between">
                            <a href="{{ route('subproducts.exchange') }}" class="font-semibold text-blue-700 hover:underline">
                                Learn more →
                            </a>
                            <span class="text-sm text-slate-500">Sandbox demo</span>
                        </div>
                    </div>

                    <!-- Lending -->
                    <div class="card-feature !p-8 flex flex-col">
                        <div class="flex items-start justify-between mb-6">
                            <div class="icon-box">
                                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"></path>
                                </svg>
                            </div>
                            <span class="badge badge-warning">Demo module</span>
                        </div>
                        
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-4">{{ config('brand.name', 'Zelta') }} Lending</h3>
                        <p class="text-slate-500 mb-6">
                            The lending module handles peer-to-peer loan applications, credit scoring and repayments. The sandbox runs it with test data only.
                        </p>
                        
                        <div class="space-y-3 mb-6">
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Loan applications</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Repayment schedules</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Automated credit scoring</span>
                            </div>
                        </div>
                        
                        <div class="mt-auto flex items-center justify-between">
                            <a href="{{ route('subproducts.lending') }}" class="font-semibold text-blue-700 hover:underline">
                                Learn more →
                            </a>
                            <span class="text-sm text-slate-500">Sandbox demo</span>
                        </div>
                    </div>

                    <!-- Stablecoins -->
                    <div class="card-feature !p-8 flex flex-col">
                        <div class="flex items-start justify-between mb-6">
                            <div class="icon-box">
                                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                            <span class="badge badge-warning">Demo module</span>
                        </div>

                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-4">{{ config('brand.name', 'Zelta') }} Stablecoins</h3>
                        <p class="text-slate-500 mb-6">
                            The stablecoin module models how a token is minted, redeemed and backed by reserves. The sandbox runs it with test data only. It is a reference implementation, and no token is issued or offered.
                        </p>

                        <div class="space-y-3 mb-6">
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Mint and redeem workflows</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Reserve tracking</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Collateral liquidation</span>
                            </div>
                        </div>

                        <div class="mt-auto flex items-center justify-between">
                            <a href="{{ route('subproducts.stablecoins') }}" class="font-semibold text-blue-700 hover:underline">
                                Learn more →
                            </a>
                            <span class="text-sm text-slate-500">Sandbox demo</span>
                        </div>
                    </div>

                    <!-- Treasury -->
                    <div class="card-feature !p-8 flex flex-col">
                        <div class="flex items-start justify-between mb-6">
                            <div class="icon-box">
                                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"></path>
                                </svg>
                            </div>
                            <span class="badge badge-warning">Demo module</span>
                        </div>

                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-4">{{ config('brand.name', 'Zelta') }} Treasury</h3>
                        <p class="text-slate-500 mb-6">
                            The treasury module models how cash is allocated and how portfolios are rebalanced. The sandbox runs it with test data only.
                        </p>

                        <div class="space-y-3 mb-6">
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Cash allocation strategies</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Portfolio rebalancing</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Risk management</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-blue-600 mr-3 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Approval steps for rebalancing</span>
                            </div>
                        </div>

                        <div class="mt-auto flex items-center justify-between">
                            <a href="{{ route('subproducts.treasury') }}" class="font-semibold text-blue-700 hover:underline">
                                Learn more →
                            </a>
                            <span class="text-sm text-slate-500">Sandbox demo</span>
                        </div>
                    </div>
                </div>

                <p class="mt-10 text-sm text-slate-500">The modules include integration adapters for third-party APIs. No partnership or endorsement is implied.</p>
            </div>
        </section>

        <x-site.cta title="Optional sub-product modules">
            Each module is an open-source component. You can switch it on in your own deployment.
            <x-slot:actions>
                <a href="{{ route('register') }}" class="btn-primary btn-lg">
                    Get Started Free
                </a>
                <a href="{{ route('platform') }}" class="btn-outline-dark btn-lg">
                    Platform Overview
                </a>
            </x-slot:actions>
        </x-site.cta>
@endsection

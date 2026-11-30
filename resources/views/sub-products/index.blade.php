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

@push('styles')
        <style>
            .product-card {
                transition: all 0.3s ease;
                border: 2px solid transparent;
                position: relative;
                overflow: hidden;
            }
            .product-card:hover {
                transform: translateY(-5px);
                box-shadow: 0 20px 40px rgba(0,0,0,0.1);
            }
            .product-card.exchange:hover {
                border-color: #8b5cf6;
            }
            .product-card.lending:hover {
                border-color: #10b981;
            }
            .product-card.stablecoins:hover {
                border-color: #f59e0b;
            }
            .product-card.treasury:hover {
                border-color: #3b82f6;
            }
            .coming-soon-badge {
                position: absolute;
                top: 20px;
                right: -30px;
                background: #ef4444;
                color: white;
                padding: 5px 40px;
                transform: rotate(45deg);
                font-size: 12px;
                font-weight: bold;
            }
            .feature-icon {
                transition: transform 0.3s ease;
            }
            .product-card:hover .feature-icon {
                transform: scale(1.1);
            }
        </style>
@endpush

@section('content')
        <!-- Hero Section -->
        <section class="bg-fa-navy text-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-24">
                <div class="text-center">
                    <h1 class="text-5xl md:text-6xl font-bold mb-6">
                        Optional Sub-Products
                    </h1>
                    <p class="text-xl md:text-2xl mb-8 text-slate-400 max-w-4xl mx-auto">
                        These are optional modules of the open-source software. You can switch each one on in your own deployment.
                    </p>
                    <div class="flex flex-col sm:flex-row gap-4 justify-center">
                        <a href="{{ route('dashboard') }}" class="btn-primary px-8 py-4 text-lg">
                            Explore the Sandbox
                        </a>
                        <a href="#products" class="btn-outline px-8 py-4 text-lg">
                            Explore Modules
                        </a>
                    </div>
                </div>
            </div>
            
            <!-- Wave SVG -->
            <div class="relative">
                <svg class="absolute bottom-0 w-full h-24 -mb-1 text-white" preserveAspectRatio="none" viewBox="0 0 1440 74">
                    <path fill="currentColor" d="M0,32L48,37.3C96,43,192,53,288,58.7C384,64,480,64,576,58.7C672,53,768,43,864,42.7C960,43,1056,53,1152,58.7C1248,64,1344,64,1392,64L1440,64L1440,74L1392,74C1344,74,1248,74,1152,74C1056,74,960,74,864,74C768,74,672,74,576,74C480,74,384,74,288,74C192,74,96,74,48,74L0,74Z"></path>
                </svg>
            </div>
        </section>

        <!-- Products Overview Section -->
        <section id="products" class="py-20 bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="text-center mb-16">
                    <h2 class="font-display text-4xl font-bold text-slate-900 mb-4">Demo Modules</h2>
                    <p class="text-xl text-slate-500 max-w-3xl mx-auto">
                        Each module is a reference implementation. The sandbox shows it with test data only.
                    </p>
                </div>

                <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                    <!-- Exchange -->
                    <div class="product-card exchange bg-gray-50 rounded-2xl p-8 shadow-lg">
                        <div class="flex items-start justify-between mb-6">
                            <div class="w-16 h-16 bg-purple-100 rounded-xl flex items-center justify-center feature-icon">
                                <svg class="w-8 h-8 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path>
                                </svg>
                            </div>
                            <span class="bg-purple-100 text-purple-700 px-3 py-1 rounded-full text-sm font-semibold">Demo module</span>
                        </div>
                        
                        <h3 class="text-2xl font-bold text-slate-900 mb-4">{{ config('brand.name', 'Zelta') }} Exchange</h3>
                        <p class="text-slate-500 mb-6">
                            The exchange module matches buy and sell orders for crypto and fiat currency pairs. The sandbox runs it with test data only.
                        </p>
                        
                        <div class="space-y-3 mb-6">
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Order matching engine</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Limit & market orders</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>API access</span>
                            </div>
                        </div>
                        
                        <div class="flex items-center justify-between">
                            <a href="{{ route('subproducts.exchange') }}" class="text-purple-600 font-semibold hover:text-purple-700">
                                Learn more →
                            </a>
                            <span class="text-sm text-gray-500">Sandbox demo</span>
                        </div>
                    </div>

                    <!-- Lending -->
                    <div class="product-card lending bg-gray-50 rounded-2xl p-8 shadow-lg">
                        <div class="flex items-start justify-between mb-6">
                            <div class="w-16 h-16 bg-green-100 rounded-xl flex items-center justify-center feature-icon">
                                <svg class="w-8 h-8 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"></path>
                                </svg>
                            </div>
                            <span class="bg-green-100 text-green-700 px-3 py-1 rounded-full text-sm font-semibold">Demo module</span>
                        </div>
                        
                        <h3 class="text-2xl font-bold text-slate-900 mb-4">{{ config('brand.name', 'Zelta') }} Lending</h3>
                        <p class="text-slate-500 mb-6">
                            The lending module handles peer-to-peer loan applications, credit scoring and repayments. The sandbox runs it with test data only.
                        </p>
                        
                        <div class="space-y-3 mb-6">
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Loan applications</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Repayment schedules</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Automated credit scoring</span>
                            </div>
                        </div>
                        
                        <div class="flex items-center justify-between">
                            <a href="{{ route('subproducts.lending') }}" class="text-green-600 font-semibold hover:text-green-700">
                                Learn more →
                            </a>
                            <span class="text-sm text-gray-500">Sandbox demo</span>
                        </div>
                    </div>

                    <!-- Stablecoins -->
                    <div class="product-card stablecoins bg-gray-50 rounded-2xl p-8 shadow-lg">
                        <div class="flex items-start justify-between mb-6">
                            <div class="w-16 h-16 bg-yellow-100 rounded-xl flex items-center justify-center feature-icon">
                                <svg class="w-8 h-8 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                            <span class="bg-yellow-100 text-yellow-700 px-3 py-1 rounded-full text-sm font-semibold">Demo module</span>
                        </div>

                        <h3 class="text-2xl font-bold text-slate-900 mb-4">{{ config('brand.name', 'Zelta') }} Stablecoins</h3>
                        <p class="text-slate-500 mb-6">
                            The stablecoin module models how a token is minted, redeemed and backed by reserves. The sandbox runs it with test data only. It is a reference implementation, and no token is issued or offered.
                        </p>

                        <div class="space-y-3 mb-6">
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Mint and redeem workflows</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Reserve tracking</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Collateral liquidation</span>
                            </div>
                        </div>

                        <div class="flex items-center justify-between">
                            <a href="{{ route('subproducts.stablecoins') }}" class="text-yellow-600 font-semibold hover:text-yellow-700">
                                Learn more →
                            </a>
                            <span class="text-sm text-gray-500">Sandbox demo</span>
                        </div>
                    </div>

                    <!-- Treasury -->
                    <div class="product-card treasury bg-gray-50 rounded-2xl p-8 shadow-lg">
                        <div class="flex items-start justify-between mb-6">
                            <div class="w-16 h-16 bg-blue-100 rounded-xl flex items-center justify-center feature-icon">
                                <svg class="w-8 h-8 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"></path>
                                </svg>
                            </div>
                            <span class="bg-blue-100 text-blue-700 px-3 py-1 rounded-full text-sm font-semibold">Demo module</span>
                        </div>

                        <h3 class="text-2xl font-bold text-slate-900 mb-4">{{ config('brand.name', 'Zelta') }} Treasury</h3>
                        <p class="text-slate-500 mb-6">
                            The treasury module models how cash is allocated and how portfolios are rebalanced. The sandbox runs it with test data only.
                        </p>

                        <div class="space-y-3 mb-6">
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Cash allocation strategies</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Portfolio rebalancing</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Risk management</span>
                            </div>
                            <div class="flex items-center text-slate-600">
                                <svg class="w-5 h-5 text-green-500 mr-3" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                <span>Approval steps for rebalancing</span>
                            </div>
                        </div>

                        <div class="flex items-center justify-between">
                            <a href="{{ route('subproducts.treasury') }}" class="text-blue-600 font-semibold hover:text-blue-700">
                                Learn more →
                            </a>
                            <span class="text-sm text-gray-500">Sandbox demo</span>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <p class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8 pb-12 text-xs text-slate-400 text-center">The modules include integration adapters for third-party APIs. No partnership or endorsement is implied.</p>

        <!-- CTA Section -->
        <section class="bg-fa-navy relative overflow-hidden">
            <div class="absolute inset-0 bg-dot-pattern"></div>
            <div class="relative max-w-4xl mx-auto text-center px-4 sm:px-6 lg:px-8 py-20">
                <h2 class="font-display text-3xl md:text-4xl font-bold text-white mb-4">Optional sub-product modules</h2>
                <p class="text-lg text-slate-400 mb-10 max-w-2xl mx-auto">
                    Each module is an open-source component. You can switch it on in your own deployment.
                </p>
                <div class="flex flex-col sm:flex-row gap-4 justify-center">
                    <a href="{{ route('register') }}" class="btn-primary px-8 py-4 text-lg">
                        Get Started Free
                    </a>
                    <a href="{{ route('platform') }}" class="btn-outline px-8 py-4 text-lg">
                        Platform Overview
                    </a>
                </div>
            </div>
        </section>
@endsection

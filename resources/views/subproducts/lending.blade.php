@extends('layouts.public')

@section('title', config('brand.name', 'Zelta') . ' Lending - Peer-to-Peer Lending Module Demo')

@section('seo')
    @include('partials.seo', [
        'title' => config('brand.name', 'Zelta') . ' Lending - Peer-to-Peer Lending Module Demo',
        'description' => 'The ' . config('brand.name', 'Zelta') . ' lending module handles peer-to-peer loans from application to repayment. It includes credit scoring and collateral management. The sandbox runs it with test data only.',
        'keywords' => config('brand.name', 'Zelta') . ' Lending, peer-to-peer lending module, loan origination, credit scoring',
    ])

    <x-schema type="breadcrumb" :data="[['name' => 'Home', 'url' => url('/')], ['name' => 'Lending', 'url' => url('/subproducts/lending')]]" />
@endsection


@section('content')

        <x-site.hero :title="config('brand.name', 'Zelta') . ' Lending'">
            <x-slot:before>
                <p class="text-sm text-slate-400">Sandbox Demo</p>
            </x-slot:before>
            <p>
                The lending module handles peer-to-peer loans from application to repayment. The sandbox runs it with test data only.
            </p>
        </x-site.hero>

        <!-- Features Preview -->
        <section class="site-section bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <x-site.section-head title="Lending Module Features">
                    The module covers loan applications, credit scoring and repayments.
                </x-site.section-head>

                <div class="grid md:grid-cols-2 gap-8">
                    <div class="card-feature !p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-4">Borrower Workflows</h3>
                        <ul class="space-y-2 text-slate-600">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Configurable interest rates
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Approval workflow
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Repayment schedules
                            </li>
                        </ul>
                    </div>

                    <div class="card-feature !p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-4">Loan Records</h3>
                        <ul class="space-y-2 text-slate-600">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Collateral management
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Credit scoring and risk rating
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                                </svg>
                                Event-sourced loan history
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </section>

        <!-- Decentralised Finance Lending Callout -->
        <section class="site-section bg-slate-50 border-y border-slate-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="card-feature !p-8 flex flex-col md:flex-row md:items-center justify-between gap-6">
                    <div>
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-2">Decentralised Lending and Flash Loans</h3>
                        <p class="text-slate-500 max-w-xl">
                            The decentralised finance module has an adapter for the Aave lending protocol. It also includes a flash loan workflow. Integration adapters for third-party APIs; no partnership or endorsement implied.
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

        <x-site.cta title="Explore Peer-to-Peer Lending">
            You can try the whole loan cycle in the sandbox. It starts with an application and ends with the last repayment.
            <x-slot:actions>
                <a href="{{ route('lending.index') }}" class="btn-primary btn-lg">
                    Explore the Lending Demo
                </a>
                <a href="{{ route('gcu') }}" class="btn-outline-dark btn-lg">
                    GCU demo
                </a>
            </x-slot:actions>
        </x-site.cta>

@endsection
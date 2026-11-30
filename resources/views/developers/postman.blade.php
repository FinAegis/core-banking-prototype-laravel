@extends('layouts.public')

@section('title', 'Postman Collection - ' . config('brand.name', 'Zelta'))

@php
    // The published files keep their original names; the download attribute renames them per brand.
    $collectionFile  = 'Zelta-API.postman_collection.json';
    $environmentFile = 'Zelta-Environment.postman_environment.json';
@endphp

@section('seo')
    @include('partials.seo', [
        'title' => 'Postman Collection - ' . config('brand.name', 'Zelta'),
        'description' => 'The ' . config('brand.name', 'Zelta') . ' Postman collection holds the documented API requests. Import it into Postman to try the API.',
        'keywords' => config('brand.name', 'Zelta') . ' API, Postman collection, API testing, developer tools',
    ])
@endsection

@section('content')
    <div class="bg-white">
        <!-- Header -->
        <div class="bg-gradient-to-r from-orange-600 to-red-600">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-24">
                <div class="text-center">
                    <h1 class="text-4xl font-bold text-white sm:text-5xl lg:text-6xl">
                        Postman Collection
                    </h1>
                    <p class="mt-6 text-xl text-orange-100 max-w-3xl mx-auto">
                        The Postman collection holds the documented {{ config('brand.name', 'Zelta') }} API requests. Import it into Postman to try the API without writing code.
                    </p>
                </div>
            </div>
        </div>

        <!-- Main Content -->
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-16">
            
            <!-- Quick Download Section -->
            <div class="text-center mb-16">
                <div class="bg-gradient-to-r from-orange-50 to-red-50 rounded-lg p-8 mb-8">
                    <div class="flex items-center justify-center mb-6">
                        <div class="w-20 h-20 bg-orange-100 rounded-lg flex items-center justify-center">
                            <svg class="w-10 h-10 text-orange-600" fill="currentColor" viewBox="0 0 24 24">
                                <path d="M13.527.099C6.955-.744.942 3.9.099 10.473c-.843 6.572 3.8 12.584 10.373 13.428 6.573.843 12.587-3.801 13.428-10.374C24.744 6.955 20.101.943 13.527.099zM15.7 5.35c.146-.573.5-1.09 1.025-1.493a4.33 4.33 0 011.743-.635c.506-.097 1.021-.044 1.492.152a3.233 3.233 0 011.18.73c.323.323.573.717.725 1.14.07.195.107.4.107.608 0 .208-.037.413-.107.608a3.233 3.233 0 01-.725 1.14c-.323.323-.717.573-1.14.725a3.233 3.233 0 01-1.18.107c-.506-.097-1.021-.044-1.492.152a4.33 4.33 0 00-1.743.635c-.525.403-.879.92-1.025 1.493L12.56 10.62a1.666 1.666 0 00-.107-.608c0-.208.037-.413.107-.608.152-.423.402-.817.725-1.14.323-.323.717-.573 1.14-.725.195-.07.4-.107.608-.107.208 0 .413.037.608.107.423.152.817.402 1.14.725.323.323.573.717.725 1.14.07.195.107.4.107.608 0 .208-.037.413-.107.608-.152.423-.402.817-.725 1.14-.323.323-.717.573-1.14.725-.195.07-.4.107-.608.107-.208 0-.413-.037-.608-.107a3.233 3.233 0 01-1.14-.725 3.233 3.233 0 01-.725-1.14z"/>
                            </svg>
                        </div>
                    </div>
                    <h2 class="text-3xl font-bold text-gray-900 mb-4">Download Postman Collection</h2>
                    <p class="text-lg text-gray-600 mb-8">The collection is generated from the OpenAPI specification. The environment file holds the base address and your API key.</p>
                    
                    <div class="flex flex-col sm:flex-row justify-center space-y-4 sm:space-y-0 sm:space-x-4">
                        <a href="/postman/{{ $collectionFile }}" 
                           download="{{ config('brand.name', 'Zelta') }}-API.postman_collection.json"
                           class="bg-orange-600 text-white px-8 py-3 rounded-lg font-semibold hover:bg-orange-700 transition duration-200">
                            Download Collection
                        </a>
                        <a href="/postman/{{ $environmentFile }}" 
                           download="{{ config('brand.name', 'Zelta') }}-Environment.postman_environment.json"
                           class="bg-white text-orange-600 border-2 border-orange-600 px-8 py-3 rounded-lg font-semibold hover:bg-orange-50 transition duration-200">
                            Download Environment
                        </a>
                    </div>
                </div>
            </div>

            <!-- Installation Guide -->
            <section class="mb-16">
                <h2 class="text-3xl font-bold text-gray-900 mb-8">Installation Guide</h2>
                
                <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
                    <div class="space-y-6">
                        <div class="border rounded-lg p-6">
                            <div class="flex items-center mb-4">
                                <div class="w-8 h-8 bg-blue-100 rounded-full flex items-center justify-center mr-3">
                                    <span class="text-blue-600 font-bold">1</span>
                                </div>
                                <h3 class="text-xl font-semibold">Import Collection</h3>
                            </div>
                            <p class="text-gray-600 mb-4">Open Postman and import the collection file you downloaded.</p>
                            <div class="bg-gray-50 border border-gray-200 rounded-lg p-4">
                                <div class="flex items-center space-x-2 text-sm">
                                    <span class="bg-white px-3 py-1 rounded border border-gray-300 font-medium">File</span>
                                    <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                    </svg>
                                    <span class="bg-white px-3 py-1 rounded border border-gray-300 font-medium">Import</span>
                                    <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                    </svg>
                                    <span class="bg-blue-50 px-3 py-1 rounded border border-blue-200 font-medium text-blue-700">{{ config('brand.name', 'Zelta') }}-API.postman_collection.json</span>
                                </div>
                            </div>
                        </div>

                        <div class="border rounded-lg p-6">
                            <div class="flex items-center mb-4">
                                <div class="w-8 h-8 bg-blue-100 rounded-full flex items-center justify-center mr-3">
                                    <span class="text-blue-600 font-bold">2</span>
                                </div>
                                <h3 class="text-xl font-semibold">Set Up the Environment</h3>
                            </div>
                            <p class="text-gray-600 mb-4">Import the environment file. It holds the variables the requests use.</p>
                            <div class="bg-gray-50 border border-gray-200 rounded-lg p-4">
                                <div class="flex items-center space-x-2 text-sm">
                                    <span class="bg-white px-3 py-1 rounded border border-gray-300 font-medium">Environments</span>
                                    <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                    </svg>
                                    <span class="bg-white px-3 py-1 rounded border border-gray-300 font-medium">Import</span>
                                    <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5l7 7-7 7"></path>
                                    </svg>
                                    <span class="bg-blue-50 px-3 py-1 rounded border border-blue-200 font-medium text-blue-700">{{ config('brand.name', 'Zelta') }}-Environment.postman_environment.json</span>
                                </div>
                            </div>
                        </div>

                        <div class="border rounded-lg p-6">
                            <div class="flex items-center mb-4">
                                <div class="w-8 h-8 bg-blue-100 rounded-full flex items-center justify-center mr-3">
                                    <span class="text-blue-600 font-bold">3</span>
                                </div>
                                <h3 class="text-xl font-semibold">Configure API Key</h3>
                            </div>
                            <p class="text-gray-600 mb-4">Put your API key in the environment variables.</p>
                            <div class="bg-gray-50 border border-gray-200 rounded-lg p-4">
                                <div class="flex items-start space-x-3">
                                    <div class="flex-shrink-0">
                                        <svg class="w-5 h-5 text-blue-500 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path>
                                        </svg>
                                    </div>
                                    <div class="flex-1">
                                        <p class="text-sm font-medium text-gray-900">Configure API Key</p>
                                        <p class="text-sm text-gray-600 mt-1">Replace the value of the <code class="bg-white px-2 py-1 rounded text-xs border border-gray-200">api_key</code> variable with your own API key.</p>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="bg-gray-50 rounded-lg p-6">
                        <h3 class="text-lg font-semibold mb-4">Environment Variables</h3>
                        <div class="space-y-3">
                            <div class="bg-white rounded-lg p-3 border border-gray-200">
                                <div class="flex justify-between items-center">
                                    <div class="flex items-center space-x-2">
                                        <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"></path>
                                        </svg>
                                        <code class="text-sm font-medium text-blue-600">base_url</code>
                                    </div>
                                    <span class="text-sm text-gray-600">{{ config('app.url') }}/api/v2</span>
                                </div>
                            </div>
                            <div class="bg-white rounded-lg p-3 border border-gray-200">
                                <div class="flex justify-between items-center">
                                    <div class="flex items-center space-x-2">
                                        <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"></path>
                                        </svg>
                                        <code class="text-sm font-medium text-blue-600">sandbox_url</code>
                                    </div>
                                    <span class="text-sm text-gray-600">{{ config('app.url') }}/api/v2</span>
                                </div>
                            </div>
                            <div class="bg-white rounded-lg p-3 border border-gray-200">
                                <div class="flex justify-between items-center">
                                    <div class="flex items-center space-x-2">
                                        <svg class="w-4 h-4 text-orange-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path>
                                        </svg>
                                        <code class="text-sm font-medium text-orange-600">api_key</code>
                                    </div>
                                    <span class="text-sm text-gray-500 italic">your_api_key_here</span>
                                </div>
                            </div>
                            <div class="bg-white rounded-lg p-3 border border-gray-200">
                                <div class="flex justify-between items-center">
                                    <div class="flex items-center space-x-2">
                                        <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z"></path>
                                        </svg>
                                        <code class="text-sm font-medium text-gray-600">account_uuid</code>
                                    </div>
                                    <span class="text-sm text-gray-500 italic">set_after_account_creation</span>
                                </div>
                            </div>
                            <div class="bg-white rounded-lg p-3 border border-gray-200">
                                <div class="flex justify-between items-center">
                                    <div class="flex items-center space-x-2">
                                        <svg class="w-4 h-4 text-gray-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path>
                                        </svg>
                                        <code class="text-sm font-medium text-gray-600">transfer_uuid</code>
                                    </div>
                                    <span class="text-sm text-gray-500 italic">set_after_transfer_creation</span>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Collection Overview -->
            <section class="mb-16">
                <h2 class="text-3xl font-bold text-gray-900 mb-4">Collection Overview</h2>
                <p class="text-gray-600 mb-8">The collection is grouped by API path. These are some of its folders.</p>
                
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">
                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-green-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-green-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4M7.835 4.697a3.42 3.42 0 001.946-.806 3.42 3.42 0 014.438 0 3.42 3.42 0 001.946.806 3.42 3.42 0 013.138 3.138 3.42 3.42 0 00.806 1.946 3.42 3.42 0 010 4.438 3.42 3.42 0 00-.806 1.946 3.42 3.42 0 01-3.138 3.138 3.42 3.42 0 00-1.946.806 3.42 3.42 0 01-4.438 0 3.42 3.42 0 00-1.946-.806 3.42 3.42 0 01-3.138-3.138 3.42 3.42 0 00-.806-1.946 3.42 3.42 0 010-4.438 3.42 3.42 0 00.806-1.946 3.42 3.42 0 013.138-3.138z"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">Authentication</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests for signing in, tokens, passkeys and two-factor authentication.</p>
                        <span class="text-sm text-green-600 font-medium">Folder: auth</span>
                    </div>

                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-blue-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">Accounts</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests that open accounts and read their balances.</p>
                        <span class="text-sm text-blue-600 font-medium">Folder: accounts</span>
                    </div>

                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-purple-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-purple-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">Wallet</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests for wallet addresses, balances, quotes and non-custodial sends.</p>
                        <span class="text-sm text-purple-600 font-medium">Folder: v1/wallet</span>
                    </div>

                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-yellow-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-yellow-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">Exchange Rates</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests that read exchange rates and their providers.</p>
                        <span class="text-sm text-yellow-600 font-medium">Folder: exchange-rates</span>
                    </div>

                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-red-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-red-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">Workflows</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests that list workflows, their status and their compensation steps.</p>
                        <span class="text-sm text-red-600 font-medium">Folder: workflows</span>
                    </div>

                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-indigo-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-indigo-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 17h5l-5 5v-5zM4 19h6v2a2 2 0 002 2h4a2 2 0 002-2v-2h2a2 2 0 002-2V9a2 2 0 00-2-2h-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v2H4a2 2 0 00-2 2v8a2 2 0 002 2z"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">Webhooks</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests that set up webhooks and list their deliveries.</p>
                        <span class="text-sm text-indigo-600 font-medium">Folder: webhooks</span>
                    </div>

                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-cyan-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-cyan-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">CrossChain</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests for bridge quotes, bridge transfers and swaps between networks. The bridge adapters cover Wormhole, LayerZero and Axelar. Integration adapters for third-party APIs; no partnership or endorsement implied.</p>
                        <span class="text-sm text-cyan-600 font-medium">Folder: v1/crosschain</span>
                    </div>

                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-emerald-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">Decentralised Finance</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests for swap quotes across decentralised exchanges, lending markets, staking and positions. The adapters cover Uniswap, Curve, Aave and Lido.</p>
                        <span class="text-sm text-emerald-600 font-medium">Folder: v1/defi</span>
                    </div>

                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-rose-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-rose-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">Regulatory Reporting</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests for the reporting modules. These modules are modelled on European markets and crypto-asset rules and on the Travel Rule.</p>
                        <span class="text-sm text-rose-600 font-medium">Folder: regtech</span>
                    </div>

                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-violet-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-violet-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">Mobile</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests for the mobile app, such as devices, biometric sign-in, notifications and sessions.</p>
                        <span class="text-sm text-violet-600 font-medium">Folder: mobile</span>
                    </div>

                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-amber-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-amber-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 13.255A23.931 23.931 0 0112 15c-3.183 0-6.22-.62-9-1.745M16 6V4a2 2 0 00-2-2h-4a2 2 0 00-2 2v2m4 6h.01M5 20h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">Partner API</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests for partner billing, usage, branding, SDK generation and embeddable widgets.</p>
                        <span class="text-sm text-amber-600 font-medium">Folder: partner</span>
                    </div>

                    <div class="border rounded-lg p-6">
                        <div class="w-12 h-12 bg-sky-100 rounded-lg flex items-center justify-center mb-4">
                            <svg class="w-6 h-6 text-sky-600" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z"/>
                            </svg>
                        </div>
                        <h3 class="text-lg font-semibold mb-2">AI</h3>
                        <p class="text-gray-600 text-sm mb-3">Requests that query transactions in plain language, analyse spending and list the agent tools.</p>
                        <span class="text-sm text-sky-600 font-medium">Folder: ai</span>
                    </div>
                </div>
            </section>

            <!-- Test Scripts -->
            <section class="mb-16">
                <h2 class="text-3xl font-bold text-gray-900 mb-4">Adding Test Scripts</h2>
                <p class="text-gray-600 mb-8">The collection does not include test scripts. You can add your own in Postman, as in the example below.</p>
                
                <div class="bg-gray-50 rounded-lg p-8">
                    <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
                        <div>
                            <h3 class="text-lg font-semibold mb-4">What a Test Script Can Check</h3>
                            <ul class="space-y-3">
                                <li class="flex items-start">
                                    <svg class="w-5 h-5 text-green-500 mr-3 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path>
                                    </svg>
                                    <span class="text-gray-700">Response status code validation</span>
                                </li>
                                <li class="flex items-start">
                                    <svg class="w-5 h-5 text-green-500 mr-3 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path>
                                    </svg>
                                    <span class="text-gray-700">JSON schema validation</span>
                                </li>
                                <li class="flex items-start">
                                    <svg class="w-5 h-5 text-green-500 mr-3 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path>
                                    </svg>
                                    <span class="text-gray-700">Saving response values into variables</span>
                                </li>
                                <li class="flex items-start">
                                    <svg class="w-5 h-5 text-green-500 mr-3 mt-0.5" fill="currentColor" viewBox="0 0 20 20">
                                        <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"></path>
                                    </svg>
                                    <span class="text-gray-700">Response time assertions</span>
                                </li>
                            </ul>
                        </div>

                        <div>
                            <h3 class="text-lg font-semibold mb-4">Example Test Script</h3>
                            <x-code-block language="javascript">
pm.test("Status code is 200", function () {
    pm.response.to.have.status(200);
});

pm.test("Response has data property", function () {
    const jsonData = pm.response.json();
    pm.expect(jsonData).to.have.property('data');
});

pm.test("Account UUID is valid", function () {
    const jsonData = pm.response.json();
    pm.expect(jsonData.data.uuid).to.be.a('string');
    
    // Set account UUID for use in other requests
    pm.environment.set("account_uuid", jsonData.data.uuid);
});
                            </x-code-block>
                        </div>
                    </div>
                </div>
            </section>

            <!-- Support -->
            <section class="bg-orange-50 rounded-lg p-8">
                <div class="text-center">
                    <h2 class="text-2xl font-bold text-gray-900 mb-4">Need Help?</h2>
                    <p class="text-gray-600 mb-6">If a request in the collection does not work, check the API docs first. You can also contact us.</p>
                    <div class="flex flex-col sm:flex-row justify-center space-y-4 sm:space-y-0 sm:space-x-4">
                        <a href="{{ route('developers.show', 'api-docs') }}" class="bg-orange-600 text-white px-6 py-3 rounded-lg font-semibold hover:bg-orange-700 transition duration-200">
                            View API Docs
                        </a>
                        <a href="{{ route('support.contact') }}" class="bg-white text-orange-600 border-2 border-orange-600 px-6 py-3 rounded-lg font-semibold hover:bg-orange-50 transition duration-200">
                            Contact Support
                        </a>
                    </div>
                </div>
            </section>
        </div>
    </div>
@endsection

@push('scripts')
<script>
function copyCode(button) {
    const codeBlock = button.parentElement.querySelector('code');
    const text = codeBlock.textContent;
    
    navigator.clipboard.writeText(text).then(() => {
        const originalHTML = button.innerHTML;
        button.innerHTML = '<svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>';
        button.classList.add('text-green-400');
        
        setTimeout(() => {
            button.innerHTML = originalHTML;
            button.classList.remove('text-green-400');
        }, 2000);
    });
}
</script>
@endpush
@extends('layouts.public')

@section('title', 'Cross-Chain and Decentralised Finance - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Cross-Chain and Decentralised Finance Integration - ' . config('brand.name', 'Zelta'),
        'description' => 'The cross-chain module moves assets between blockchains through bridge adapters for Wormhole, Circle\'s Cross-Chain Transfer Protocol, LayerZero and Axelar. The decentralised finance module has connectors for Uniswap, Aave, Curve and Lido. Integration adapters for third-party APIs; no partnership or endorsement implied.',
        'keywords' => 'cross-chain, DeFi, bridge protocol, Wormhole, Circle CCTP, LayerZero, Axelar, Uniswap, Aave, Curve, Lido, decentralised exchange, flash loans, multi-chain portfolio',
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Cross-Chain and Decentralised Finance', 'url' => url('/features/crosschain-defi')]
    ]" />
@endsection

@section('content')

    <x-site.hero title="Cross-Chain and Decentralised Finance Integration">
        <p>
            The cross-chain module moves assets from one blockchain to another through bridge adapters. The decentralised finance module connects to decentralised exchanges, lending protocols and staking protocols. Integration adapters for third-party APIs; no partnership or endorsement implied.
        </p>
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Get Started
            </a>
            <a href="#api-endpoints" class="btn-outline btn-lg">
                Explore API
            </a>
        </x-slot:actions>
    </x-site.hero>

    <!-- Bridge Protocols Overview -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Bridge Protocols</h2>
            <p class="site-lead max-w-2xl mb-12">
                The module has bridge adapters for Wormhole, Circle's Cross-Chain Transfer Protocol, LayerZero and Axelar. They are reference adapters. In a test environment they answer with simulated transfers. In production an adapter without a live connection refuses the transfer. The module compares the fees of all bridges before a transfer.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-8">
                <!-- Wormhole -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-2xl font-bold mb-3">Wormhole</h3>
                    <p class="text-slate-500 mb-4">
                        Wormhole is a message-passing protocol. A network of guardians confirms each message. The adapter encodes the contract call, checks it with a dry run and passes the transfer to a relayer you set up.
                    </p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-center">
                            <svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Message passing between chains
                        </li>
                        <li class="flex items-center">
                            <svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Messages confirmed by guardians
                        </li>
                        <li class="flex items-center">
                            <svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Token transfers between chains
                        </li>
                    </ul>
                </div>

                <!-- LayerZero -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-2xl font-bold mb-3">LayerZero</h3>
                    <p class="text-slate-500 mb-4">
                        LayerZero is a messaging protocol that links many blockchains. Its security is set through oracles and relayers. The adapter uses LayerZero's token standard to move tokens.
                    </p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-center">
                            <svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Messages across many chains
                        </li>
                        <li class="flex items-center">
                            <svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Security settings you can choose
                        </li>
                        <li class="flex items-center">
                            <svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Token transfers between chains
                        </li>
                    </ul>
                </div>

                <!-- Axelar -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-2xl font-bold mb-3">Axelar</h3>
                    <p class="text-slate-500 mb-4">
                        Axelar is a network that connects blockchains. Validators secure it through proof of stake. Its General Message Passing can carry contract calls from one chain to another.
                    </p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-center">
                            <svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Secured by proof of stake
                        </li>
                        <li class="flex items-center">
                            <svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            General Message Passing
                        </li>
                        <li class="flex items-center">
                            <svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Contract calls across chains
                        </li>
                    </ul>
                </div>
                <!-- Circle CCTP -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-2xl font-bold mb-3">Circle CCTP</h3>
                    <p class="text-slate-500 mb-4">
                        Circle's Cross-Chain Transfer Protocol burns USDC on one chain and mints it on another.
                    </p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-center">
                            <svg class="w-4 h-4 text-blue-600 mr-2 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Moves USDC without a wrapped token
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Decentralised Finance Protocols -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">Decentralised Finance Protocol Connectors</h2>
            <p class="site-lead max-w-2xl mb-12">
                One API connects to several third-party decentralised finance protocols. Uniswap and Aave have connectors for live calls. Aave market rates, Curve, Lido and flash loans are simulated for now, and production refuses simulated answers.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-8">
                <!-- Uniswap V3 -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-2">Uniswap V3</h3>
                    <span class="inline-block bg-slate-100 text-slate-700 text-xs font-medium px-2 py-1 rounded mb-3">Exchange</span>
                    <p class="text-slate-500 text-sm">
                        Uniswap is a decentralised exchange. The adapter gets price quotes and builds swap transactions. It can route a swap through several pools and stops when the price moves past your slippage limit.
                    </p>
                </div>

                <!-- Aave V3 -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-2">Aave V3</h3>
                    <span class="inline-block bg-slate-100 text-slate-700 text-xs font-medium px-2 py-1 rounded mb-3">Lending</span>
                    <p class="text-slate-500 text-sm">
                        Aave is a lending protocol. The adapter can supply, borrow and repay assets. It also supports flash loans.
                    </p>
                </div>

                <!-- Curve -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-2">Curve Finance</h3>
                    <span class="inline-block bg-slate-100 text-slate-700 text-xs font-medium px-2 py-1 rounded mb-3">Stableswap</span>
                    <p class="text-slate-500 text-sm">
                        Curve is an exchange built for stablecoins and other pegged assets. The adapter swaps between them.
                    </p>
                </div>

                <!-- Lido -->
                <div class="card-feature !p-8">
                    <div class="icon-box mb-6">
                        <svg class="w-7 h-7" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 7l-8-4-8 4m16 0l-8 4m8-4v10l-8 4m0-10L4 7m8 4v10M4 7v10l8 4"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-bold mb-2">Lido</h3>
                    <span class="inline-block bg-slate-100 text-slate-700 text-xs font-medium px-2 py-1 rounded mb-3">Liquid Staking</span>
                    <p class="text-slate-500 text-sm">
                        Lido is a liquid staking protocol. The adapter stakes ether and receives stETH in return.
                    </p>
                </div>
            </div>
        </div>
    </section>

    <!-- API Endpoints -->
    <section id="api-endpoints" class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">API Endpoints</h2>
            <p class="site-lead max-w-2xl mb-12">
                One REST API covers bridging and decentralised finance. Every endpoint needs a bearer token.
            </p>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <!-- Cross-Chain Endpoints -->
                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-4">Cross-Chain Bridging</h3>
                    <p class="text-slate-500 mb-6">These endpoints list the chains, return quotes and start bridge transfers.</p>
                    <div class="space-y-3">
                        <div class="flex items-center justify-between p-3 bg-slate-50 rounded-lg">
                            <div class="flex items-center">
                                <span class="bg-blue-100 text-blue-800 text-xs font-medium px-2 py-1 rounded">GET</span>
                                <span class="ml-3 min-w-0 break-all font-mono text-sm">/api/v1/crosschain/chains</span>
                            </div>
                        </div>
                        <div class="flex items-center justify-between p-3 bg-slate-50 rounded-lg">
                            <div class="flex items-center">
                                <span class="bg-green-100 text-green-800 text-xs font-medium px-2 py-1 rounded">POST</span>
                                <span class="ml-3 min-w-0 break-all font-mono text-sm">/api/v1/crosschain/bridge/quote</span>
                            </div>
                        </div>
                        <div class="flex items-center justify-between p-3 bg-slate-50 rounded-lg">
                            <div class="flex items-center">
                                <span class="bg-green-100 text-green-800 text-xs font-medium px-2 py-1 rounded">POST</span>
                                <span class="ml-3 min-w-0 break-all font-mono text-sm">/api/v1/crosschain/bridge/initiate</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Decentralised Finance Endpoints -->
                <div class="card-feature !p-8">
                    <h3 class="font-display text-2xl font-bold mb-4">Decentralised Finance Operations</h3>
                    <p class="text-slate-500 mb-6">These endpoints quote swaps and show portfolios.</p>
                    <div class="space-y-3">
                        <div class="flex items-center justify-between p-3 bg-slate-50 rounded-lg">
                            <div class="flex items-center">
                                <span class="bg-green-100 text-green-800 text-xs font-medium px-2 py-1 rounded">POST</span>
                                <span class="ml-3 min-w-0 break-all font-mono text-sm">/api/v1/defi/swap/quote</span>
                            </div>
                        </div>
                        <div class="flex items-center justify-between p-3 bg-slate-50 rounded-lg">
                            <div class="flex items-center">
                                <span class="bg-blue-100 text-blue-800 text-xs font-medium px-2 py-1 rounded">GET</span>
                                <span class="ml-3 min-w-0 break-all font-mono text-sm">/api/v1/defi/portfolio</span>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Code Example -->
            <div class="mt-12 max-w-4xl">
                <h3 class="font-display text-xl font-bold mb-4">Example: Get Bridge Quote</h3>
                <div class="bg-slate-900 rounded-xl p-6 text-slate-200 font-mono text-sm overflow-x-auto">
                    <pre><code>// Request a bridge quote across providers
const response = await fetch('{{ config('app.url') }}/api/v1/crosschain/bridge/quote', {
  method: 'POST',
  headers: {
    'Authorization': 'Bearer YOUR_API_TOKEN',
    'Content-Type': 'application/json'
  },
  body: JSON.stringify({
    from_chain: 'ethereum',
    to_chain: 'polygon',
    token: 'USDC',
    amount: '1000.00'
  })
});

const { simulated, data } = await response.json();

// One quote for each bridge that supports the route
console.log('Simulated:', simulated);
console.log('Fee:', data[0].fee, data[0].fee_currency);
console.log('Seconds:', data[0].estimated_time_seconds);</code></pre>
                </div>
            </div>
        </div>
    </section>

    <!-- Technical Features -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Technical Features</h2>

            <div class="grid grid-cols-1 md:grid-cols-2 gap-8">
                <!-- Multi-Chain Portfolio -->
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-4">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2V6zM14 6a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2V6zM4 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2H6a2 2 0 01-2-2v-2zM14 16a2 2 0 012-2h2a2 2 0 012 2v2a2 2 0 01-2 2h-2a2 2 0 01-2-2v-2z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-bold">Multi-Chain Portfolio</h3>
                    </div>
                    <p class="text-slate-500 mb-4">
                        The portfolio view shows assets from all supported blockchains in one place. It adds up the balances and tracks how they change over time.
                    </p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Balances from Ethereum, Polygon, Arbitrum, Optimism, Base, BNB Smart Chain, Solana and Tron
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Values in US dollars from price feeds
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            How much is held on each chain
                        </li>
                    </ul>
                </div>

                <!-- Cross-Chain Swaps -->
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-4">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 16V4m0 0L3 8m4-4l4 4m6 0v12m0 0l4-4m-4 4l-4-4"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-bold">Cross-Chain Swaps</h3>
                    </div>
                    <p class="text-slate-500 mb-4">
                        A cross-chain swap moves a token to another blockchain and swaps it there. The module runs the bridge step and the swap step as one saga. If the swap fails after the bridge step, the token stays on the new blockchain and the answer says so.
                    </p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Bridge and swap in one API call
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Slippage limits on every swap
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Fee comparison across bridges
                        </li>
                    </ul>
                </div>

                <!-- Flash Loans -->
                <div class="card-feature !p-8">
                    <div class="flex items-center mb-4">
                        <div class="icon-box mr-4">
                            <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-bold">Flash Loans</h3>
                    </div>
                    <p class="text-slate-500 mb-4">
                        A flash loan is borrowed and repaid within one transaction, so it needs no collateral. Developers use it for collateral swaps and similar strategies.
                    </p>
                    <ul class="space-y-2 text-sm text-slate-500">
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Flash loans through Aave V3
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Fee estimate before each loan
                        </li>
                        <li class="flex items-start">
                            <svg class="w-5 h-5 text-blue-600 mr-2 mt-0.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path>
                            </svg>
                            Availability check for each chain
                        </li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Architecture Overview -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-4">How It Works</h2>
            <p class="site-lead max-w-2xl mb-12">
                An orchestration layer chooses the bridge or protocol for each operation. It compares cost, speed and security.
            </p>

            <div class="max-w-4xl">
                <div class="bg-slate-900 rounded-xl p-6 text-slate-200 font-mono text-sm overflow-x-auto">
                    <pre><code>                    +------------------+
                    |   {{ config('brand.name', 'Zelta') }} API   |
                    +--------+---------+
                             |
              +--------------+--------------+
              |                             |
    +---------v----------+       +----------v---------+
    | CrossChain Domain  |       |    DeFi Domain     |
    +----+------+--------+       +---+------+---------+
         |      |      |             |      |      |
    +----v+ +---v--+ +-v----+   +---v--+ +-v---+ +-v---+
    |Worm | |Layer | |Axe   |   |Uni   | |Aave | |Curve|
    |hole | |Zero  | |lar   |   |swap  | |V3   | |     |
    +-----+ +------+ +------+   +------+ +-----+ +-----+
         \      |      /             \      |      /
          \     |     /               \     |     /
    +------v----v----v----+     +------v----v----v----+
    |   Bridge Routing    |     |   Swap Aggregation  |
    |  (Fee Comparison)   |     |  (Best Execution)   |
    +---------------------+     +---------------------+</code></pre>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Try Cross-Chain Operations">
        The sandbox runs these operations with demo adapters and test data. One API integration covers bridging and decentralised finance.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Start Building
            </a>
            <a href="{{ route('developers') }}" class="btn-outline-dark btn-lg">
                Read the Docs
            </a>
        </x-slot:actions>
    </x-site.cta>

@endsection

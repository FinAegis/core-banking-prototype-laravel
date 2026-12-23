@extends('layouts.public')

@section('title', 'Developer Docs — REST, GraphQL & CLI Reference | ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Developer Docs — REST, GraphQL & CLI Reference | ' . config('brand.name', 'Zelta'),
        'description' => 'The developer docs for ' . config('brand.name', 'Zelta') . ' cover more than 1,000 API routes, GraphQL, the Model Context Protocol server, SDKs, a command-line tool and WebSockets across ' . config('brand.domain_count') . ' modules.',
        'keywords' => config('brand.name', 'Zelta') . ', developer, API, documentation, SDK, CLI, REST API, GraphQL, WebSocket, Laravel, banking API, open source, integration',
    ])
@endsection

@push('styles')
<link href="https://fonts.bunny.net/css?family=fira-code:400,500&display=swap" rel="stylesheet" />
<style>
    .hljs {
        background: transparent !important;
        padding: 0 !important;
    }
    .code-block {
        font-family: 'Fira Code', monospace;
        font-size: 0.875rem;
        line-height: 1.5;
        overflow-x: auto;
        white-space: pre;
    }
    .code-container {
        position: relative;
        background: #0f172a;
        border-radius: 0.75rem;
        overflow: hidden;
    }
    .code-header {
        background: #020617;
        padding: 0.5rem 1rem;
        font-size: 0.75rem;
        font-family: 'Figtree', sans-serif;
        color: #94a3b8;
        display: flex;
        justify-content: space-between;
        align-items: center;
    }
    .copy-button {
        background: #334155;
        padding: 0.375rem 0.75rem;
        border-radius: 0.375rem;
        color: #e2e8f0;
        font-size: 0.75rem;
        transition: background-color 0.15s ease, color 0.15s ease;
        display: inline-flex;
        align-items: center;
        gap: 0.375rem;
    }
    .copy-button:hover {
        background: #475569;
        color: white;
    }
    .copy-button.copied {
        background: #10b981;
        color: white;
    }
    .terminal-dot {
        width: 0.75rem;
        height: 0.75rem;
        border-radius: 50%;
        display: inline-block;
    }
</style>

<script>
    function copyCode(button, codeId) {
        const codeElement = document.getElementById(codeId);
        const code = codeElement.textContent;
        navigator.clipboard.writeText(code);

        // Update button
        button.classList.add('copied');
        const originalContent = button.innerHTML;
        button.innerHTML = '<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg><span>Copied!</span>';

        // Reset after 2 seconds
        setTimeout(() => {
            button.classList.remove('copied');
            button.innerHTML = originalContent;
        }, 2000);
    }
</script>
@endpush

@section('content')

    <x-site.hero :title="config('brand.name', 'Zelta') . ' developer documentation'">
        <x-slot:before>
            <p class="text-sm text-slate-400">Documentation for v7.20.16, with {{ config('brand.domain_count') }} domain modules and more than 1,000 API routes</p>
        </x-slot:before>
        <p>
            The documentation covers the REST and GraphQL APIs, WebSockets and the command-line tool.
        </p>
        <x-slot:actions>
            <a href="#quickstart" class="btn-primary btn-lg">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                </svg>
                Quick Start
            </a>
            <a href="{{ route('developers.show', 'api-docs') }}" class="btn-outline btn-lg">
                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path>
                </svg>
                API Reference
            </a>
        </x-slot:actions>
    </x-site.hero>

    <!-- Status Alert -->
    <section class="py-4 bg-emerald-50">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="flex flex-wrap items-center text-sm text-emerald-900">
                <svg class="w-5 h-5 mr-2 text-emerald-700 flex-shrink-0" aria-hidden="true" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                </svg>
                <span class="font-medium">Version 7.20.16 is out.</span>
                <span class="ml-2">The account history and the compliance reports show every movement of money. Assets with financial records can no longer be deleted.</span>
            </div>
        </div>
    </section>

    <!-- Quick Start Section -->
    <section id="quickstart" class="site-section-dense bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="site-section-head">
                <h2 class="site-h2 mb-4">Quick Start Guide</h2>
                <p class="site-lead max-w-3xl">
                    You can run {{ config('brand.name', 'Zelta') }} on your own computer in three steps.
                </p>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8">
                <!-- Step 1 -->
                <div class="flex flex-col">
                    <div class="mb-6">
                        <span class="step-num">1</span>
                        <h3 class="font-display text-xl font-semibold text-slate-900 mt-4 mb-2">Clone Repository</h3>
                        <p class="text-slate-500">Get the source code from GitHub.</p>
                    </div>
                    <div class="code-container flex-1">
                        <div class="code-header">
                            <div class="flex items-center gap-2">
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span>Terminal</span>
                            </div>
                            <button class="copy-button" onclick="copyCode(this, 'code-step1')">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                                </svg>
                                <span>Copy</span>
                            </button>
                        </div>
                        <div class="p-4 font-mono text-sm">
                            <div id="code-step1">
                                <div><span class="text-slate-400">$</span> <span class="text-green-400">git</span> <span class="text-blue-400">clone</span> <span class="text-yellow-400">{{ config('brand.github_url') }}.git</span></div>
                                <div><span class="text-slate-400">$</span> <span class="text-green-400">cd</span> <span class="text-yellow-400">core-banking-prototype-laravel</span></div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Step 2 -->
                <div class="flex flex-col">
                    <div class="mb-6">
                        <span class="step-num">2</span>
                        <h3 class="font-display text-xl font-semibold text-slate-900 mt-4 mb-2">Install & Configure</h3>
                        <p class="text-slate-500">Set up your development environment.</p>
                    </div>
                    <div class="code-container flex-1">
                        <div class="code-header">
                            <div class="flex items-center gap-2">
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span>Terminal</span>
                            </div>
                            <button class="copy-button" onclick="copyCode(this, 'code-step2')">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                                </svg>
                                <span>Copy</span>
                            </button>
                        </div>
                        <div class="p-4 font-mono text-sm">
                            <div id="code-step2">
                                <div><span class="text-slate-400">$</span> <span class="text-green-400">composer</span> <span class="text-blue-400">install</span></div>
                                <div><span class="text-slate-400">$</span> <span class="text-green-400">cp</span> <span class="text-yellow-400">.env.example</span> <span class="text-yellow-400">.env</span></div>
                                <div><span class="text-slate-400">$</span> <span class="text-green-400">php</span> <span class="text-blue-400">artisan</span> <span class="text-purple-400">key:generate</span></div>
                                <div><span class="text-slate-400">$</span> <span class="text-green-400">php</span> <span class="text-blue-400">artisan</span> <span class="text-purple-400">migrate</span></div>
                            </div>
                        </div>
                    </div>
                </div>
                
                <!-- Step 3 -->
                <div class="flex flex-col">
                    <div class="mb-6">
                        <span class="step-num">3</span>
                        <h3 class="font-display text-xl font-semibold text-slate-900 mt-4 mb-2">Start Building</h3>
                        <p class="text-slate-500">Check that the API is running, then make your first request.</p>
                    </div>
                    <div class="code-container flex-1">
                        <div class="code-header">
                            <div class="flex items-center gap-2">
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span>cURL</span>
                            </div>
                            <button class="copy-button" onclick="copyCode(this, 'code-step3')">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                                </svg>
                                <span>Copy</span>
                            </button>
                        </div>
                        <div class="p-4 font-mono text-sm">
                            <div id="code-step3">
                                <div><span class="text-slate-400"># Verify the API is running (no auth needed)</span></div>
                                <div><span class="text-slate-400">$</span> <span class="text-green-400">curl</span> <span class="text-yellow-400">http://localhost:8000/api/health</span></div>
                                <div><span class="text-slate-400"># {"status":"healthy","checks":{"database":true,"cache":true,"app":true},...}</span></div>
                                <div class="mt-2"><span class="text-slate-400"># Make an authenticated request</span></div>
                                <div><span class="text-slate-400">$</span> <span class="text-green-400">curl</span> <span class="text-blue-400">-H</span> <span class="text-yellow-400">"Authorization: Bearer YOUR_API_KEY"</span> <span class="text-slate-400">\</span></div>
                                <div>  <span class="text-yellow-400">http://localhost:8000/api/v2/accounts</span></div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- API Overview -->
    <section class="site-section-dense bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="site-section-head">
                <h2 class="site-h2 mb-4">API Overview</h2>
                <p class="site-lead max-w-3xl">
                    The REST API follows common conventions and is described in an OpenAPI reference.
                </p>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
                <!-- Authentication -->
                <div class="card-elevated overflow-hidden">
                    <div class="p-8">
                        <div class="flex items-center mb-4">
                            <div class="icon-box mr-4">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path>
                                </svg>
                            </div>
                            <h3 class="font-display text-xl font-semibold text-slate-900">Authentication</h3>
                        </div>
                        <p class="text-slate-500 mb-6">
                            The API uses bearer tokens for authentication. You can create an API key in the dashboard after you register.
                        </p>
                        <div class="code-container">
                            <div class="code-header">
                                <div class="flex items-center gap-2">
                                    <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                    <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                    <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                    <span>JavaScript</span>
                                </div>
                                <button class="copy-button" onclick="copyCode(this, 'code-auth')">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                                    </svg>
                                    <span>Copy</span>
                                </button>
                            </div>
                            <div class="p-4 font-mono text-sm">
                                <div id="code-auth">
                                    <div><span class="text-blue-400">const</span> <span class="text-white">headers</span> <span class="text-slate-400">=</span> <span class="text-slate-400">{</span></div>
                                    <div class="pl-4"><span class="text-green-400">'Authorization'</span><span class="text-slate-400">:</span> <span class="text-yellow-400">'Bearer YOUR_API_KEY'</span><span class="text-slate-400">,</span></div>
                                    <div class="pl-4"><span class="text-green-400">'Content-Type'</span><span class="text-slate-400">:</span> <span class="text-yellow-400">'application/json'</span><span class="text-slate-400">,</span></div>
                                    <div class="pl-4"><span class="text-green-400">'Accept'</span><span class="text-slate-400">:</span> <span class="text-yellow-400">'application/json'</span></div>
                                    <div><span class="text-slate-400">};</span></div>
                                    <div class="mt-4"></div>
                                    <div><span class="text-slate-400">// Example API call</span></div>
                                    <div><span class="text-purple-400">fetch</span><span class="text-slate-400">(</span><span class="text-yellow-400">'{{ config('app.url') }}/api/v2/accounts'</span><span class="text-slate-400">,</span> <span class="text-slate-400">{</span></div>
                                    <div class="pl-4"><span class="text-green-400">method</span><span class="text-slate-400">:</span> <span class="text-yellow-400">'GET'</span><span class="text-slate-400">,</span></div>
                                    <div class="pl-4"><span class="text-green-400">headers</span><span class="text-slate-400">:</span> <span class="text-white">headers</span></div>
                                    <div><span class="text-slate-400">})</span></div>
                                    <div><span class="text-slate-400">.</span><span class="text-purple-400">then</span><span class="text-slate-400">(</span><span class="text-white">response</span> <span class="text-blue-400">=></span> <span class="text-white">response</span><span class="text-slate-400">.</span><span class="text-purple-400">json</span><span class="text-slate-400">())</span></div>
                                    <div><span class="text-slate-400">.</span><span class="text-purple-400">then</span><span class="text-slate-400">(</span><span class="text-white">data</span> <span class="text-blue-400">=></span> <span class="text-white">console</span><span class="text-slate-400">.</span><span class="text-purple-400">log</span><span class="text-slate-400">(</span><span class="text-white">data</span><span class="text-slate-400">));</span></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Rate Limiting -->
                <div class="card-elevated overflow-hidden">
                    <div class="p-8">
                        <div class="flex items-center mb-4">
                            <div class="icon-box mr-4">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                            <h3 class="font-display text-xl font-semibold text-slate-900">Rate Limiting</h3>
                        </div>
                        <p class="text-slate-500 mb-6">
                            Each type of request has its own limit per minute. The limits keep the platform fair and stable.
                        </p>
                        <div class="bg-slate-50 rounded-lg p-6 space-y-4">
                            <div class="flex items-center justify-between">
                                <span class="text-slate-600 font-medium">Queries</span>
                                <span class="text-2xl font-bold text-slate-900">100/min</span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-slate-600 font-medium">Transactions</span>
                                <span class="text-2xl font-bold text-slate-900">30/min</span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-slate-600 font-medium">Sign-in attempts</span>
                                <span class="text-2xl font-bold text-slate-900">3/min</span>
                            </div>
                        </div>
                        <p class="text-sm text-slate-500 mt-4">
                            Responses carry rate limit headers, so you can see how many requests remain. Operators can change each limit in the configuration.
                        </p>
                    </div>
                </div>
            </div>

            <!-- Additional API Features -->
            <div class="grid grid-cols-1 lg:grid-cols-3 gap-8 mt-8">
                <!-- Versioning -->
                <div class="card-feature p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M7 21a4 4 0 01-4-4V5a2 2 0 012-2h4a2 2 0 012 2v12a4 4 0 01-4 4zm0 0h12a2 2 0 002-2v-4a2 2 0 00-2-2h-2.343M11 7.343l1.657-1.657a2 2 0 012.828 0l2.829 2.829a2 2 0 010 2.828l-8.486 8.485M7 17h.01"></path>
                        </svg>
                    </div>
                    <h4 class="text-lg font-semibold text-slate-900 mb-2">API Versioning</h4>
                    <p class="text-slate-500 text-sm">
                        Most endpoints carry a version in the path, such as v1 or v2. A new version can change an endpoint without breaking older clients.
                    </p>
                </div>

                <!-- Webhooks -->
                <div class="card-feature p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                        </svg>
                    </div>
                    <h4 class="text-lg font-semibold text-slate-900 mb-2">Webhooks</h4>
                    <p class="text-slate-500 text-sm">
                        Webhooks notify your systems about transactions, account changes and system events as they happen.
                    </p>
                </div>

                <!-- SDKs -->
                <div class="card-feature p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path>
                        </svg>
                    </div>
                    <h4 class="text-lg font-semibold text-slate-900 mb-2">Official Client Libraries</h4>
                    <p class="text-slate-500 text-sm mb-3">
                        Official client libraries exist for JavaScript, Python and PHP.
                    </p>
                    <div class="flex flex-wrap gap-2">
                        <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-slate-100 text-slate-700">JavaScript</span>
                        <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-slate-100 text-slate-700">Python</span>
                        <span class="inline-flex items-center px-2.5 py-1 rounded-full text-xs font-medium bg-slate-100 text-slate-700">PHP</span>
                    </div>
                </div>
            </div>

            <!-- Platform API Area Cards -->
            <div class="mt-16">
                <h3 class="font-display text-2xl font-bold text-slate-900 mb-2">Platform API Areas</h3>
                <p class="text-slate-500 max-w-3xl mb-8">These cards show the main API areas of the {{ config('brand.domain_count') }} domain modules. Integration adapters for third-party APIs; no partnership or endorsement implied.</p>
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-6">

                    <!-- CrossChain -->
                    <a href="{{ route('developers.show', 'api-docs') }}#crosschain" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13.828 10.172a4 4 0 00-5.656 0l-4 4a4 4 0 105.656 5.656l1.102-1.101m-.758-4.899a4 4 0 005.656 0l4-4a4 4 0 00-5.656-5.656l-1.1 1.1"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">Cross-Chain</h4>
                                <span class="text-xs text-slate-500">6 routes</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">Bridge adapters for Wormhole, LayerZero and Axelar compare fees and run cross-chain swaps. The API also tracks portfolios across chains.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- DeFi -->
                    <a href="{{ route('developers.show', 'api-docs') }}#defi" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">Decentralised Finance</h4>
                                <span class="text-xs text-slate-500">8 routes</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">Swaps run through Uniswap and Curve, lending through Aave and staking through Lido. The API also covers flash loans and portfolio management.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- Regulatory Reporting -->
                    <a href="{{ route('developers.show', 'api-docs') }}#regtech" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">Regulatory Reporting</h4>
                                <span class="text-xs text-slate-500">11 routes</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">These endpoints build reports in the formats of the Markets in Financial Instruments Directive, the Markets in Crypto-Assets Regulation and the Travel Rule. Each jurisdiction has its own adapter.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- MobilePayment -->
                    <a href="{{ route('developers.show', 'api-docs') }}#mobile-payment" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 18h.01M8 21h8a2 2 0 002-2V5a2 2 0 00-2-2H8a2 2 0 00-2 2v14a2 2 0 002 2z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">Mobile Payment</h4>
                                <span class="text-xs text-slate-500">More than 25 routes</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">The mobile endpoints handle payment intents, receipts, the activity feed, receive addresses and peer-to-peer transfers. People sign in with passkeys or biometrics.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- Partner API -->
                    <a href="{{ route('developers.show', 'api-docs') }}#partner-baas" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">Partner API</h4>
                                <span class="text-xs text-slate-500">28 routes</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">Banking-as-a-service partners can generate client libraries, set their own branding and embed widgets. They can also see their usage and bills.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- AI -->
                    <a href="{{ route('developers.show', 'api-docs') }}#ai" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">AI Query</h4>
                                <span class="text-xs text-slate-500">2 routes</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">You can ask about transactions in plain language. The query endpoint answers with financial insights.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- GraphQL API -->
                    <a href="{{ route('developers.show', 'api-docs') }}#graphql" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 3v3m0 12v3m9-9h-3M6 12H3m15.364-6.364l-2.121 2.121M8.757 15.243l-2.121 2.121m12.728 0l-2.121-2.121M8.757 8.757L6.636 6.636"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">GraphQL API</h4>
                                <span class="text-xs text-slate-500">43 domains</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">The schema-first GraphQL API is built with Lighthouse PHP. It has queries, mutations and subscriptions across 43 domains, and it batches database queries.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- Event Streaming -->
                    <a href="{{ route('developers.show', 'api-docs') }}#event-streaming" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.348 14.651a3.75 3.75 0 010-5.303m5.304 0a3.75 3.75 0 010 5.303m-7.425 2.122a6.75 6.75 0 010-9.546m9.546 0a6.75 6.75 0 010 9.546M5.106 18.894c-3.808-3.808-3.808-9.98 0-13.789m13.788 0c3.808 3.808 3.808 9.981 0 13.79M12 12h.008v.007H12V12zm.375 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">Event Streaming</h4>
                                <span class="text-xs text-slate-500">5 endpoints</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">Domain events are published to Redis Streams and read by consumer groups. A live dashboard shows projector lag and throughput.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- SMS -->
                    <a href="{{ route('developers.show', 'api-docs') }}#sms" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">SMS</h4>
                                <span class="text-xs text-slate-500">4 endpoints &middot; paid per message</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">You can send SMS messages through VertexSMS and pay for each one with USDC, Stripe or Lightning. The API tracks delivery and shows the rate for each country. A Model Context Protocol tool can send messages too.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- x402 Protocol -->
                    <a href="{{ route('developers.show', 'api-docs') }}#x402" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">x402 Protocol</h4>
                                <span class="text-xs text-slate-500">15+ endpoints</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">An API can ask for a small USDC payment before it answers, so you can charge for your own APIs. REST and GraphQL endpoints manage it, and AI agents can pay on their own.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- ISO 20022 -->
                    <a href="{{ route('developers.show', 'api-docs') }}#iso20022" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">ISO 20022</h4>
                                <span class="text-xs text-slate-500">8 message types</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">The API reads, builds and validates eight ISO 20022 message types from the pacs, pain and camt families. It works at the message layer and does not connect to a live scheme.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- Open Banking -->
                    <a href="{{ route('developers.show', 'api-docs') }}#open-banking" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">Open Banking</h4>
                                <span class="text-xs text-slate-500">Consents, account access and payments</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">The API manages consents, account access and payment initiation under the European Union's second Payment Services Directive. It includes adapters for the Berlin Group standard and the United Kingdom Open Banking standard, and it runs in demo mode.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- SEPA -->
                    <a href="{{ route('developers.show', 'api-docs') }}#sepa" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24" aria-hidden="true">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14.121 15.536c-1.171 1.952-3.07 1.952-4.242 0-1.172-1.953-1.172-5.119 0-7.072 1.171-1.952 3.07-1.952 4.242 0M8 10.5h4m-4 3h4m9-1.5a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">SEPA Payments</h4>
                                <span class="text-xs text-slate-500">Euro payments through a CENTROlink simulator</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">The SEPA API reads the customer's SEPA account, lists and sends payments, and checks a payee's name before a payment. Sending a payment needs an Idempotency-Key header. It works against a built-in simulator of the Bank of Lithuania payment system and moves no real money.</p>
                        <ul class="text-xs text-slate-500 font-mono space-y-1 mb-3">
                            <li>GET /api/v1/sepa/account</li>
                            <li>GET /api/v1/sepa/payments</li>
                            <li>POST /api/v1/sepa/payments</li>
                            <li>POST /api/v1/sepa/payee-checks</li>
                        </ul>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- Payment Rails -->
                    <a href="{{ route('developers.show', 'api-docs') }}#payment-rails" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">Payment Rails</h4>
                                <span class="text-xs text-slate-500">Five payment rails in the United States and Europe</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">These modules build Automated Clearing House files, FedNow messages and SEPA messages. They track Fedwire and Real-Time Payments transfer requests. A SEPA connector sends and receives euro payments through a simulator. Routing logic picks a rail for each payment. They do not settle real payments.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- Interledger -->
                    <a href="{{ route('developers.show', 'api-docs') }}#interledger" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">Interledger</h4>
                                <span class="text-xs text-slate-500">A connector, Open Payments and quotes</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">The Interledger connector moves value between networks and quotes across currencies. It supports Open Payments with its own authorisation protocol.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- Ledger -->
                    <a href="{{ route('developers.show', 'api-docs') }}#ledger" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">Ledger</h4>
                                <span class="text-xs text-slate-500">Double-entry accounting</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">The ledger keeps double-entry books with a chart of accounts and journal entries. It posts to the general ledger and produces a trial balance. An optional driver stores entries in TigerBeetle, a database built for financial transfers.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- Microfinance -->
                    <a href="{{ route('developers.show', 'api-docs') }}#microfinance" class="card-feature group block p-6 h-full">
                        <div class="flex items-center mb-3">
                            <div class="icon-box mr-3">
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0zm6 3a2 2 0 11-4 0 2 2 0 014 0zM7 10a2 2 0 11-4 0 2 2 0 014 0z"></path>
                                </svg>
                            </div>
                            <div>
                                <h4 class="text-lg font-semibold text-slate-900">Microfinance</h4>
                                <span class="text-xs text-slate-500">Group loans, provisions and teller work</span>
                            </div>
                        </div>
                        <p class="text-slate-500 text-sm mb-3">The API supports group loans, loan-loss provisions by days overdue, share accounts, teller work and savings accounts.</p>
                        <span class="text-blue-700 text-sm font-medium group-hover:text-blue-800">View endpoints &rarr;</span>
                    </a>

                    <!-- Cards -->
                    <div class="block">
                        <div class="card-feature p-6 h-full">
                            <div class="flex items-center mb-3">
                                <div class="icon-box mr-3">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"></path>
                                    </svg>
                                </div>
                                <div>
                                    <h4 class="text-lg font-semibold text-slate-900">Virtual Cards</h4>
                                    <span class="text-xs text-slate-500">Closed pilot only</span>
                                </div>
                            </div>
                            <p class="text-slate-500 text-sm">The card API issues virtual cards through a provider adapter. It runs only in a closed pilot in the Zelta app. It is switched off in this sandbox.</p>
                        </div>
                    </div>

                    <!-- Ramp -->
                    <div class="block">
                        <div class="card-feature p-6 h-full">
                            <div class="flex items-center mb-3">
                                <div class="icon-box mr-3">
                                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 6l9-4 9 4M4 10h16M6 10v8m4-8v8m4-8v8m4-8v8M3 21h18"></path>
                                    </svg>
                                </div>
                                <div>
                                    <h4 class="text-lg font-semibold text-slate-900">Bank Transfer Ramp</h4>
                                    <span class="text-xs text-slate-500">Deposits only</span>
                                </div>
                            </div>
                            <p class="text-slate-500 text-sm">The ramp API turns a bank transfer into USDC on Polygon through the Bridge.xyz adapter. Only the onramp direction exists today.</p>
                        </div>
                    </div>

                    <div class="col-span-full mt-2">
                        <p class="text-slate-500 text-sm">
                            Explore payment features: <a href="{{ route('features.show', 'payment-rails') }}#sepa" class="text-blue-700 hover:underline font-medium">SEPA Payments</a> &middot;
                            <a href="/features/x402-protocol" class="text-blue-700 hover:underline font-medium">x402 Protocol</a> &middot;
                            <a href="/features/machine-payments" class="text-blue-700 hover:underline font-medium">Machine Payments</a> &middot;
                            <a href="/features/zelta-cli" class="text-blue-700 hover:underline font-medium">Zelta CLI</a> &middot;
                            <a href="{{ route('developers.show', 'api-docs') }}#sms" class="text-blue-700 hover:underline font-medium">SMS API</a>
                        </p>
                    </div>

                </div>
            </div>
        </div>
    </section>

    <!-- Resources -->
    <section class="site-section-dense bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="site-section-head">
                <h2 class="site-h2 mb-4">Developer Resources</h2>
                <p class="site-lead max-w-3xl">
                    These resources help you build on the platform.
                </p>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-8">
                <a href="{{ route('developers.show', 'mcp-tools') }}" class="card-feature group block !p-8 h-full">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold text-slate-900 mb-2">Model Context Protocol Tools</h3>
                    <p class="text-slate-500 mb-4">The catalog has {{ count((array) config('mcp.tools')) }} tools and 4 resources behind an OAuth 2.1 sign-in. On the public server at mcp.zelta.app, the tools that move money inside the platform are switched off.</p>
                    <span class="text-blue-700 font-medium group-hover:text-blue-800">Explore the tools →</span>
                </a>

                <a href="{{ route('developers.show', 'api-docs') }}" class="card-feature group block !p-8 h-full">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 6.253v13m0-13C10.832 5.477 9.246 5 7.5 5S4.168 5.477 3 6.253v13C4.168 18.477 5.754 18 7.5 18s3.332.477 4.5 1.253m0-13C13.168 5.477 14.754 5 16.5 5c1.747 0 3.332.477 4.5 1.253v13C19.832 18.477 18.247 18 16.5 18c-1.746 0-3.332.477-4.5 1.253"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold text-slate-900 mb-2">API Documentation</h3>
                    <p class="text-slate-500 mb-4">The reference describes the API endpoints.</p>
                    <span class="text-blue-700 font-medium group-hover:text-blue-800">Explore API →</span>
                </a>

                <a href="{{ route('developers.show', 'sdks') }}" class="card-feature group block !p-8 h-full">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold text-slate-900 mb-2">Client Libraries</h3>
                    <p class="text-slate-500 mb-4">Official client libraries exist for JavaScript, Python and PHP.</p>
                    <span class="text-blue-700 font-medium group-hover:text-blue-800">View SDKs →</span>
                </a>

                <a href="{{ route('developers.show', 'examples') }}" class="card-feature group block !p-8 h-full">
                    <div class="icon-box mb-6">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"></path>
                        </svg>
                    </div>
                    <h3 class="font-display text-xl font-semibold text-slate-900 mb-2">Code Examples</h3>
                    <p class="text-slate-500 mb-4">Worked examples show common integrations.</p>
                    <span class="text-blue-700 font-medium group-hover:text-blue-800">See Examples →</span>
                </a>
            </div>
        </div>
    </section>

    <!-- Stats -->
    <section class="site-section-dense bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <p class="max-w-4xl font-display text-xl md:text-2xl font-semibold text-slate-900 leading-relaxed">
                The platform has {{ config('brand.domain_count') }} domain modules and more than 1,000 API routes. The GraphQL API covers 43 of those domains. It is open source under the Apache 2.0 licence and has official libraries for JavaScript, Python and PHP.
            </p>
        </div>
    </section>

    <!-- Partner API Key Authentication -->
    <section id="partner-auth" class="site-section-dense bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="site-section-head">
                <h2 class="site-h2 mb-4">Partner API Authentication</h2>
                <p class="site-lead max-w-3xl">
                    Banking-as-a-service partners use their own client credentials. These credentials work only on the partner API.
                </p>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
                <!-- Partner Key Overview -->
                <div class="card-elevated overflow-hidden">
                    <div class="p-8">
                        <div class="flex items-center mb-4">
                            <div class="icon-box mr-4">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"></path>
                                </svg>
                            </div>
                            <h3 class="font-display text-xl font-semibold text-slate-900">Partner Credentials</h3>
                        </div>
                        <p class="text-slate-500 mb-6">
                            Each partner gets a client ID and a client secret during onboarding. They give access to the partner endpoints for client library generation, branding, widgets, usage and billing.
                        </p>
                        <div class="bg-slate-50 rounded-lg p-6 space-y-3">
                            <div class="flex items-center justify-between">
                                <span class="text-slate-600 font-medium">Base Path</span>
                                <code class="text-sm bg-slate-200 px-2 py-1 rounded">/api/partner/v1</code>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-slate-600 font-medium">Areas</span>
                                <span class="text-sm text-slate-500">Client libraries, branding, widgets, usage and billing</span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-slate-600 font-medium">Rate Limit</span>
                                <span class="text-sm text-slate-500">60 to 1,000 requests per minute by tier</span>
                            </div>
                            <div class="flex items-center justify-between">
                                <span class="text-slate-600 font-medium">Address Allowlist</span>
                                <span class="text-sm text-slate-500">Applied when set</span>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- Partner Auth Code Example -->
                <div class="card-elevated overflow-hidden">
                    <div class="p-8">
                        <div class="flex items-center mb-4">
                            <div class="icon-box mr-4">
                                <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"></path>
                                </svg>
                            </div>
                            <h3 class="font-display text-xl font-semibold text-slate-900">Partner Request Example</h3>
                        </div>
                        <p class="text-slate-500 mb-6">
                            Send the client ID in the <code class="bg-slate-100 px-1 rounded">X-Partner-Client-Id</code> header and the secret in the <code class="bg-slate-100 px-1 rounded">X-Partner-Client-Secret</code> header.
                        </p>
                        <div class="code-container">
                            <div class="code-header">
                                <div class="flex items-center gap-2">
                                    <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                    <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                    <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                    <span>cURL</span>
                                </div>
                                <button class="copy-button" onclick="copyCode(this, 'code-partner-auth')">
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                                    </svg>
                                    <span>Copy</span>
                                </button>
                            </div>
                            <div class="p-4 font-mono text-sm">
                                <div id="code-partner-auth">
                                    <div><span class="text-slate-400">$</span> <span class="text-green-400">curl</span> <span class="text-yellow-400">"{{ config('app.url') }}/api/partner/v1/profile"</span> <span class="text-slate-400">\</span></div>
                                    <div>  <span class="text-blue-400">-H</span> <span class="text-yellow-400">"X-Partner-Client-Id: YOUR_CLIENT_ID"</span> <span class="text-slate-400">\</span></div>
                                    <div>  <span class="text-blue-400">-H</span> <span class="text-yellow-400">"X-Partner-Client-Secret: YOUR_CLIENT_SECRET"</span> <span class="text-slate-400">\</span></div>
                                    <div>  <span class="text-blue-400">-H</span> <span class="text-yellow-400">"Accept: application/json"</span></div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Get an API Key">
        Create a sandbox account to get an API key. The source code and the issue tracker are on GitHub.
        <x-slot:actions>
            <a href="{{ route('register') }}" class="btn-primary btn-lg">
                Get API Key
            </a>
            <a href="{{ config('brand.github_url') }}" target="_blank" class="btn-outline-dark btn-lg">
                View on GitHub
            </a>
        </x-slot:actions>
    </x-site.cta>

    <!-- Code Examples Section -->
    <section class="site-section-dense bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="site-section-head">
                <h2 class="site-h2 mb-4">Code Examples</h2>
                <p class="site-lead max-w-3xl">
                    These examples show common requests.
                </p>
            </div>

            <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
                <!-- Create Account Example -->
                <div class="card-elevated overflow-hidden">
                    <div class="p-6 border-b border-slate-200">
                        <h3 class="font-display text-lg font-semibold text-slate-900">Create a New Account</h3>
                        <p class="text-slate-500 text-sm mt-1">Open a new account with an initial balance.</p>
                    </div>
                    <div class="code-container">
                        <div class="code-header">
                            <div class="flex items-center gap-2">
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span>JavaScript</span>
                            </div>
                            <button class="copy-button" onclick="copyCode(this, 'code-create-account')">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                                </svg>
                                <span>Copy</span>
                            </button>
                        </div>
                        <pre class="p-4 code-block"><code id="code-create-account"><span class="text-purple-400">const</span> <span class="text-blue-400">createAccount</span> = <span class="text-purple-400">async</span> () <span class="text-blue-400">=></span> {
    <span class="text-purple-400">const</span> <span class="text-white">response</span> = <span class="text-purple-400">await</span> <span class="text-green-400">fetch</span>(<span class="text-amber-400">'{{ config('app.url') }}/api/v2/accounts'</span>, {
        <span class="text-cyan-400">method</span>: <span class="text-amber-400">'POST'</span>,
        <span class="text-cyan-400">headers</span>: {
            <span class="text-amber-400">'Authorization'</span>: <span class="text-amber-400">'Bearer YOUR_API_KEY'</span>,
            <span class="text-amber-400">'Content-Type'</span>: <span class="text-amber-400">'application/json'</span>
        },
        <span class="text-cyan-400">body</span>: <span class="text-white">JSON</span>.<span class="text-green-400">stringify</span>({
            <span class="text-cyan-400">customer_id</span>: <span class="text-amber-400">'cust_123456'</span>,
            <span class="text-cyan-400">currency</span>: <span class="text-amber-400">'USD'</span>,
            <span class="text-cyan-400">initial_balance</span>: <span class="text-pink-400">1000.00</span>,
            <span class="text-cyan-400">account_type</span>: <span class="text-amber-400">'checking'</span>
        })
    });
    
    <span class="text-purple-400">const</span> <span class="text-white">account</span> = <span class="text-purple-400">await</span> <span class="text-white">response</span>.<span class="text-green-400">json</span>();
    <span class="text-white">console</span>.<span class="text-green-400">log</span>(<span class="text-amber-400">'Account created:'</span>, <span class="text-white">account</span>);
};</code></pre>
                    </div>
                </div>

                <!-- Transfer Funds Example -->
                <div class="card-elevated overflow-hidden">
                    <div class="p-6 border-b border-slate-200">
                        <h3 class="font-display text-lg font-semibold text-slate-900">Transfer Funds</h3>
                        <p class="text-slate-500 text-sm mt-1">Move money between two accounts.</p>
                    </div>
                    <div class="code-container">
                        <div class="code-header">
                            <div class="flex items-center gap-2">
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span>Python</span>
                            </div>
                            <button class="copy-button" onclick="copyCode(this, 'code-transfer')">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                                </svg>
                                <span>Copy</span>
                            </button>
                        </div>
                        <pre class="p-4 code-block"><code id="code-transfer"><span class="text-purple-400">import</span> <span class="text-amber-400">requests</span>

<span class="text-purple-400">def</span> <span class="text-blue-400">transfer_funds</span>(<span class="text-white">from_account</span>, <span class="text-white">to_account</span>, <span class="text-white">amount</span>):
    <span class="text-white">url</span> = <span class="text-amber-400">"{{ config('app.url') }}/api/v2/transfers"</span>
    <span class="text-white">headers</span> = {
        <span class="text-amber-400">"Authorization"</span>: <span class="text-amber-400">"Bearer YOUR_API_KEY"</span>,
        <span class="text-amber-400">"Content-Type"</span>: <span class="text-amber-400">"application/json"</span>
    }
    
    <span class="text-white">payload</span> = {
        <span class="text-amber-400">"from_account_id"</span>: <span class="text-white">from_account</span>,
        <span class="text-amber-400">"to_account_id"</span>: <span class="text-white">to_account</span>,
        <span class="text-amber-400">"amount"</span>: <span class="text-white">amount</span>,
        <span class="text-amber-400">"currency"</span>: <span class="text-amber-400">"USD"</span>,
        <span class="text-amber-400">"description"</span>: <span class="text-amber-400">"Payment transfer"</span>
    }
    
    <span class="text-white">response</span> = <span class="text-white">requests</span>.<span class="text-green-400">post</span>(<span class="text-white">url</span>, <span class="text-cyan-400">json</span>=<span class="text-white">payload</span>, <span class="text-cyan-400">headers</span>=<span class="text-white">headers</span>)
    <span class="text-purple-400">return</span> <span class="text-white">response</span>.<span class="text-green-400">json</span>()

<span class="text-slate-400"># Execute transfer</span>
<span class="text-white">result</span> = <span class="text-green-400">transfer_funds</span>(<span class="text-amber-400">"acc_123"</span>, <span class="text-amber-400">"acc_456"</span>, <span class="text-pink-400">250.00</span>)
<span class="text-green-400">print</span>(<span class="text-amber-400">f"Transfer ID: </span>{<span class="text-white">result</span>[<span class="text-amber-400">'transfer_id'</span>]}<span class="text-amber-400">"</span>)</code></pre>
                    </div>
                </div>

                <!-- GCU Exchange Example -->
                <div class="card-elevated overflow-hidden">
                    <div class="p-6 border-b border-slate-200">
                        <h3 class="font-display text-lg font-semibold text-slate-900">Read the Global Currency Unit Demo Basket</h3>
                        <p class="text-slate-500 text-sm mt-1">This request reads the simulated basket of the Global Currency Unit demo. The unit has no monetary value and is not issued or sold.</p>
                    </div>
                    <div class="code-container">
                        <div class="code-header">
                            <div class="flex items-center gap-2">
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span>PHP</span>
                            </div>
                            <button class="copy-button" onclick="copyCode(this, 'code-gcu-exchange')">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                                </svg>
                                <span>Copy</span>
                            </button>
                        </div>
                        <pre class="p-4 code-block"><code id="code-gcu-exchange"><span class="text-purple-400">&lt;?php</span>
<span class="text-blue-400">$endpoint</span> = <span class="text-amber-400">'{{ config('app.url') }}/api/v2/gcu/composition'</span>;

<span class="text-blue-400">$ch</span> = <span class="text-green-400">curl_init</span>(<span class="text-blue-400">$endpoint</span>);
<span class="text-green-400">curl_setopt</span>(<span class="text-blue-400">$ch</span>, <span class="text-cyan-400">CURLOPT_RETURNTRANSFER</span>, <span class="text-purple-400">true</span>);
<span class="text-green-400">curl_setopt</span>(<span class="text-blue-400">$ch</span>, <span class="text-cyan-400">CURLOPT_HTTPHEADER</span>, [<span class="text-amber-400">'Accept: application/json'</span>]);

<span class="text-blue-400">$response</span> = <span class="text-green-400">curl_exec</span>(<span class="text-blue-400">$ch</span>);
<span class="text-blue-400">$result</span> = <span class="text-green-400">json_decode</span>(<span class="text-blue-400">$response</span>, <span class="text-purple-400">true</span>);

<span class="text-purple-400">foreach</span> (<span class="text-blue-400">$result</span>[<span class="text-amber-400">'data'</span>][<span class="text-amber-400">'composition'</span>] <span class="text-purple-400">as</span> <span class="text-blue-400">$component</span>) {
    <span class="text-purple-400">echo</span> <span class="text-blue-400">$component</span>[<span class="text-amber-400">'asset_code'</span>] . <span class="text-amber-400">': '</span> . <span class="text-blue-400">$component</span>[<span class="text-amber-400">'weight'</span>] . <span class="text-amber-400">"\n"</span>;
}</code></pre>
                    </div>
                </div>

                <!-- Webhook Example -->
                <div class="card-elevated overflow-hidden">
                    <div class="p-6 border-b border-slate-200">
                        <h3 class="font-display text-lg font-semibold text-slate-900">Handle Webhooks</h3>
                        <p class="text-slate-500 text-sm mt-1">Check the signature, then handle each transaction event.</p>
                    </div>
                    <div class="code-container">
                        <div class="code-header">
                            <div class="flex items-center gap-2">
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span class="terminal-dot bg-slate-600" aria-hidden="true"></span>
                                <span>Node.js</span>
                            </div>
                            <button class="copy-button" onclick="copyCode(this, 'code-webhook')">
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path>
                                </svg>
                                <span>Copy</span>
                            </button>
                        </div>
                        <pre class="p-4 code-block"><code id="code-webhook"><span class="text-purple-400">const</span> <span class="text-white">express</span> = <span class="text-green-400">require</span>(<span class="text-amber-400">'express'</span>);
<span class="text-purple-400">const</span> <span class="text-white">crypto</span> = <span class="text-green-400">require</span>(<span class="text-amber-400">'crypto'</span>);

<span class="text-purple-400">const</span> <span class="text-white">app</span> = <span class="text-green-400">express</span>();
<span class="text-slate-400">// Keep the raw body, because the signature is computed over the exact bytes</span>
<span class="text-white">app</span>.<span class="text-green-400">use</span>(<span class="text-white">express</span>.<span class="text-green-400">json</span>({ <span class="text-green-400">verify</span>: (<span class="text-white">req</span>, <span class="text-white">res</span>, <span class="text-white">buf</span>) <span class="text-blue-400">=></span> { <span class="text-white">req</span>.<span class="text-cyan-400">rawBody</span> = <span class="text-white">buf</span>; } }));

<span class="text-white">app</span>.<span class="text-green-400">post</span>(<span class="text-amber-400">'/webhooks'</span>, (<span class="text-white">req</span>, <span class="text-white">res</span>) <span class="text-blue-400">=></span> {
    <span class="text-slate-400">// Verify webhook signature (header value: sha256=&lt;hex&gt;)</span>
    <span class="text-purple-400">const</span> <span class="text-white">signature</span> = <span class="text-white">req</span>.<span class="text-cyan-400">headers</span>[<span class="text-amber-400">'x-webhook-signature'</span>] || <span class="text-amber-400">''</span>;
    <span class="text-purple-400">const</span> <span class="text-white">secret</span> = <span class="text-white">process</span>.<span class="text-cyan-400">env</span>.<span class="text-cyan-400">WEBHOOK_SECRET</span>;

    <span class="text-purple-400">const</span> <span class="text-white">expected</span> = <span class="text-amber-400">'sha256='</span> + <span class="text-white">crypto</span>
        .<span class="text-green-400">createHmac</span>(<span class="text-amber-400">'sha256'</span>, <span class="text-white">secret</span>)
        .<span class="text-green-400">update</span>(<span class="text-white">req</span>.<span class="text-cyan-400">rawBody</span>)
        .<span class="text-green-400">digest</span>(<span class="text-amber-400">'hex'</span>);

    <span class="text-purple-400">const</span> <span class="text-white">valid</span> = <span class="text-white">signature</span>.<span class="text-cyan-400">length</span> === <span class="text-white">expected</span>.<span class="text-cyan-400">length</span>
        &amp;&amp; <span class="text-white">crypto</span>.<span class="text-green-400">timingSafeEqual</span>(<span class="text-white">Buffer</span>.<span class="text-green-400">from</span>(<span class="text-white">signature</span>), <span class="text-white">Buffer</span>.<span class="text-green-400">from</span>(<span class="text-white">expected</span>));

    <span class="text-purple-400">if</span> (!<span class="text-white">valid</span>) {
        <span class="text-purple-400">return</span> <span class="text-white">res</span>.<span class="text-green-400">status</span>(<span class="text-pink-400">401</span>).<span class="text-green-400">send</span>(<span class="text-amber-400">'Invalid signature'</span>);
    }
    
    <span class="text-slate-400">// Process the webhook</span>
    <span class="text-purple-400">const</span> { <span class="text-white">event</span>, <span class="text-white">data</span> } = <span class="text-white">req</span>.<span class="text-cyan-400">body</span>;
    
    <span class="text-purple-400">switch</span> (<span class="text-white">event</span>) {
        <span class="text-purple-400">case</span> <span class="text-amber-400">'transaction.completed'</span>:
            <span class="text-white">console</span>.<span class="text-green-400">log</span>(<span class="text-amber-400">`Transaction </span>${<span class="text-white">data</span>.<span class="text-cyan-400">id</span>}<span class="text-amber-400"> completed`</span>);
            <span class="text-slate-400">// Handle completed transaction</span>
            <span class="text-purple-400">break</span>;
        <span class="text-purple-400">case</span> <span class="text-amber-400">'account.created'</span>:
            <span class="text-white">console</span>.<span class="text-green-400">log</span>(<span class="text-amber-400">`New account created: </span>${<span class="text-white">data</span>.<span class="text-cyan-400">account_id</span>}<span class="text-amber-400">`</span>);
            <span class="text-slate-400">// Handle new account</span>
            <span class="text-purple-400">break</span>;
    }
    
    <span class="text-white">res</span>.<span class="text-green-400">status</span>(<span class="text-pink-400">200</span>).<span class="text-green-400">send</span>(<span class="text-amber-400">'OK'</span>);
});</code></pre>
                    </div>
                </div>
            </div>
        </div>
    </section>

@endsection
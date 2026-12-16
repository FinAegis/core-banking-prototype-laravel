@extends('layouts.public')

@section('title', 'SDKs and Integration Guide - ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'SDKs and Integration Guide - ' . config('brand.name', 'Zelta'),
        'description' => 'You can connect your application to ' . config('brand.name', 'Zelta') . ' through the REST API or the official SDKs for JavaScript, Python and PHP. This guide shows both, plus the AI and partner tools.',
        'keywords' => config('brand.name', 'Zelta') . ', integration, API, SDK, webhooks, banking infrastructure, fintech, development',
    ])
@endsection

@push('styles')
<link href="https://fonts.bunny.net/css?family=fira-code:400,500&display=swap" rel="stylesheet" />
<style>
    .code-block {
        font-family: 'Fira Code', monospace;
        font-size: 0.875rem;
        line-height: 1.5;
        overflow-x: auto;
        white-space: pre;
    }
    .code-container {
        position: relative;
        background: #020617;
        border-radius: 0.75rem;
        overflow: hidden;
    }
    .code-header {
        background: #0f172a;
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
        transition: background-color 0.2s, color 0.2s;
        display: inline-flex;
        align-items: center;
        gap: 0.375rem;
        cursor: pointer;
        border: none;
    }
    .copy-button:hover {
        background: #475569;
        color: white;
    }
    .copy-button.copied {
        background: #10b981;
        color: white;
    }
    .status-indicator {
        position: absolute;
        top: 1rem;
        right: 1rem;
        padding: 0.25rem 0.75rem;
        border-radius: 9999px;
        font-size: 0.75rem;
        font-weight: 600;
    }
    .status-available {
        background: #dcfce7;
        color: #166534;
    }
</style>
@endpush

@section('content')

        <x-site.hero title="SDKs and Integration" variant="compact">
            <x-slot:before>
                <p class="text-sm text-slate-400 flex flex-wrap gap-x-4 gap-y-2">
                    <span>REST API v2</span>
                    <span>Cross-Chain and Decentralised Finance</span>
                    <span>Partner SDK Generator</span>
                    <span>Reporting Modules</span>
                    <span>AI Transaction Query</span>
                </p>
            </x-slot:before>
            <p>
                You can connect your application through the REST API or through an official SDK. Pick the approach that suits your project.
            </p>
            <x-slot:actions>
                <a href="#integration-methods" class="btn-primary btn-lg">
                    View Integration Options
                </a>
                <a href="{{ route('developers.show', 'api-docs') }}" class="btn-outline btn-lg">
                    Start with REST API
                </a>
            </x-slot:actions>
        </x-site.hero>

        <!-- SDK Source Notice -->
        <div class="bg-slate-50 border-b border-slate-200 py-4">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="flex items-start gap-3">
                    <svg class="w-5 h-5 text-blue-600 flex-shrink-0 mt-0.5" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    <p class="text-sm text-slate-700"><strong>The FinAegis SDKs are published to public registries.</strong> You can install them from npm, Packagist or PyPI with the commands below. You can also build them from the source in the main repository.</p>
                </div>
            </div>
        </div>

        <!-- Integration Methods -->
        <section id="integration-methods" class="site-section-dense bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-12">
                    <h2 class="site-h2 mb-4">Integration Approaches</h2>
                    <p class="site-lead max-w-3xl">
                        Both approaches use the same API. The SDKs save you from writing the HTTP calls yourself.
                    </p>
                </div>
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-2 gap-8">
                    <!-- REST API Integration -->
                    <div class="card-feature relative !p-8">
                        <div class="status-indicator status-available">Available Now</div>
                        <div class="flex items-center mb-6">
                            <div class="icon-box mr-4">
                                <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/>
                                </svg>
                            </div>
                            <div>
                                <h3 class="font-display text-2xl font-bold text-slate-900">REST API</h3>
                                <p class="text-slate-500">Direct HTTP and JSON calls</p>
                            </div>
                        </div>
                        
                        <p class="text-slate-600 mb-6">You can call the REST API from any programming language. An OpenAPI 3.0 specification describes every documented endpoint.</p>
                        
                        <div class="space-y-3 mb-6">
                            <div class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-3 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                <span class="text-slate-600">Standard HTTP methods and status codes</span>
                            </div>
                            <div class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-3 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                <span class="text-slate-600">API documentation for every endpoint</span>
                            </div>
                            <div class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-3 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                <span class="text-slate-600">A public demo environment with test data</span>
                            </div>
                            <div class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-3 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                <span class="text-slate-600">Postman collection available</span>
                            </div>
                        </div>
                        
                        <div class="flex flex-wrap gap-3">
                            <a href="{{ route('developers.show', 'api-docs') }}" class="btn-primary">
                                View API Docs
                                <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/>
                                </svg>
                            </a>
                            <a href="{{ route('developers.show', 'postman') }}" class="text-blue-700 hover:underline font-semibold inline-flex items-center px-4 py-3">
                                Postman Collection
                                <svg class="w-4 h-4 ml-1" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/>
                                </svg>
                            </a>
                        </div>
                    </div>

                    <!-- Native SDKs -->
                    <div class="card-feature relative !p-8">
                        <div class="status-indicator status-available">Available</div>
                        <div class="flex items-center mb-6">
                            <div class="icon-box mr-4">
                                <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"/>
                                </svg>
                            </div>
                            <div>
                                <h3 class="font-display text-2xl font-bold text-slate-900">Native SDKs</h3>
                                <p class="text-slate-500">Language-specific libraries</p>
                            </div>
                        </div>
                        
                        <p class="text-slate-600 mb-6">Official SDKs exist for JavaScript and TypeScript, Python and PHP. They cover accounts, transactions, transfers, assets, exchange rates, baskets, the GCU demo and webhooks.</p>

                        <div class="grid grid-cols-2 gap-3 mb-6">
                            <div class="flex items-center">
                                <svg class="w-5 h-5 flex-shrink-0 text-blue-600 mr-2" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                <span class="text-slate-700">JavaScript/TypeScript</span>
                            </div>
                            <div class="flex items-center">
                                <svg class="w-5 h-5 flex-shrink-0 text-blue-600 mr-2" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                <span class="text-slate-700">Python</span>
                            </div>
                            <div class="flex items-center">
                                <svg class="w-5 h-5 flex-shrink-0 text-blue-600 mr-2" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                <span class="text-slate-700">PHP</span>
                            </div>
                        </div>

                        <p class="text-sm text-slate-500 mb-6">SDKs for Go, Ruby and Java are not available yet.</p>

                        <div class="space-y-2">
                            <div class="bg-slate-900 rounded-lg px-4 py-2 font-mono text-green-400 text-sm">
                                <code>npm install @finaegis/sdk</code>
                            </div>
                            <div class="bg-slate-900 rounded-lg px-4 py-2 font-mono text-green-400 text-sm">
                                <code>pip install finaegis</code>
                            </div>
                            <div class="bg-slate-900 rounded-lg px-4 py-2 font-mono text-green-400 text-sm">
                                <code>composer require finaegis/php-sdk</code>
                            </div>
                        </div>
                        <p class="text-xs text-slate-500 mt-3">Each SDK installs with one command from its public registry.</p>
                    </div>


                </div>
            </div>
        </section>

        <!-- AI Agent SDK Section -->
        <section class="site-section-dense bg-slate-50 border-y border-slate-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-12">
                    <h2 class="site-h2 mb-4">AI Agent Integration</h2>
                    <p class="site-lead max-w-3xl">The AI endpoints are part of the REST API. The official SDKs do not wrap them yet, so you call them over HTTP.</p>
                </div>

                <div class="grid grid-cols-1 lg:grid-cols-2 gap-8">
                    <!-- AI SDK Example -->
                    <div class="card-feature p-6">
                        <h3 class="font-display text-xl font-semibold mb-4">AI Agent API</h3>
                        <div class="code-container">
                            <div class="code-header">
                                <span>JavaScript Example</span>
                                <button class="copy-button" onclick="copyCode(this)">Copy</button>
                            </div>
                            <pre class="code-block p-4"><code class="language-javascript"><span style="color: #546e7a;">// Send a message to the AI agent</span>
<span style="color: #c792ea;">const</span> <span style="color: #82aaff;">response</span> = <span style="color: #c792ea;">await</span> <span style="color: #82aaff;">fetch</span>(<span style="color: #c3e88d;">'{{ config('app.url') }}/api/ai/chat'</span>, {
  <span style="color: #f07178;">method</span>: <span style="color: #c3e88d;">'POST'</span>,
  <span style="color: #f07178;">headers</span>: {
    <span style="color: #c3e88d;">'Authorization'</span>: <span style="color: #c3e88d;">'Bearer your-api-token'</span>,
    <span style="color: #c3e88d;">'Content-Type'</span>: <span style="color: #c3e88d;">'application/json'</span>
  },
  <span style="color: #f07178;">body</span>: <span style="color: #82aaff;">JSON</span>.<span style="color: #89ddff;">stringify</span>({ <span style="color: #f07178;">message</span>: <span style="color: #c3e88d;">'What is my account balance?'</span> })
});

console.<span style="color: #89ddff;">log</span>(<span style="color: #c792ea;">await</span> <span style="color: #82aaff;">response</span>.<span style="color: #89ddff;">json</span>());</code></pre>
                        </div>
                    </div>

                    <!-- MCP Tools Example -->
                    <div class="card-feature p-6">
                        <h3 class="font-display text-xl font-semibold mb-4">MCP Tool Integration</h3>
                        <div class="code-container">
                            <div class="code-header">
                                <span>Claude Desktop configuration</span>
                                <button class="copy-button" onclick="copyCode(this)">Copy</button>
                            </div>
                            <pre class="code-block p-4"><code class="language-json">{
  <span style="color: #f07178;">"mcpServers"</span>: {
    <span style="color: #f07178;">"zelta"</span>: {
      <span style="color: #f07178;">"url"</span>: <span style="color: #c3e88d;">"https://{{ config('mcp.host', 'mcp.zelta.app') }}/mcp"</span>
    }
  }
}</code></pre>
                        </div>
                        <p class="text-sm text-slate-500 mt-3">An AI client connects to the Model Context Protocol server and calls its tools. You do not need an SDK for this.</p>
                    </div>
                </div>

                <div class="mt-8 flex flex-wrap items-center gap-6">
                    <a href="{{ route('demo.ai-agent') }}" class="btn-primary">
                        Try AI Agent Demo
                    </a>
                    <a href="/api/documentation#/AI%20Agent" class="text-blue-700 hover:underline font-semibold">
                        View AI API Docs →
                    </a>
                </div>
            </div>
        </section>

        <!-- MCP Server Section -->
        <section class="site-section-dense bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-12">
                    <h2 class="site-h2 mb-4">Model Context Protocol</h2>
                    <p class="site-lead max-w-3xl">The Model Context Protocol is an open standard that lets AI models use outside tools. The public server offers banking tools to any client that follows it.</p>
                </div>

                <div class="bg-slate-50 rounded-xl border border-slate-200 p-8">
                    <div class="grid grid-cols-1 md:grid-cols-3 gap-6 mb-8">
                        <div>
                            <div class="icon-box mb-3">
                                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 4a2 2 0 114 0v1a1 1 0 001 1h3a1 1 0 011 1v3a1 1 0 01-1 1h-1a2 2 0 100 4h1a1 1 0 011 1v3a1 1 0 01-1 1h-3a1 1 0 01-1-1v-1a2 2 0 10-4 0v1a1 1 0 01-1 1H7a1 1 0 01-1-1v-3a1 1 0 00-1-1H4a2 2 0 110-4h1a1 1 0 001-1V7a1 1 0 011-1h3a1 1 0 001-1V4z"></path>
                                </svg>
                            </div>
                            <h3 class="font-display font-semibold mb-2">{{ count((array) config('mcp.tools')) }} Tools in the Catalog</h3>
                            <p class="text-sm text-slate-500">The catalog has {{ count((array) config('mcp.tools')) }} tools. They read balances and transactions, send payments, quote exchange rates and start bank transfer sessions. On the public server at mcp.zelta.app, the tools that move money inside the platform are switched off.</p>
                        </div>
                        <div>
                            <div class="icon-box mb-3">
                                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"></path>
                                </svg>
                            </div>
                            <h3 class="font-display font-semibold mb-2">OAuth and Audit Log</h3>
                            <p class="text-sm text-slate-500">The user approves each connection with OAuth. The server records every tool call.</p>
                        </div>
                        <div>
                            <div class="icon-box mb-3">
                                <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"></path>
                                </svg>
                            </div>
                            <h3 class="font-display font-semibold mb-2">Spending Limits</h3>
                            <p class="text-sm text-slate-500">Each token has a daily spending limit for the payment tools. The user sets it on the consent screen.</p>
                        </div>
                    </div>

                    <div class="code-container">
                        <div class="code-header">
                            <span>Tool names</span>
                            <button class="copy-button" onclick="copyCode(this)">Copy</button>
                        </div>
                        <pre class="code-block p-4"><code class="language-json">{
  <span style="color: #f07178;">"server"</span>: <span style="color: #c3e88d;">"https://{{ config('mcp.host', 'mcp.zelta.app') }}/mcp"</span>,
  <span style="color: #f07178;">"tools"</span>: [
@foreach(array_keys((array) config('mcp.tools')) as $toolName)
    <span style="color: #c3e88d;">"{{ $toolName }}"</span>{{ $loop->last ? '' : ',' }}
@endforeach
  ]
}</code></pre>
                    </div>
                    <p class="text-sm text-slate-500 mt-4">The <a href="{{ route('developers.show', 'mcp-tools') }}" class="text-blue-700 hover:underline font-semibold">MCP tools reference</a> lists the scope and the type of each tool.</p>
                </div>
            </div>
        </section>

        <!-- SDK Coming Soon Section -->
        <section id="sdk-timeline" class="site-section-dense bg-slate-50 border-y border-slate-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="max-w-4xl">
                    <h2 class="site-h2 mb-4">Official SDKs</h2>
                    <p class="site-lead mb-6">
                        Official SDKs are available for JavaScript and TypeScript, Python and PHP. SDKs for Go, Ruby and Java are not available yet. A separate PHP package, finaegis/payment-sdk, can pay for x402 and Machine Payments Protocol requests automatically. Automatic payment is off by default. When you turn it on, you set the most one payment may cost.
                    </p>
                    <div class="flex flex-wrap gap-3 text-sm">
                        <span class="bg-emerald-50 px-4 py-2 rounded-lg border border-emerald-200 text-emerald-700">JavaScript/TypeScript</span>
                        <span class="bg-emerald-50 px-4 py-2 rounded-lg border border-emerald-200 text-emerald-700">Python</span>
                        <span class="bg-emerald-50 px-4 py-2 rounded-lg border border-emerald-200 text-emerald-700">PHP</span>
                    </div>
                </div>
            </div>
        </section>

        <!-- BaaS SDK Generation via Partner API -->
        <section id="baas-sdk-generation" class="site-section-dense bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-12">
                    <p class="text-sm font-medium text-slate-500 mb-3">
                        Partner API
                    </p>
                    <h2 class="site-h2 mb-4">Partner SDK Generator</h2>
                    <p class="site-lead max-w-3xl">
                        Partners on the Growth or Enterprise tier can ask the Partner API for a starter client. Today the generator builds it from templates, one language per request. The result has a README, a client class, an authentication helper and a package file.
                    </p>
                </div>

                <!-- Language Cards -->
                <div class="grid grid-cols-2 md:grid-cols-3 lg:grid-cols-5 gap-6 mb-12">
                    <div class="card-feature p-6">
                        <div class="icon-box mb-3">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"/>
                            </svg>
                        </div>
                        <h4 class="font-semibold text-slate-900 mb-1">TypeScript</h4>
                        <p class="text-xs text-slate-500">typescript</p>
                        <span class="inline-block mt-2 px-2 py-0.5 bg-slate-100 text-slate-600 rounded text-xs font-medium">Starter client</span>
                    </div>
                    <div class="card-feature p-6">
                        <div class="icon-box mb-3">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"/>
                            </svg>
                        </div>
                        <h4 class="font-semibold text-slate-900 mb-1">Python</h4>
                        <p class="text-xs text-slate-500">python</p>
                        <span class="inline-block mt-2 px-2 py-0.5 bg-slate-100 text-slate-600 rounded text-xs font-medium">Starter client</span>
                    </div>
                    <div class="card-feature p-6">
                        <div class="icon-box mb-3">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"/>
                            </svg>
                        </div>
                        <h4 class="font-semibold text-slate-900 mb-1">Java</h4>
                        <p class="text-xs text-slate-500">java</p>
                        <span class="inline-block mt-2 px-2 py-0.5 bg-slate-100 text-slate-600 rounded text-xs font-medium">Starter client</span>
                    </div>
                    <div class="card-feature p-6">
                        <div class="icon-box mb-3">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"/>
                            </svg>
                        </div>
                        <h4 class="font-semibold text-slate-900 mb-1">Go</h4>
                        <p class="text-xs text-slate-500">go</p>
                        <span class="inline-block mt-2 px-2 py-0.5 bg-slate-100 text-slate-600 rounded text-xs font-medium">Starter client</span>
                    </div>
                    <div class="card-feature p-6">
                        <div class="icon-box mb-3">
                            <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 20l4-16m4 4l4 4-4 4M6 16l-4-4 4-4"/>
                            </svg>
                        </div>
                        <h4 class="font-semibold text-slate-900 mb-1">PHP</h4>
                        <p class="text-xs text-slate-500">php</p>
                        <span class="inline-block mt-2 px-2 py-0.5 bg-slate-100 text-slate-600 rounded text-xs font-medium">Starter client</span>
                    </div>
                </div>

                <!-- SDK Generation Code Example -->
                <div class="max-w-4xl">
                    <h3 class="font-display text-xl font-semibold text-slate-900 mb-4">Ask the Partner API for a Starter Client</h3>
                    <p class="text-slate-500 mb-6">
                        Send one request for each language you need. The generator also supports C# and .NET. The Partner API signs you in with your partner client ID and client secret.
                    </p>

                    <div class="bg-slate-900 rounded-xl p-6 font-mono text-green-400 text-sm overflow-x-auto mb-8">
<pre><span class="text-slate-500"># Ask for a starter client in one language</span>
curl -X POST {{ config('app.url') }}/api/partner/v1/sdk/generate \
  -H "X-Partner-Client-Id: YOUR_CLIENT_ID" \
  -H "X-Partner-Client-Secret: YOUR_CLIENT_SECRET" \
  -H "Content-Type: application/json" \
  -d '{"language": "typescript"}'

<span class="text-slate-500"># List the supported languages</span>
curl {{ config('app.url') }}/api/partner/v1/sdk/languages \
  -H "X-Partner-Client-Id: YOUR_CLIENT_ID" \
  -H "X-Partner-Client-Secret: YOUR_CLIENT_SECRET"</pre>
                    </div>

                    <!-- Install Commands Grid -->
                    <h4 class="font-display text-lg font-semibold text-slate-900 mb-4">Quick Install</h4>
                    <p class="text-sm text-slate-500 mb-4">The official SDKs install from Packagist, npm and PyPI.</p>
                    <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4 mb-8">
                        <div>
                            <p class="text-sm font-medium text-slate-600 mb-2">PHP (Composer)</p>
                            <div class="bg-slate-900 rounded-lg p-4 font-mono text-green-400 text-sm overflow-x-auto">
                                <code>composer require finaegis/php-sdk</code>
                            </div>
                        </div>
                        <div>
                            <p class="text-sm font-medium text-slate-600 mb-2">JavaScript (npm)</p>
                            <div class="bg-slate-900 rounded-lg p-4 font-mono text-green-400 text-sm">
                                <code>npm install @finaegis/sdk</code>
                            </div>
                        </div>
                        <div>
                            <p class="text-sm font-medium text-slate-600 mb-2">Python (pip)</p>
                            <div class="bg-slate-900 rounded-lg p-4 font-mono text-green-400 text-sm">
                                <code>pip install finaegis</code>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- SDK Integration Guide -->
        <section id="partner-sdk-guide" class="site-section-dense bg-slate-50 border-y border-slate-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-12">
                    <h2 class="site-h2 mb-4">SDK Integration Guide</h2>
                    <p class="site-lead max-w-3xl">
                        This guide starts with the official SDK. It then shows the REST calls for the modules the SDK does not cover yet, such as cross-chain transfers, decentralised finance, the Travel Rule check and AI queries.
                    </p>
                </div>

                <div class="max-w-5xl space-y-8">
                    <!-- Step 1: Initialize the SDK -->
                    <div class="card-elevated overflow-hidden">
                        <div class="border-b border-slate-200 px-6 py-4">
                            <div class="flex items-center">
                                <span class="step-num mr-3">1</span>
                                <h3 class="font-display text-lg font-semibold text-slate-900">Set Up the SDK with Your API Key</h3>
                            </div>
                        </div>
                        <div class="p-6">
                            <p class="text-slate-500 mb-4">
                                Create an API token in your dashboard. Point the SDK at the server you want to use.
                            </p>
                            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                                <div>
                                    <p class="text-sm font-medium text-slate-600 mb-2">TypeScript</p>
                                    <div class="bg-slate-900 rounded-xl p-6 font-mono text-green-400 text-sm overflow-x-auto">
<pre>// Install: npm install @finaegis/sdk
import { FinAegis } from '@finaegis/sdk';

const client = new FinAegis({
  apiKey: process.env.FINAEGIS_API_KEY,
  baseURL: '{{ config('app.url') }}/api/v2'
});

const accounts = await client.accounts.list();</pre>
                                    </div>
                                </div>
                                <div>
                                    <p class="text-sm font-medium text-slate-600 mb-2">Python</p>
                                    <div class="bg-slate-900 rounded-xl p-6 font-mono text-green-400 text-sm overflow-x-auto">
<pre># Install: pip install finaegis
import os
from finaegis import FinAegis

client = FinAegis(
    api_key=os.environ['FINAEGIS_API_KEY'],
    base_url='{{ config('app.url') }}/api/v2'
)

accounts = client.accounts.list()</pre>
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <!-- Step 2: Cross-Chain and Decentralised Finance through REST -->
                    <div class="card-elevated overflow-hidden">
                        <div class="border-b border-slate-200 px-6 py-4">
                            <div class="flex items-center">
                                <span class="step-num mr-3">2</span>
                                <h3 class="font-display text-lg font-semibold text-slate-900">Call the Cross-Chain and Decentralised Finance Endpoints</h3>
                            </div>
                        </div>
                        <div class="p-6">
                            <p class="text-slate-500 mb-4">
                                The cross-chain endpoints quote and start bridge transfers through adapters for Wormhole, LayerZero and Axelar. The decentralised finance endpoints quote swaps through adapters for Uniswap, Aave, Curve and Lido. Integration adapters for third-party APIs; no partnership or endorsement implied.
                            </p>
                            <div class="bg-slate-900 rounded-xl p-6 font-mono text-green-400 text-sm overflow-x-auto">
<pre><span class="text-slate-500"># Quote a bridge transfer of USDC from Ethereum to Polygon</span>
curl -X POST {{ config('app.url') }}/api/v1/crosschain/bridge/quote \
  -H "Authorization: Bearer YOUR_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"from_chain": "ethereum", "to_chain": "polygon", "token": "USDC", "amount": "5000.00"}'

<span class="text-slate-500"># Quote a swap on Polygon</span>
curl -X POST {{ config('app.url') }}/api/v1/defi/swap/quote \
  -H "Authorization: Bearer YOUR_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"chain": "polygon", "from_token": "USDC", "to_token": "WETH", "amount": "5000.00"}'</pre>
                            </div>
                        </div>
                    </div>

                    <!-- Step 3: RegTech -->
                    <div class="card-elevated overflow-hidden">
                        <div class="border-b border-slate-200 px-6 py-4">
                            <div class="flex items-center">
                                <span class="step-num mr-3">3</span>
                                <h3 class="font-display text-lg font-semibold text-slate-900">Run a Travel Rule Check</h3>
                            </div>
                        </div>
                        <div class="p-6">
                            <p class="text-slate-500 mb-4">
                                The reporting modules are modelled on European markets and crypto-asset rules and on the Travel Rule. The Travel Rule check tells you which sender and recipient details a transfer needs. These modules do not by themselves make a deployment compliant.
                            </p>
                            <div class="bg-slate-900 rounded-xl p-6 font-mono text-green-400 text-sm overflow-x-auto">
<pre>curl -X POST {{ config('app.url') }}/api/regtech/travel-rule/check \
  -H "Authorization: Bearer YOUR_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "amount": 2500,
    "currency": "EUR",
    "originator": {"name": "Alice Example", "account_number": "LT00 0000 0000 0000 0000"},
    "beneficiary": {"name": "Bob Example", "account_number": "DE00 0000 0000 0000 0000 00"}
  }'</pre>
                            </div>
                        </div>
                    </div>

                    <!-- Step 4: AI Queries -->
                    <div class="card-elevated overflow-hidden">
                        <div class="border-b border-slate-200 px-6 py-4">
                            <div class="flex items-center">
                                <span class="step-num mr-3">4</span>
                                <h3 class="font-display text-lg font-semibold text-slate-900">Ask About Transactions in Plain Language</h3>
                            </div>
                        </div>
                        <div class="p-6">
                            <p class="text-slate-500 mb-4">
                                The AI query endpoint turns a question in plain language into transaction filters. It returns the matching transactions.
                            </p>
                            <div class="bg-slate-900 rounded-xl p-6 font-mono text-green-400 text-sm overflow-x-auto">
<pre>curl -X POST {{ config('app.url') }}/api/ai/query/transactions \
  -H "Authorization: Bearer YOUR_API_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{"query": "Payments over 500 euros last month"}'</pre>
                            </div>
                        </div>
                    </div>

                    <!-- SDK Module Reference -->
                    <div class="card-feature p-8">
                        <h3 class="font-display text-xl font-bold text-slate-900 mb-6">SDK Module Reference</h3>
                        <p class="text-slate-500 mb-6">
                            The official SDKs have these modules. The names are the same in JavaScript, Python and PHP, written in each language's style.
                        </p>
                        <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                            <div class="border border-slate-200 rounded-lg p-4">
                                <h4 class="font-semibold text-slate-900 mb-1">client.accounts</h4>
                                <p class="text-sm text-slate-500">Accounts, balances, deposits, withdrawals, freeze and unfreeze</p>
                            </div>
                            <div class="border border-slate-200 rounded-lg p-4">
                                <h4 class="font-semibold text-slate-900 mb-1">client.transactions</h4>
                                <p class="text-sm text-slate-500">Transaction lists and details</p>
                            </div>
                            <div class="border border-slate-200 rounded-lg p-4">
                                <h4 class="font-semibold text-slate-900 mb-1">client.transfers</h4>
                                <p class="text-sm text-slate-500">Transfers between accounts</p>
                            </div>
                            <div class="border border-slate-200 rounded-lg p-4">
                                <h4 class="font-semibold text-slate-900 mb-1">client.assets</h4>
                                <p class="text-sm text-slate-500">Supported assets</p>
                            </div>
                            <div class="border border-slate-200 rounded-lg p-4">
                                <h4 class="font-semibold text-slate-900 mb-1">client.exchangeRates</h4>
                                <p class="text-sm text-slate-500">Exchange rates and conversions</p>
                            </div>
                            <div class="border border-slate-200 rounded-lg p-4">
                                <h4 class="font-semibold text-slate-900 mb-1">client.baskets</h4>
                                <p class="text-sm text-slate-500">Currency baskets</p>
                            </div>
                            <div class="border border-slate-200 rounded-lg p-4">
                                <h4 class="font-semibold text-slate-900 mb-1">client.gcu</h4>
                                <p class="text-sm text-slate-500">The GCU software demo</p>
                            </div>
                            <div class="border border-slate-200 rounded-lg p-4">
                                <h4 class="font-semibold text-slate-900 mb-1">client.webhooks</h4>
                                <p class="text-sm text-slate-500">Webhook setup and deliveries</p>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <!-- Use Cases Section -->
        <section class="site-section-dense bg-white">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-12">
                    <h2 class="site-h2 mb-4">Built for Your Use Case</h2>
                    <p class="site-lead max-w-3xl">
                        These are examples of products you can model with the {{ config('brand.name', 'Zelta') }} modules. Each one still needs your own licences, partners and compliance work before it serves real customers.
                    </p>
                </div>
                
                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
                    <!-- Digital Wallets -->
                    <div class="card-feature p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-3">Digital Wallets</h3>
                        <p class="text-slate-600 mb-6">
                            You can build a wallet with accounts in several currencies. It can move money between users and keep a full transaction history.
                        </p>
                        <ul class="space-y-2 text-slate-500">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Multi-currency accounts
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Peer-to-peer transfers
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                QR code payments
                            </li>
                        </ul>
                    </div>
                    
                    <!-- Marketplace Banking -->
                    <div class="card-feature p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 3h2l.4 2M7 13h10l4-8H5.4M7 13L5.4 5M7 13l-2.293 2.293c-.63.63-.184 1.707.707 1.707H17m0 0a2 2 0 100 4 2 2 0 000-4zm-8 2a2 2 0 11-4 0 2 2 0 014 0z"/>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-3">Marketplace Banking</h3>
                        <p class="text-slate-600 mb-6">
                            You can model payments between buyers, sellers and AI agents. The agent protocol module covers split payments, escrow and disputes.
                        </p>
                        <ul class="space-y-2 text-slate-500">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Split payments
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Escrow
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Dispute handling
                            </li>
                        </ul>
                    </div>
                    
                    <!-- Neobanking -->
                    <div class="card-feature p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16m14 0h2m-2 0h-5m-9 0H3m2 0h5M9 7h1m-1 4h1m4-4h1m-1 4h1m-5 10v-5a1 1 0 011-1h2a1 1 0 011 1v5m-4 0h4"/>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-3">Neobanking</h3>
                        <p class="text-slate-600 mb-6">
                            You can prototype a digital bank with accounts, cards and loans. Card issuing runs through adapters for third-party card issuers.
                        </p>
                        <ul class="space-y-2 text-slate-500">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Digital account opening
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Card-issuing integration adapter
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Spending analysis
                            </li>
                        </ul>
                    </div>
                    
                    <!-- Corporate Banking -->
                    <div class="card-feature p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 13.255A23.931 23.931 0 0112 15c-3.183 0-6.22-.62-9-1.745M16 6V4a2 2 0 00-2-2h-4a2 2 0 00-2 2v2m4 6h.01M5 20h14a2 2 0 002-2V8a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-3">Corporate Banking</h3>
                        <p class="text-slate-600 mb-6">
                            You can model business banking with bulk payments and team permissions.
                        </p>
                        <ul class="space-y-2 text-slate-500">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Bulk payments
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Multi-user permissions
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Batch jobs
                            </li>
                        </ul>
                    </div>
                    
                    <!-- Lending Platform -->
                    <div class="card-feature p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-3">Lending Platform</h3>
                        <p class="text-slate-600 mb-6">
                            You can model loan products. The lending module covers applications, credit scoring, disbursement and repayments.
                        </p>
                        <ul class="space-y-2 text-slate-500">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Credit scoring
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Disbursements
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Repayment tracking
                            </li>
                        </ul>
                    </div>
                    
                    <!-- Investment Platform -->
                    <div class="card-feature p-8">
                        <div class="icon-box mb-6">
                            <svg class="w-10 h-10" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/>
                            </svg>
                        </div>
                        <h3 class="font-display text-2xl font-bold text-slate-900 mb-3">Investment Platform</h3>
                        <p class="text-slate-600 mb-6">
                            You can model portfolio tracking. The treasury module manages portfolios and rebalances them to target weights.
                        </p>
                        <ul class="space-y-2 text-slate-500">
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Net asset value calculation
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Portfolio tracking
                            </li>
                            <li class="flex items-start">
                                <svg class="w-5 h-5 text-blue-600 mt-0.5 mr-2 flex-shrink-0" fill="currentColor" viewBox="0 0 20 20">
                                    <path fill-rule="evenodd" d="M10 18a8 8 0 100-16 8 8 0 000 16zm3.707-9.293a1 1 0 00-1.414-1.414L9 10.586 7.707 9.293a1 1 0 00-1.414 1.414l2 2a1 1 0 001.414 0l4-4z" clip-rule="evenodd"/>
                                </svg>
                                Automated rebalancing
                            </li>
                        </ul>
                    </div>
                </div>
            </div>
        </section>
        
        <!-- Quick Start Guide -->
        <section class="site-section-dense bg-slate-50 border-y border-slate-200">
            <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
                <div class="mb-12">
                    <h2 class="site-h2 mb-4">Getting Started</h2>
                    <p class="site-lead max-w-3xl">These three steps connect your application to {{ config('brand.name', 'Zelta') }}.</p>
                </div>
                
                <div class="max-w-4xl">
                    <!-- Step 1 -->
                    <div class="flex items-start mb-12">
                        <div class="flex-shrink-0">
                            <div class="step-num">
                                1
                            </div>
                        </div>
                        <div class="ml-6 flex-1">
                            <h3 class="font-display text-xl font-bold text-slate-900 mb-3">Sign Up and Create an API Key</h3>
                            <p class="text-slate-600">
                                Create a free account and create an API key in your dashboard. The demo environment uses test data only.
                            </p>
                        </div>
                    </div>
                    
                    <!-- Step 2 -->
                    <div class="flex items-start mb-12">
                        <div class="flex-shrink-0">
                            <div class="step-num">
                                2
                            </div>
                        </div>
                        <div class="ml-6 flex-1">
                            <h3 class="font-display text-xl font-bold text-slate-900 mb-3">Create Your First Account</h3>
                            <p class="text-slate-600">
                                Use the API to create an account. Each account can hold balances in several currencies.
                            </p>
                        </div>
                    </div>
                    
                    <!-- Step 3 -->
                    <div class="flex items-start mb-12">
                        <div class="flex-shrink-0">
                            <div class="step-num">
                                3
                            </div>
                        </div>
                        <div class="ml-6 flex-1">
                            <h3 class="font-display text-xl font-bold text-slate-900 mb-3">Process Transactions</h3>
                            <p class="text-slate-600">
                                Send deposits, withdrawals and transfers. Follow their status through webhooks or by asking the API.
                            </p>
                        </div>
                    </div>
                    
                    <div>
                        <a href="{{ route('developers.show', 'examples') }}" class="btn-primary">
                            View Code Examples
                            <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M14 5l7 7m0 0l-7 7m7-7H3"/>
                            </svg>
                        </a>
                        <p class="text-slate-500 mt-4">
                            The examples page has code for the common operations.
                        </p>
                    </div>
                </div>
            </div>
        </section>

        <x-site.cta title="Start building">
            Pick your language and connect to {{ config('brand.name', 'Zelta') }}.
            <x-slot:actions>
                <a href="{{ route('register') }}" class="btn-primary btn-lg">
                    Get API Keys
                </a>
                <a href="{{ route('developers.show', 'examples') }}" class="btn-outline-dark btn-lg">
                    View Examples
                </a>
            </x-slot:actions>
        </x-site.cta>

        
        <script>
            function copyCode(button, code) {
                navigator.clipboard.writeText(code).then(function() {
                    button.classList.add('copied');
                    button.innerHTML = '<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg> Copied';
                    
                    setTimeout(function() {
                        button.classList.remove('copied');
                        button.innerHTML = '<svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z"></path></svg> Copy';
                    }, 2000);
                }).catch(function(err) {
                    console.error('Could not copy text: ', err);
                });
            }
        </script>
@endsection
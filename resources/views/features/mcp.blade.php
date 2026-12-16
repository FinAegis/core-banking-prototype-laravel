@extends('layouts.public')

@php
    $brand     = config('brand.name', 'Zelta');
    // One source for the tool count on every page: the whole catalog.
    $toolCount = count((array) config('mcp.tools', []));
    $scopeCount = count((array) config('mcp.scopes', []));
    $mcpUrl    = 'https://' . (string) config('mcp.host', 'mcp.zelta.app') . '/mcp';
@endphp

@section('title', 'Model Context Protocol Server for AI Agents | ' . $brand)

@section('seo')
    @include('partials.seo', [
        'title'       => 'Model Context Protocol Server for AI Agents - ' . $brand,
        'description' => 'A public Model Context Protocol server for AI agents such as Claude Desktop and Cursor. Agents can read balances and history, check payments, get exchange quotes and start bank transfer sessions within the limits you approve. Tools that move money are switched on only where the operator allows them.',
        'keywords'    => 'MCP, Model Context Protocol, AI banking, Claude Desktop, Cursor, agent banking, OAuth banking, AI payments, ' . $brand,
    ])

    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Model Context Protocol', 'url' => url('/features/mcp')]
    ]" />
@endsection

@section('content')

    <x-site.hero title="Model Context Protocol server for banking">
        <x-slot:before>
            @include('partials.breadcrumb', ['items' => [
                ['name' => 'Features', 'url' => url('/features')],
                ['name' => 'Model Context Protocol', 'url' => url('/features/mcp')]
            ]])
        </x-slot:before>
        <p>
            The server lets an AI agent work with your Zelta account. Zelta is a non-custodial wallet app built on FinAegis. The user's device holds the keys. Claude Desktop, Cursor, Continue.dev and other agents that follow the specification connect to one endpoint protected by OAuth. The agent can then read balances and history, check payments, get exchange quotes and start bank transfer sessions without any custom integration code.
        </p>
        <div class="mt-8 inline-flex items-center gap-3 rounded-xl border border-white/10 bg-slate-950 px-5 py-3 font-mono text-sm text-slate-200">
            <span class="text-blue-300">$</span>
            <span>npx -y &#64;finaegis/mcp</span>
        </div>
        <x-slot:actions>
            <a href="{{ url('/developers/mcp-tools') }}" class="btn-primary btn-lg">Developer reference</a>
            <a href="{{ $mcpUrl }}" class="btn-outline btn-lg" rel="noopener">Live endpoint</a>
        </x-slot:actions>
    </x-site.hero>

    <!-- Get started in 3 steps -->
    <section class="site-section bg-slate-50 border-y border-slate-200" id="get-started">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Get started in 3 steps">
                Three steps take you from a new account to the first tool call from your agent.
            </x-site.section-head>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                <div class="card-feature p-6 flex flex-col">
                    <div class="step-num mb-4">1</div>
                    <h3 class="font-display font-bold text-lg text-slate-900 mb-2">Create a Zelta account</h3>
                    <p class="text-sm text-slate-600 mb-4">You sign in with a one-time code sent to your email. There is no password.</p>
                    <a href="https://zelta.app" target="_blank" rel="noopener" class="btn-primary btn-sm mt-auto self-start">Open zelta.app →</a>
                </div>
                <div class="card-feature p-6 flex flex-col">
                    <div class="step-num mb-4">2</div>
                    <h3 class="font-display font-bold text-lg text-slate-900 mb-2">Add the connector to your AI</h3>
                    <p class="text-sm text-slate-600 mb-4">The setup page has a short snippet for Claude Desktop, Claude.ai, Cursor and Continue.dev. You paste it into your agent's settings.</p>
                    <a href="{{ url('/developers/mcp-tools#connect') }}" class="btn-outline-dark btn-sm mt-auto self-start">See connector setup →</a>
                </div>
                <div class="card-feature p-6 flex flex-col">
                    <div class="step-num mb-4">3</div>
                    <h3 class="font-display font-bold text-lg text-slate-900 mb-2">Approve what the agent may do</h3>
                    <p class="text-sm text-slate-600 mb-4">The first call opens a consent screen. You choose what the agent may do and set a daily spending limit. The agent then keeps its access token until you revoke it.</p>
                    <span class="text-sm text-slate-500 italic mt-auto">You can now ask your agent to use the tools.</span>
                </div>
            </div>
            <p class="text-sm text-slate-500 mt-10">
                The <a href="{{ url('/developers/mcp-tools') }}" class="site-link">developer reference</a> lists the tool schemas, the OAuth scopes and the error codes.
            </p>
        </div>
    </section>

    <!-- What MCP is -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-6">What Is the Model Context Protocol?</h2>
            <div class="max-w-3xl space-y-4 site-lead">
                <p>The Model Context Protocol is an open standard from Anthropic. It lets AI agents work with outside systems. Every agent uses the same message format, which is JSON-RPC over HTTP. With it an agent finds the available tools, calls them and reads context.</p>
                <p>For users, this means an agent you already use can act on your account. You do not need an extra app, and you do not copy API keys. The agent asks for the permissions it needs. You approve them and set a daily spending limit. The agent then gets a token that is bound to those limits.</p>
                <p>For developers, this means the Zelta server, built on FinAegis, works with any client that follows the specification. A new agent can connect without new code on our side.</p>
                <p>The catalog has {{ $toolCount }} tools. On the public server at mcp.zelta.app, the tools that move money inside the platform are switched off.</p>
            </div>
        </div>
    </section>

    <!-- Why Zelta is different -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="How the Zelta Server, Built on FinAegis, Is Different">
                Many servers of this kind only read data. This server can also make payments and other changes. Each change needs your consent and is recorded in the audit log.
            </x-site.section-head>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-4 gap-6">
                <div class="card-feature !p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1"/></svg>
                    </div>
                    <h3 class="font-display font-bold text-lg text-slate-900 mb-2">Payment rails</h3>
                    <p class="text-slate-600 text-sm">Payments stay within the permissions and the daily spending limit you set. Exchange trades do not count toward that limit yet. Each call is linked to the token, the permission and the client that made it. Converting stablecoins to fiat, where available, will be provided by licensed third parties under their own terms.</p>
                </div>
                <div class="card-feature !p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                    </div>
                    <h3 class="font-display font-bold text-lg text-slate-900 mb-2">Spending limits and safe retries</h3>
                    <p class="text-slate-600 text-sm">Each token has a daily spending limit. The default is $500 in 24 hours, and you can change it on the consent screen. A lock in Redis stops a retry from charging you twice. The amount is only counted against the limit when the payment succeeds.</p>
                </div>
                <div class="card-feature !p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3.055 11H5a2 2 0 012 2v1a2 2 0 002 2 2 2 0 012 2v2.945M8 3.935V5.5A2.5 2.5 0 0010.5 8h.5a2 2 0 012 2 2 2 0 104 0 2 2 0 012-2h1.064M15 20.488V18a2 2 0 012-2h3.064M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
                    </div>
                    <h3 class="font-display font-bold text-lg text-slate-900 mb-2">Multi-rail payments</h3>
                    <p class="text-slate-600 text-sm">The Machine Payments Protocol supports four rails: Stripe, Tempo, Lightning and card. The mpp.discovery tool finds services that accept Machine Payments Protocol payments. Each SMS counts against the daily send limit and the token's spending limit. These are integration adapters for third-party APIs. No partnership or endorsement is implied.</p>
                </div>
                <div class="card-feature !p-6">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                    </div>
                    <h3 class="font-display font-bold text-lg text-slate-900 mb-2">Audit attribution</h3>
                    <p class="text-slate-600 text-sm">Every agent action that moves money is written to the audit log. The entry names the token, the permission and the client.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- vs Legacy bank APIs -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="How agents connect: a separate integration or one standard">
                With a separate REST integration, each agent needs its own code for each service. With the Model Context Protocol, one standard connection works for every agent.
            </x-site.section-head>
            <div class="card-elevated overflow-x-auto max-w-5xl">
                <table class="w-full">
                    <thead class="bg-slate-50">
                        <tr>
                            <th class="text-left px-6 py-4 font-semibold text-slate-700"></th>
                            <th class="text-left px-6 py-4 font-semibold text-slate-700">Separate REST integration</th>
                            <th class="text-left px-6 py-4 font-semibold text-slate-900">Zelta server, built on FinAegis</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        <tr><td class="px-6 py-3 font-medium text-slate-900">Discovery</td><td class="px-6 py-3 text-slate-600 text-sm">Each service publishes its own documentation. A developer reads it by hand.</td><td class="px-6 py-3 text-sm text-slate-700">The agent finds the tools by itself through the protected resource metadata standard and the <code class="font-mono text-xs">tools/list</code> call.</td></tr>
                        <tr><td class="px-6 py-3 font-medium text-slate-900">Auth</td><td class="px-6 py-3 text-slate-600 text-sm">Each service has its own sign-in method for each type of client.</td><td class="px-6 py-3 text-sm text-slate-700">OAuth 2.1 with dynamic client registration. The agent registers itself.</td></tr>
                        <tr><td class="px-6 py-3 font-medium text-slate-900">Spending limits</td><td class="px-6 py-3 text-slate-600 text-sm">Each integration adds its own limits, if it has any.</td><td class="px-6 py-3 text-sm text-slate-700">Each token has a limit. You set it on the consent screen, and the server enforces it.</td></tr>
                        <tr><td class="px-6 py-3 font-medium text-slate-900">Idempotency</td><td class="px-6 py-3 text-slate-600 text-sm">Each API handles repeated requests in its own way.</td><td class="px-6 py-3 text-sm text-slate-700">Every payment call needs a unique key. A lock stops a second charge.</td></tr>
                        <tr><td class="px-6 py-3 font-medium text-slate-900">Audit and anti-money laundering checks</td><td class="px-6 py-3 text-slate-600 text-sm">Someone links each agent to a user and a transaction by hand.</td><td class="px-6 py-3 text-sm text-slate-700">Every call is linked to its token, permission and client.</td></tr>
                        <tr><td class="px-6 py-3 font-medium text-slate-900">New client onboarding</td><td class="px-6 py-3 text-slate-600 text-sm">The service has to publish a new client library or new documentation.</td><td class="px-6 py-3 text-sm text-slate-700">Any client that follows the specification can connect.</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- Use cases -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">What agents do with this</h2>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-6">
                <div class="card-feature !p-6">
                    <h3 class="font-display font-bold text-lg text-slate-900 mb-3">Agent treasurer</h3>
                    <p class="text-slate-600 text-sm">A finance agent watches the balances and gets exchange quotes. It then reports back to you. Unique request keys make retries safe.</p>
                </div>
                <div class="card-feature !p-6">
                    <h3 class="font-display font-bold text-lg text-slate-900 mb-3">Customer-service co-pilot</h3>
                    <p class="text-slate-600 text-sm">A support agent reads the transaction history and checks the status of a payment. It can also send an SMS for the user. Each action is recorded in the audit log under that agent's token.</p>
                </div>
                <div class="card-feature !p-6">
                    <h3 class="font-display font-bold text-lg text-slate-900 mb-3">Recurring agent workflows</h3>
                    <p class="text-slate-600 text-sm">An agent can run regular tasks such as monthly payouts or small grants. Its token renews itself, so the agent does not ask you to approve it again. It stops working when you revoke the token.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Stats strip -->
    <section class="bg-white border-b border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid grid-cols-2 lg:grid-cols-4">
                <div class="py-8 lg:py-10 pr-6"><div class="font-display text-3xl lg:text-4xl font-extrabold tracking-tight text-slate-900 tabular-nums">{{ $toolCount }}</div><div class="text-sm text-slate-500 mt-1">tools in the catalog</div></div>
                <div class="py-8 lg:py-10 pr-6 lg:pl-8 lg:border-l lg:border-slate-200"><div class="font-display text-3xl lg:text-4xl font-extrabold tracking-tight text-slate-900 tabular-nums">4</div><div class="text-sm text-slate-500 mt-1">resources</div></div>
                <div class="py-8 lg:py-10 pr-6 lg:pl-8 lg:border-l lg:border-slate-200 border-t border-slate-200 lg:border-t-0"><div class="font-display text-3xl lg:text-4xl font-extrabold tracking-tight text-slate-900 tabular-nums">{{ $scopeCount }}</div><div class="text-sm text-slate-500 mt-1">permission scopes</div></div>
                <div class="py-8 lg:py-10 pr-6 lg:pl-8 lg:border-l lg:border-slate-200 border-t border-slate-200 lg:border-t-0"><div class="font-display text-3xl lg:text-4xl font-extrabold tracking-tight text-slate-900 tabular-nums">4</div><div class="text-sm text-slate-500 mt-1">Machine Payments Protocol rails</div></div>
            </div>
        </div>
    </section>

    <x-site.cta title="Connect your agent to Zelta">
        You do not need to install a client library or copy an API key. The npm package handles the OAuth sign-in for you. It stores your token in a private file on your computer, or in the system keychain if you choose.
        <x-slot:actions>
            <a href="{{ url('/developers/mcp-tools') }}" class="btn-primary btn-lg">Developer reference</a>
            <a href="https://github.com/FinAegis/core-banking-prototype-laravel/blob/main/docs/13-AI-FRAMEWORK/03-MCP-Quickstart.md" class="btn-outline-dark btn-lg" rel="noopener">Quickstart on GitHub</a>
        </x-slot:actions>
    </x-site.cta>

@endsection

@extends('layouts.public')

@section('title', 'Machine Payments Protocol for Agent Payments on Several Rails | ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Machine Payments Protocol for Agent Payments on Several Rails - ' . config('brand.name', 'Zelta'),
        'description' => 'The Machine Payments Protocol lets AI agents pay for APIs with an HTTP 402 response. It supports Stripe, Tempo, Lightning and card payments, works over the Model Context Protocol and enforces spending limits.',
        'keywords' => 'machine payments, Machine Payments Protocol, HTTP 402, Stripe, Tempo, Lightning, AI agent payments, Model Context Protocol, spending limits, multi-rail',
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Machine Payments Protocol', 'url' => url('/features/machine-payments')]
    ]" />
@endsection

@section('content')

    <!-- Hero -->
    <section class="bg-fa-navy relative overflow-hidden">
        <div class="absolute inset-0 bg-grid-pattern"></div>
        <div class="relative max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 py-20 lg:py-24">
            <div class="text-center">
                <div class="flex justify-center mb-6">
                    <div class="w-20 h-20 bg-white/10 rounded-2xl flex items-center justify-center">
                        <svg class="w-10 h-10 text-white" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"></path>
                        </svg>
                    </div>
                </div>
                <div class="inline-flex items-center px-3 py-1 bg-white/10 backdrop-blur-sm rounded-full text-sm text-slate-300 mb-6">
                    <span class="w-2 h-2 bg-emerald-400 rounded-full mr-2"></span>
                    Payments on several rails
                </div>
                <h1 class="text-4xl md:text-5xl lg:text-6xl font-bold text-white mb-6">
                    Machine Payments Protocol
                </h1>
                <p class="text-lg md:text-xl text-slate-300 max-w-3xl mx-auto mb-8">
                    The Machine Payments Protocol lets an AI agent pay for an API call. The server answers with HTTP 402 Payment Required, and the agent pays. The Machine Payments Protocol supports four rails: Stripe, Tempo, Lightning and card. The agent can choose the payment method that suits each call, in fiat or in crypto.
                </p>
                <p class="text-sm text-slate-400 max-w-3xl mx-auto mb-8">
                    These are integration adapters for third-party APIs. No partnership or endorsement is implied.
                </p>
                <div class="flex flex-wrap justify-center gap-4">
                    <a href="{{ url('/api/v1/mpp/status') }}" class="btn btn-outline">View Protocol Status</a>
                    <a href="{{ url('/features/x402-protocol') }}" class="btn btn-outline">Compare with x402</a>
                </div>
            </div>
        </div>
    </section>

    <!-- How It Works -->
    <section class="py-16 lg:py-20 bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="text-3xl font-bold text-slate-900 text-center mb-12">How It Works</h2>
            <div class="grid md:grid-cols-3 gap-8">
                <div class="text-center">
                    <div class="w-16 h-16 bg-red-100 rounded-2xl flex items-center justify-center mx-auto mb-4">
                        <span class="text-2xl font-bold text-red-600">402</span>
                    </div>
                    <h3 class="text-lg font-semibold text-slate-900 mb-2">Challenge Issued</h3>
                    <p class="text-slate-600">The server returns a <code>WWW-Authenticate: Payment</code> header. It contains the price, the accepted payment rails and a signed challenge.</p>
                </div>
                <div class="text-center">
                    <div class="w-16 h-16 bg-blue-100 rounded-2xl flex items-center justify-center mx-auto mb-4">
                        <svg class="w-8 h-8 text-blue-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    </div>
                    <h3 class="text-lg font-semibold text-slate-900 mb-2">Payment Sent</h3>
                    <p class="text-slate-600">The client chooses a rail, such as Stripe, Tempo, Lightning or a card. It pays on that rail and then repeats the request with an <code>Authorization: Payment</code> header.</p>
                </div>
                <div class="text-center">
                    <div class="w-16 h-16 bg-emerald-100 rounded-2xl flex items-center justify-center mx-auto mb-4">
                        <svg class="w-8 h-8 text-emerald-600" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                    </div>
                    <h3 class="text-lg font-semibold text-slate-900 mb-2">Resource Delivered</h3>
                    <p class="text-slate-600">The server checks and settles the payment. It returns the resource with a <code>Payment-Receipt</code> header. Failures come back as standard problem details.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Multi-Rail Comparison -->
    <section class="py-16 lg:py-20 bg-slate-50">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="text-3xl font-bold text-slate-900 text-center mb-12">Payment Rails</h2>
            <div class="overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="bg-slate-100">
                            <th class="p-4 font-semibold text-slate-900">Rail</th>
                            <th class="p-4 font-semibold text-slate-900">Type</th>
                            <th class="p-4 font-semibold text-slate-900">Currencies</th>
                            <th class="p-4 font-semibold text-slate-900">How it settles</th>
                            <th class="p-4 font-semibold text-slate-900">Best For</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        <tr><td class="p-4 font-medium">Stripe shared payment token</td><td class="p-4">Fiat</td><td class="p-4">USD, EUR, GBP</td><td class="p-4">Through a Stripe PaymentIntent</td><td class="p-4">SaaS, API monetization</td></tr>
                        <tr><td class="p-4 font-medium">Tempo</td><td class="p-4">Stablecoin</td><td class="p-4">USDC, USDT</td><td class="p-4">On the Tempo network</td><td class="p-4">Decentralised finance, cross-border</td></tr>
                        <tr><td class="p-4 font-medium">Lightning</td><td class="p-4">Bitcoin</td><td class="p-4">BTC</td><td class="p-4">Over Lightning, proven by the payment preimage</td><td class="p-4">Micropayments</td></tr>
                        <tr><td class="p-4 font-medium">Card</td><td class="p-4">Fiat</td><td class="p-4">USD, EUR, GBP</td><td class="p-4">Through the card network</td><td class="p-4">Traditional commerce</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- MCP Integration -->
    <section class="py-16 lg:py-20 bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid md:grid-cols-2 gap-12 items-center">
                <div>
                    <h2 class="text-3xl font-bold text-slate-900 mb-6">Built-in Model Context Protocol support</h2>
                    <p class="text-slate-600 mb-4">
                        The Machine Payments Protocol defines error code <strong>-32042</strong> for the Model Context Protocol. It means the same as HTTP 402. An agent that calls tools over the Model Context Protocol can pay for them without extra HTTP requests.
                    </p>
                    <ul class="space-y-3">
                        <li class="flex items-start"><span class="text-emerald-500 mr-2 mt-1">&#10003;</span><span><strong>mpp.payment</strong> answers a 402 challenge and creates the payment credential.</span></li>
                        <li class="flex items-start"><span class="text-emerald-500 mr-2 mt-1">&#10003;</span><span><strong>mpp.discovery</strong> finds resources that accept these payments.</span></li>
                        <li class="flex items-start"><span class="text-emerald-500 mr-2 mt-1">&#10003;</span><span><strong>Spending limits</strong> set a daily budget and a budget per payment for each agent.</span></li>
                        <li class="flex items-start"><span class="text-emerald-500 mr-2 mt-1">&#10003;</span><span><strong>Automatic payment</strong> lets an agent pay by itself while it stays within its budget.</span></li>
                    </ul>
                </div>
                <div class="bg-slate-900 rounded-xl p-6 text-sm font-mono text-emerald-400 overflow-x-auto">
<pre>// MCP error -32042 (Payment Required)
{
  "error": {
    "code": -32042,
    "message": "Payment Required",
    "data": {
      "challenge": "Payment eyJ...",
      "rails": ["stripe", "tempo"],
      "amount_cents": 50,
      "currency": "USD"
    }
  }
}</pre>
                </div>
            </div>
        </div>
    </section>

    <!-- Protocol Comparison -->
    <section class="py-16 lg:py-20 bg-slate-50">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="text-3xl font-bold text-slate-900 text-center mb-12">Machine Payments Protocol, x402 and Agent Payments Protocol compared</h2>
            <div class="grid md:grid-cols-3 gap-8">
                <div class="bg-white rounded-xl p-6 shadow-sm border border-slate-200">
                    <h3 class="text-xl font-bold text-slate-900 mb-3">x402</h3>
                    <p class="text-sm text-slate-500 mb-4">Coinbase</p>
                    <ul class="text-slate-600 space-y-2 text-sm">
                        <li>USDC on Ethereum-compatible networks and Solana</li>
                        <li>Its own payment headers</li>
                        <li>A facilitator settles the payment</li>
                        <li>Crypto only</li>
                    </ul>
                </div>
                <div class="bg-white rounded-xl p-6 shadow-sm border-2 border-blue-500">
                    <h3 class="text-xl font-bold text-blue-600 mb-3">Machine Payments Protocol</h3>
                    <p class="text-sm text-slate-500 mb-4">Stripe + Tempo Labs</p>
                    <ul class="text-slate-600 space-y-2 text-sm">
                        <li>Stripe, Tempo, Lightning and card</li>
                        <li>Standard HTTP authorization headers</li>
                        <li>Challenges signed with HMAC-SHA256</li>
                        <li>Fiat and crypto rails</li>
                    </ul>
                </div>
                <div class="bg-white rounded-xl p-6 shadow-sm border border-slate-200">
                    <h3 class="text-xl font-bold text-slate-900 mb-3">Agent Payments Protocol</h3>
                    <p class="text-sm text-slate-500 mb-4">Google</p>
                    <ul class="text-slate-600 space-y-2 text-sm">
                        <li>Cart, intent and payment mandates</li>
                        <li>Verifiable digital credentials</li>
                        <li>Uses x402 and the Machine Payments Protocol as payment methods</li>
                        <li>Records who authorised each payment</li>
                    </ul>
                </div>
            </div>
        </div>
    </section>

    <!-- Quick Start -->
    <section class="py-20 bg-white">
        <div class="max-w-4xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="text-center mb-16">
                <h2 class="font-display text-3xl font-bold text-slate-900">Try It Now</h2>
                <p class="text-slate-500 mt-4">These three steps take you from discovery to a paid API response.</p>
            </div>
            <div class="space-y-8">
                <div class="flex gap-6">
                    <div class="flex-shrink-0 w-10 h-10 bg-blue-600 rounded-full flex items-center justify-center text-white font-bold">1</div>
                    <div class="flex-1">
                        <h3 class="font-semibold text-lg text-slate-900 mb-2">Find out which payment rails the server accepts</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-lg p-4 text-sm overflow-x-auto"><code><span class="text-emerald-400">$</span> curl https://api.example.com/.well-known/mpp-configuration | jq

{
  <span class="text-emerald-400">"mpp_version"</span>: 1,
  <span class="text-emerald-400">"supported_rails"</span>: [<span class="text-amber-300">"stripe"</span>, <span class="text-amber-300">"tempo"</span>, <span class="text-amber-300">"lightning"</span>, <span class="text-amber-300">"card"</span>],
  <span class="text-emerald-400">"endpoints"</span>: { ... }
}</code></pre>
                    </div>
                </div>
                <div class="flex gap-6">
                    <div class="flex-shrink-0 w-10 h-10 bg-blue-600 rounded-full flex items-center justify-center text-white font-bold">2</div>
                    <div class="flex-1">
                        <h3 class="font-semibold text-lg text-slate-900 mb-2">Call an endpoint that charges for access</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-lg p-4 text-sm overflow-x-auto"><code><span class="text-emerald-400">$</span> curl -i https://api.example.com/v1/premium/data \
  -H <span class="text-amber-300">"Authorization: Bearer YOUR_TOKEN"</span>

<span class="text-red-400">HTTP/1.1 402 Payment Required</span>
WWW-Authenticate: Payment eyJpZC...
Content-Type: application/json

{<span class="text-emerald-400">"error"</span>:<span class="text-amber-300">"PAYMENT_REQUIRED"</span>,<span class="text-emerald-400">"pricing"</span>:{<span class="text-emerald-400">"amount_cents"</span>:50,<span class="text-emerald-400">"currency"</span>:<span class="text-amber-300">"USD"</span>,<span class="text-emerald-400">"rails"</span>:[<span class="text-amber-300">"stripe"</span>,<span class="text-amber-300">"tempo"</span>]}}</code></pre>
                    </div>
                </div>
                <div class="flex gap-6">
                    <div class="flex-shrink-0 w-10 h-10 bg-blue-600 rounded-full flex items-center justify-center text-white font-bold">3</div>
                    <div class="flex-1">
                        <h3 class="font-semibold text-lg text-slate-900 mb-2">Pay and receive data</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-lg p-4 text-sm overflow-x-auto"><code><span class="text-emerald-400">$</span> curl https://api.example.com/v1/premium/data \
  -H <span class="text-amber-300">"Authorization: Payment eyJjaGFsbG..."</span> \
  -H <span class="text-amber-300">"Accept: application/json"</span>

<span class="text-emerald-400">HTTP/1.1 200 OK</span>
Payment-Receipt: eyJzdGF0dXMi...

{<span class="text-emerald-400">"data"</span>: {<span class="text-emerald-400">"market_cap"</span>: <span class="text-amber-300">"2.1T"</span>, <span class="text-emerald-400">"volume_24h"</span>: <span class="text-amber-300">"89.4B"</span>}}</code></pre>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Error Handling -->
    <section class="py-16 lg:py-20 bg-slate-50">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="text-center mb-12">
                <h2 class="text-3xl font-bold text-slate-900">Error Handling</h2>
                <p class="text-slate-500 mt-4">Every failure returns a standard problem details response. Your agent can read it and see what went wrong.</p>
            </div>
            <div class="grid md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <h3 class="text-xl font-bold text-slate-900 mb-3">Spending Limit Exceeded</h3>
                    <p class="text-slate-600 mb-4">The server returns this error when an agent has used up its daily budget or its budget for one payment.</p>
                    <pre class="bg-slate-900 text-slate-300 rounded-lg p-4 text-sm overflow-x-auto"><code>{
  <span class="text-emerald-400">"type"</span>: <span class="text-amber-300">"spending-limit-exceeded"</span>,
  <span class="text-emerald-400">"title"</span>: <span class="text-amber-300">"Daily budget exceeded"</span>,
  <span class="text-emerald-400">"detail"</span>: <span class="text-amber-300">"Agent agent-123 has spent $48.50 of $50.00 daily limit"</span>,
  <span class="text-emerald-400">"status"</span>: 402
}</code></pre>
                </div>
                <div class="card-feature !p-8">
                    <h3 class="text-xl font-bold text-slate-900 mb-3">Settlement Failed</h3>
                    <p class="text-slate-600 mb-4">The server returns this error when the chosen payment rail rejects the payment.</p>
                    <pre class="bg-slate-900 text-slate-300 rounded-lg p-4 text-sm overflow-x-auto"><code>{
  <span class="text-emerald-400">"type"</span>: <span class="text-amber-300">"settlement-failed"</span>,
  <span class="text-emerald-400">"title"</span>: <span class="text-amber-300">"Payment settlement failed"</span>,
  <span class="text-emerald-400">"detail"</span>: <span class="text-amber-300">"Rail 'stripe' returned error: card_declined"</span>,
  <span class="text-emerald-400">"status"</span>: 402
}</code></pre>
                </div>
            </div>
        </div>
    </section>

    <!-- CTA -->
    <section class="py-16 lg:py-20 bg-fa-navy">
        <div class="max-w-3xl mx-auto px-4 text-center">
            <h2 class="text-3xl font-bold text-white mb-6">The platform supports x402, the Machine Payments Protocol and the Agent Payments Protocol</h2>
            <p class="text-slate-300 mb-8">Mandates from the Agent Payments Protocol limit what an agent may spend. Your AI agents can choose the payment method that suits each payment.</p>
            <div class="flex flex-wrap justify-center gap-4">
                <a href="{{ url('/features/zelta-cli') }}" class="btn btn-outline">Zelta CLI</a>
                <a href="{{ url('/features/x402-protocol') }}" class="btn btn-outline">x402 Protocol</a>
                <a href="{{ url('/api/documentation') }}" class="btn btn-outline">Developer Docs</a>
            </div>
        </div>
    </section>

@endsection

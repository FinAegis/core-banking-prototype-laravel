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

    <x-site.hero title="Machine Payments Protocol">
        <x-slot:before>
            <p class="text-sm text-slate-400">Payments on several rails</p>
        </x-slot:before>
        <p>
            The Machine Payments Protocol lets an AI agent pay for an API call. The server answers with HTTP 402 Payment Required, and the agent pays. The Machine Payments Protocol supports four rails: Stripe, Tempo, Lightning and card. The agent can choose the payment method that suits each call, in fiat or in crypto.
        </p>
        <p>
            These are integration adapters for third-party APIs. No partnership or endorsement is implied.
        </p>
        <x-slot:actions>
            <a href="{{ url('/api/v1/mpp/status') }}" class="btn-primary btn-lg">View Protocol Status</a>
            <a href="{{ url('/features/x402-protocol') }}" class="btn-outline btn-lg">Compare with x402</a>
        </x-slot:actions>
    </x-site.hero>

    <!-- How It Works -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">How It Works</h2>
            <div class="grid md:grid-cols-3 gap-8">
                <div>
                    <div class="icon-box mb-4">
                        <span class="font-display text-sm font-bold">402</span>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Challenge Issued</h3>
                    <p class="text-slate-600">The server returns a <code>WWW-Authenticate: Payment</code> header. It contains the price, the accepted payment rails and a signed challenge.</p>
                </div>
                <div>
                    <div class="icon-box mb-4">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"></path></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Payment Sent</h3>
                    <p class="text-slate-600">The client chooses a rail, such as Stripe, Tempo, Lightning or a card. It pays on that rail and then repeats the request with an <code>Authorization: Payment</code> header.</p>
                </div>
                <div>
                    <div class="icon-box mb-4">
                        <svg class="w-8 h-8" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"></path></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Resource Delivered</h3>
                    <p class="text-slate-600">The server checks and settles the payment. It returns the resource with a <code>Payment-Receipt</code> header. Failures come back as standard problem details.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Multi-Rail Comparison -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Payment Rails</h2>
            <div class="card-elevated overflow-x-auto">
                <table class="w-full text-left border-collapse">
                    <thead>
                        <tr class="bg-slate-50 border-b border-slate-200">
                            <th class="p-4 font-semibold text-slate-900">Rail</th>
                            <th class="p-4 font-semibold text-slate-900">Type</th>
                            <th class="p-4 font-semibold text-slate-900">Currencies</th>
                            <th class="p-4 font-semibold text-slate-900">How it settles</th>
                            <th class="p-4 font-semibold text-slate-900">Best For</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200 text-slate-600">
                        <tr><td class="p-4 font-medium text-slate-900">Stripe shared payment token</td><td class="p-4">Fiat</td><td class="p-4">USD, EUR, GBP</td><td class="p-4">Through a Stripe PaymentIntent</td><td class="p-4">SaaS, API monetization</td></tr>
                        <tr><td class="p-4 font-medium text-slate-900">Tempo</td><td class="p-4">Stablecoin</td><td class="p-4">USDC, USDT</td><td class="p-4">On the Tempo network</td><td class="p-4">Decentralised finance, cross-border</td></tr>
                        <tr><td class="p-4 font-medium text-slate-900">Lightning</td><td class="p-4">Bitcoin</td><td class="p-4">BTC</td><td class="p-4">Over Lightning, proven by the payment preimage</td><td class="p-4">Micropayments</td></tr>
                        <tr><td class="p-4 font-medium text-slate-900">Card</td><td class="p-4">Fiat</td><td class="p-4">USD, EUR, GBP</td><td class="p-4">Through the card network</td><td class="p-4">Traditional commerce</td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- MCP Integration -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <div class="grid md:grid-cols-2 gap-12 items-center">
                <div>
                    <h2 class="site-h2 mb-6">Built-in Model Context Protocol support</h2>
                    <p class="text-slate-600 mb-4">
                        The Machine Payments Protocol defines error code <strong>-32042</strong> for the Model Context Protocol. It means the same as HTTP 402. An agent that calls tools over the Model Context Protocol can pay for them without extra HTTP requests.
                    </p>
                    <ul class="space-y-3 text-slate-600">
                        <li class="flex items-start"><span class="text-blue-600 mr-2 mt-1">&#10003;</span><span><strong>mpp.payment</strong> answers a 402 challenge and creates the payment credential.</span></li>
                        <li class="flex items-start"><span class="text-blue-600 mr-2 mt-1">&#10003;</span><span><strong>mpp.discovery</strong> finds resources that accept these payments.</span></li>
                        <li class="flex items-start"><span class="text-blue-600 mr-2 mt-1">&#10003;</span><span><strong>Spending limits</strong> set a daily budget and a budget per payment for each agent.</span></li>
                        <li class="flex items-start"><span class="text-blue-600 mr-2 mt-1">&#10003;</span><span><strong>Automatic payment</strong> lets an agent pay by itself while it stays within its budget.</span></li>
                    </ul>
                </div>
                <div class="bg-slate-900 rounded-xl p-6 text-sm font-mono text-slate-300 overflow-x-auto">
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
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <h2 class="site-h2 mb-12">Machine Payments Protocol, x402 and Agent Payments Protocol compared</h2>
            <div class="grid md:grid-cols-3 gap-8">
                <div class="card-feature p-6">
                    <h3 class="font-display text-xl font-bold text-slate-900 mb-3">x402</h3>
                    <p class="text-sm text-slate-500 mb-4">Coinbase</p>
                    <ul class="text-slate-600 space-y-2 text-sm">
                        <li>USDC on Ethereum-compatible networks and Solana</li>
                        <li>Its own payment headers</li>
                        <li>A facilitator settles the payment</li>
                        <li>Crypto only</li>
                    </ul>
                </div>
                <div class="card-feature p-6">
                    <h3 class="font-display text-xl font-bold text-slate-900 mb-3">Machine Payments Protocol</h3>
                    <p class="text-sm text-slate-500 mb-4">Stripe + Tempo Labs</p>
                    <ul class="text-slate-600 space-y-2 text-sm">
                        <li>Stripe, Tempo, Lightning and card</li>
                        <li>Standard HTTP authorization headers</li>
                        <li>Challenges signed with HMAC-SHA256</li>
                        <li>Fiat and crypto rails</li>
                    </ul>
                </div>
                <div class="card-feature p-6">
                    <h3 class="font-display text-xl font-bold text-slate-900 mb-3">Agent Payments Protocol</h3>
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
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Try It Now">
                These three steps take you from discovery to a paid API response.
            </x-site.section-head>
            <div class="max-w-4xl space-y-8">
                <div class="flex gap-5">
                    <span class="step-num">1</span>
                    <div class="flex-1 min-w-0">
                        <h3 class="font-display font-semibold text-lg text-slate-900 mb-2">Find out which payment rails the server accepts</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code><span class="text-emerald-400">$</span> curl https://api.example.com/.well-known/mpp-configuration | jq

{
  <span class="text-emerald-400">"mpp_version"</span>: 1,
  <span class="text-emerald-400">"supported_rails"</span>: [<span class="text-amber-300">"stripe"</span>, <span class="text-amber-300">"tempo"</span>, <span class="text-amber-300">"lightning"</span>, <span class="text-amber-300">"card"</span>],
  <span class="text-emerald-400">"endpoints"</span>: { ... }
}</code></pre>
                    </div>
                </div>
                <div class="flex gap-5">
                    <span class="step-num">2</span>
                    <div class="flex-1 min-w-0">
                        <h3 class="font-display font-semibold text-lg text-slate-900 mb-2">Call an endpoint that charges for access</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code><span class="text-emerald-400">$</span> curl -i https://api.example.com/v1/premium/data \
  -H <span class="text-amber-300">"Authorization: Bearer YOUR_TOKEN"</span>

<span class="text-red-400">HTTP/1.1 402 Payment Required</span>
WWW-Authenticate: Payment eyJpZC...
Content-Type: application/json

{<span class="text-emerald-400">"error"</span>:<span class="text-amber-300">"PAYMENT_REQUIRED"</span>,<span class="text-emerald-400">"pricing"</span>:{<span class="text-emerald-400">"amount_cents"</span>:50,<span class="text-emerald-400">"currency"</span>:<span class="text-amber-300">"USD"</span>,<span class="text-emerald-400">"rails"</span>:[<span class="text-amber-300">"stripe"</span>,<span class="text-amber-300">"tempo"</span>]}}</code></pre>
                    </div>
                </div>
                <div class="flex gap-5">
                    <span class="step-num">3</span>
                    <div class="flex-1 min-w-0">
                        <h3 class="font-display font-semibold text-lg text-slate-900 mb-2">Pay and receive data</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code><span class="text-emerald-400">$</span> curl https://api.example.com/v1/premium/data \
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
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Error Handling">
                Every failure returns a standard problem details response. Your agent can read it and see what went wrong.
            </x-site.section-head>
            <div class="grid md:grid-cols-2 gap-8">
                <div class="card-feature !p-8">
                    <h3 class="font-display text-xl font-bold text-slate-900 mb-3">Spending Limit Exceeded</h3>
                    <p class="text-slate-600 mb-4">The server returns this error when an agent has used up its daily budget or its budget for one payment.</p>
                    <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code>{
  <span class="text-emerald-400">"type"</span>: <span class="text-amber-300">"spending-limit-exceeded"</span>,
  <span class="text-emerald-400">"title"</span>: <span class="text-amber-300">"Daily budget exceeded"</span>,
  <span class="text-emerald-400">"detail"</span>: <span class="text-amber-300">"Agent agent-123 has spent $48.50 of $50.00 daily limit"</span>,
  <span class="text-emerald-400">"status"</span>: 402
}</code></pre>
                </div>
                <div class="card-feature !p-8">
                    <h3 class="font-display text-xl font-bold text-slate-900 mb-3">Settlement Failed</h3>
                    <p class="text-slate-600 mb-4">The server returns this error when the chosen payment rail rejects the payment.</p>
                    <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code>{
  <span class="text-emerald-400">"type"</span>: <span class="text-amber-300">"settlement-failed"</span>,
  <span class="text-emerald-400">"title"</span>: <span class="text-amber-300">"Payment settlement failed"</span>,
  <span class="text-emerald-400">"detail"</span>: <span class="text-amber-300">"Rail 'stripe' returned error: card_declined"</span>,
  <span class="text-emerald-400">"status"</span>: 402
}</code></pre>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="The platform supports x402, the Machine Payments Protocol and the Agent Payments Protocol">
        Mandates from the Agent Payments Protocol limit what an agent may spend. Your AI agents can choose the payment method that suits each payment.
        <x-slot:actions>
            <a href="{{ url('/features/zelta-cli') }}" class="btn-primary btn-lg">Zelta CLI</a>
            <a href="{{ url('/features/x402-protocol') }}" class="btn-outline-dark btn-lg">x402 Protocol</a>
            <a href="{{ url('/api/documentation') }}" class="btn-outline-dark btn-lg">Developer Docs</a>
        </x-slot:actions>
    </x-site.cta>

@endsection

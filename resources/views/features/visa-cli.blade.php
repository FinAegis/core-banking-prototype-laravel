@extends('layouts.public')

@section('title', 'Card-Payment Command-Line Adapter | ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Card-Payment Command-Line Adapter | ' . config('brand.name', 'Zelta'),
        'description' => 'This adapter connects a third-party card-payment command-line tool. AI agents can use it to pay for APIs by card, within spending limits and with a full audit trail.',
        'keywords' => 'card-payment command-line adapter, ai agent payments, Model Context Protocol tools, spending limits, invoice payments, agent commerce',
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Card-Payment Adapter', 'url' => url('/features/visa-cli')]
    ]" />
@endsection

@section('content')

    <x-site.hero title="Card-Payment Adapter">
        <x-slot:before>
            <p class="text-sm text-slate-400 mb-4">Card-payment adapter</p>
            @include('partials.breadcrumb', ['items' => [
                ['name' => 'Features', 'url' => url('/features')],
                ['name' => 'Card-Payment Adapter', 'url' => url('/features/visa-cli')]
            ]])
        </x-slot:before>
        <p>
            This adapter lets AI agents pay for APIs and services by card. It works through visa-cli, a third-party command-line tool for card payments. The tool is not affiliated with or endorsed by Visa. Each agent has its own budget. Parallel requests cannot push an agent over its spending limit. Every payment is kept in an audit trail. Integration adapters for third-party APIs; no partnership or endorsement implied.
        </p>
        <div class="mt-8 flex flex-wrap gap-x-6 gap-y-3">
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                2 agent tools
            </div>
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                3 console commands
            </div>
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                Unit and integration tests
            </div>
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                Demo and live drivers
            </div>
        </div>
    </x-site.hero>

    <!-- How It Works -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="How It Works">
                A payment goes through three steps. The agent does not need a person to help, and compliance teams can audit every step.
            </x-site.section-head>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <div class="card-feature !p-8">
                    <div class="step-num mb-5">1</div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-3">Agent Requests Payment</h3>
                    <p class="text-slate-500 text-sm">An AI agent calls the <code class="text-xs bg-slate-50 px-1.5 py-0.5 rounded border border-slate-200">visacli.payment</code> tool over the Model Context Protocol. A developer can instead call <code class="text-xs bg-slate-50 px-1.5 py-0.5 rounded border border-slate-200">POST /billing/invoices/{id}/pay</code>.</p>
                </div>
                <div class="card-feature !p-8">
                    <div class="step-num mb-5">2</div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-3">Budget Reserved</h3>
                    <p class="text-slate-500 text-sm">The adapter checks the spending limit and reserves the amount while it holds a lock on the database row. Two requests from the same agent at the same time cannot go over the daily budget.</p>
                </div>
                <div class="card-feature !p-8">
                    <div class="step-num mb-5">3</div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-3">Payment Settles</h3>
                    <p class="text-slate-500 text-sm">The payment is made with the card that is enrolled in the third-party tool. Each change of status is stored as an event that is kept for audit.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Use Cases -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="What Agents Pay For">
                The adapter is meant for AI agents that buy services on their own.
            </x-site.section-head>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <div class="card-feature p-8">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16l4.586-4.586a2 2 0 012.828 0L16 16m-2-2l1.586-1.586a2 2 0 012.828 0L20 14m-6-6h.01M6 20h12a2 2 0 002-2V6a2 2 0 00-2-2H6a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">API-Metered Services</h3>
                    <p class="text-slate-500 text-sm">The agent can pay for any API that charges per call. Examples are image generation, large language models, speech synthesis and translation. The agent decides when to buy and what to buy.</p>
                </div>
                <div class="card-feature p-8">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Datasets &amp; Research</h3>
                    <p class="text-slate-500 text-sm">A research pipeline can buy data through its agent. Examples are market data feeds, satellite images, academic papers and private datasets.</p>
                </div>
                <div class="card-feature p-8">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Developer Invoice Collection</h3>
                    <p class="text-slate-500 text-sm">The banking-as-a-service module bills its partners with monthly invoices from $99 to $1,999. One API call collects such an invoice through the existing billing system.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Core Capabilities -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Core Capabilities">
                The adapter has six parts. They cover agent payments, card enrolment, invoice collection and tools for operators.
            </x-site.section-head>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.75 17L9 20l-1 1h8l-1-1-.75-3M3 13h18M5 17h14a2 2 0 002-2V5a2 2 0 00-2-2H5a2 2 0 00-2 2v10a2 2 0 002 2z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Tools for AI Agents</h3>
                    <p class="text-slate-500 text-sm">The <code>visacli.payment</code> tool makes a payment. The <code>visacli.cards</code> tool lists the enrolled cards. Both are in the internal Model Context Protocol tool registry, next to the x402 and Agent Protocol tools.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Safe Spending Limits</h3>
                    <p class="text-slate-500 text-sm">Each agent has a daily budget and a limit for each payment. The adapter locks the budget row while it checks it, so parallel requests from the same agent cannot go over the budget.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Invoice Payment Gateway</h3>
                    <p class="text-slate-500 text-sm">Partner invoices are paid through <code>POST /billing/invoices/{'{id}'}/pay</code>. On success the partner's invoice is marked as paid. This gives the banking-as-a-service module a way to collect payments.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Card Enrollment Bridge</h3>
                    <p class="text-slate-500 text-sm">Enrolled cards are copied to the CardIssuance domain through <code>VisaCliCardEnrolled</code> events. You see all cards in one place, and the two domains stay separate.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Event-Sourced Audit Trail</h3>
                    <p class="text-slate-500 text-sm">The adapter records five domain events with Spatie Event Sourcing. They are <code>PaymentInitiated</code>, <code>Completed</code>, <code>Failed</code>, <code>CardEnrolled</code> and <code>CardRemoved</code>. They are written to an append-only event store.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Console Commands</h3>
                    <p class="text-slate-500 text-sm">Operators have three Artisan commands. <code>visa:status</code> shows the state of the adapter, <code>visa:enroll</code> enrols a card and <code>visa:pay</code> makes a payment by hand. Each command asks for confirmation before it acts.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- Architecture -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Domain Architecture">
                The adapter is its own domain with a demo driver and a live driver. It does not depend on the CardIssuance or x402 domains.
            </x-site.section-head>
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-12">
                <div>
                    <h3 class="font-display font-semibold text-lg text-slate-900 mb-4">Domain Structure</h3>
                    <div class="bg-slate-900 rounded-xl p-6 font-mono text-sm text-slate-300 overflow-x-auto">
<pre><span class="text-slate-500">app/Domain/VisaCli/</span>
  <span class="text-blue-400">Contracts/</span>     VisaCliClientInterface
                 VisaCliPaymentGatewayInterface
  <span class="text-emerald-400">Services/</span>      DemoVisaCliClient <span class="text-slate-500">(cache-based mock)</span>
                 VisaCliProcessClient <span class="text-slate-500">(real binary)</span>
                 VisaCliPaymentService
                 VisaCliSpendingLimitService
                 VisaCliCardEnrollmentService
                 VisaCliPaymentGatewayService
  <span class="text-amber-400">Models/</span>        VisaCliPayment
                 VisaCliEnrolledCard
                 VisaCliSpendingLimit
  <span class="text-purple-400">Events/</span>        PaymentInitiated, Completed, Failed
                 CardEnrolled, CardRemoved</pre>
                    </div>
                </div>
                <div>
                    <h3 class="font-display font-semibold text-lg text-slate-900 mb-4">Security Hardening</h3>
                    <div class="space-y-4">
                        <div class="card-feature p-4">
                            <div class="flex items-center gap-3 mb-1">
                                <span class="w-2 h-2 rounded-full bg-slate-400" aria-hidden="true"></span>
                                <span class="font-semibold text-sm text-slate-900">Blocked internal addresses</span>
                            </div>
                            <p class="text-xs text-slate-500 ml-5">A payment URL may not point to an internal address such as localhost, 169.254.x, 10.x or 192.168.x. Only http and https are allowed.</p>
                        </div>
                        <div class="card-feature p-4">
                            <div class="flex items-center gap-3 mb-1">
                                <span class="w-2 h-2 rounded-full bg-slate-400" aria-hidden="true"></span>
                                <span class="font-semibold text-sm text-slate-900">Locked spending checks</span>
                            </div>
                            <p class="text-xs text-slate-500 ml-5">The adapter locks the budget row during the check and the reservation. Parallel requests cannot go over the budget.</p>
                        </div>
                        <div class="card-feature p-4">
                            <div class="flex items-center gap-3 mb-1">
                                <span class="w-2 h-2 rounded-full bg-slate-400" aria-hidden="true"></span>
                                <span class="font-semibold text-sm text-slate-900">Signed webhooks</span>
                            </div>
                            <p class="text-xs text-slate-500 ml-5">Each webhook must carry a valid SHA-256 signature and a timestamp from the last 5 minutes. This stops old messages from being sent again. The production site rejects unsigned webhooks.</p>
                        </div>
                        <div class="card-feature p-4">
                            <div class="flex items-center gap-3 mb-1">
                                <span class="w-2 h-2 rounded-full bg-slate-400" aria-hidden="true"></span>
                                <span class="font-semibold text-sm text-slate-900">Log Redaction</span>
                            </div>
                            <p class="text-xs text-slate-500 ml-5">GitHub tokens are removed from the tool's error output before it is written to the log.</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Quick Start -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Quick Start">
                Three commands take you from setup to a first payment.
            </x-site.section-head>
            <div class="space-y-8 max-w-4xl">
                <div class="flex gap-6">
                    <div class="step-num">1</div>
                    <div class="flex-1">
                        <h3 class="font-display font-semibold text-lg text-slate-900 mb-2">Switch it on in .env</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code>VISACLI_ENABLED=true
VISACLI_DRIVER=demo          <span class="text-slate-500"># or "process" for real visa-cli binary</span>
VISACLI_DAILY_LIMIT=10000    <span class="text-slate-500"># $100.00 daily limit (cents)</span>
VISACLI_PER_TX_LIMIT=1000    <span class="text-slate-500"># $10.00 per transaction (cents)</span></code></pre>
                    </div>
                </div>
                <div class="flex gap-6">
                    <div class="step-num">2</div>
                    <div class="flex-1">
                        <h3 class="font-display font-semibold text-lg text-slate-900 mb-2">Verify the integration</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code><span class="text-emerald-400">$</span> php artisan visa:status

<span class="text-slate-500">Visa CLI Status</span>
+---------------+-----------+
| Property      | Value     |
+---------------+-----------+
| Initialized   | Yes       |
| Driver        | demo      |
| Enrolled Cards| 0         |
+---------------+-----------+</code></pre>
                    </div>
                </div>
                <div class="flex gap-6">
                    <div class="step-num">3</div>
                    <div class="flex-1">
                        <h3 class="font-display font-semibold text-lg text-slate-900 mb-2">Make a payment</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code><span class="text-emerald-400">$</span> php artisan visa:pay https://api.example.com/generate --amount=500 --agent=image-bot

<span class="text-slate-500">Processing payment...</span>
  URL:    https://api.example.com/generate
  Amount: $5.00
  Agent:  image-bot

<span class="text-emerald-400">Payment completed!</span>
+------------+------------------------------+
| Reference  | visa_pay_demo_a1b2c3d4e5f6   |
| Status     | completed                    |
| Amount     | $5.00                        |
+------------+------------------------------+</code></pre>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Visa CLI vs x402 -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Card-payment tool compared with x402">
                The two payment rails suit different cases. You can use both in the same platform.
            </x-site.section-head>
            <div class="card-elevated overflow-hidden max-w-4xl">
                <table class="w-full text-sm">
                    <thead class="bg-slate-50 border-b border-slate-200">
                        <tr>
                            <th class="text-left py-4 px-6 font-semibold text-slate-900"></th>
                            <th class="text-center py-4 px-6 font-semibold text-slate-900">Card-payment tool</th>
                            <th class="text-center py-4 px-6 font-semibold text-slate-900">x402 Protocol</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr><td class="py-3 px-6 text-slate-700">Payment method</td><td class="py-3 px-6 text-center text-slate-600">Card, through the third-party tool</td><td class="py-3 px-6 text-center text-slate-600">USDC on-chain</td></tr>
                        <tr><td class="py-3 px-6 text-slate-700">Settlement</td><td class="py-3 px-6 text-center text-slate-600">Through the card network</td><td class="py-3 px-6 text-center text-slate-600">On the blockchain</td></tr>
                        <tr><td class="py-3 px-6 text-slate-700">Best for</td><td class="py-3 px-6 text-center text-slate-600">Traditional APIs and software services</td><td class="py-3 px-6 text-center text-slate-600">APIs that accept crypto</td></tr>
                        <tr><td class="py-3 px-6 text-slate-700">Sign-in</td><td class="py-3 px-6 text-center text-slate-600">GitHub account and an enrolled card</td><td class="py-3 px-6 text-center text-slate-600">Wallet signature</td></tr>
                        <tr><td class="py-3 px-6 text-slate-700">Agent spending limits</td><td class="py-3 px-6 text-center"><svg class="w-5 h-5 text-blue-600 mx-auto" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg></td><td class="py-3 px-6 text-center"><svg class="w-5 h-5 text-blue-600 mx-auto" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg></td></tr>
                        <tr><td class="py-3 px-6 text-slate-700">Agent tool</td><td class="py-3 px-6 text-center"><code class="text-xs">visacli.payment</code></td><td class="py-3 px-6 text-center"><code class="text-xs">x402.payment</code></td></tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <x-site.cta title="Try the card-payment adapter">
        Switch on the demo driver and run <code class="bg-slate-100 px-1.5 py-0.5 rounded text-slate-800">visa:status</code>. This takes about a minute.
        <x-slot:actions>
            <a href="{{ url('/developers') }}" class="btn-primary btn-lg">Developer Docs</a>
            <a href="{{ route('features.show', 'x402-protocol') }}" class="btn-outline-dark btn-lg">Compare with x402</a>
        </x-slot:actions>
        <x-slot:after>
            Related: <a href="{{ url('/features/zelta-cli') }}" class="site-link">Zelta CLI</a> &middot;
            <a href="{{ url('/features/machine-payments') }}" class="site-link">Machine Payments</a>
        </x-slot:after>
    </x-site.cta>

@endsection

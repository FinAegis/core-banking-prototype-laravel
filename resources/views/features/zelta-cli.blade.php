@extends('layouts.public')

@section('title', 'Zelta CLI for Payments from the Terminal | ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Zelta CLI for Payments from the Terminal - ' . config('brand.name', 'Zelta'),
        'description' => 'The Zelta CLI is a command-line tool for the Zelta API. It pays for API endpoints, sends SMS and shows wallet and payment history. Every command can print JSON for scripts, build pipelines and AI agents.',
        'keywords' => 'zelta cli, payment command line, sms command line, terminal payments, json output, build pipeline payments, ai agent command line, command line banking',
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Zelta CLI', 'url' => url('/features/zelta-cli')]
    ]" />
@endsection

@section('content')

    <x-site.hero title="Zelta CLI">
        <x-slot:before>
            <p class="text-sm text-slate-400 mb-4">Version 0.3.0 &middot; 27 commands</p>
            @include('partials.breadcrumb', ['items' => [
                ['name' => 'Features', 'url' => url('/features')],
                ['name' => 'Zelta CLI', 'url' => url('/features/zelta-cli')]
            ]])
        </x-slot:before>
        <p>
            The Zelta CLI is a command-line tool for the Zelta API. You can pay for API endpoints, send SMS and look up wallet and payment history from your terminal.
            Every command can print JSON, so scripts, build pipelines and AI agents can read the output.
        </p>
        <div class="mt-8 flex flex-wrap gap-x-6 gap-y-3">
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                JSON Output
            </div>
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                Several payment rails
            </div>
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                SMS
            </div>
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                Works in build pipelines
            </div>
        </div>
    </x-site.hero>

    <!-- Command Reference -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Command Reference">
                Add <code class="text-sm bg-slate-100 px-1.5 py-0.5 rounded border border-slate-200">--json</code> to a command to get structured JSON. You can then pass the output to other tools.
            </x-site.section-head>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Payments</h3>
                    <p class="text-slate-500 text-sm"><code>zelta pay:send</code> pays for an API endpoint that asks for payment. With <code>--yes</code> it pays without asking, and <code>--max-cents</code> sets the most it may pay. <code>zelta pay:list</code>, <code>zelta pay:status</code> and <code>zelta pay:stats</code> show past payments, one payment's status and totals.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 10h.01M12 10h.01M16 10h.01M9 16H5a2 2 0 01-2-2V6a2 2 0 012-2h14a2 2 0 012 2v8a2 2 0 01-2 2h-5l-5 5v-5z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">SMS</h3>
                    <p class="text-slate-500 text-sm"><code>zelta sms:send</code> sends a message through VertexSMS. <code>zelta sms:status</code> checks whether it was delivered, and <code>zelta sms:rates</code> shows the price for each country.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2m-6 9l2 2 4-4"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Configuration</h3>
                    <p class="text-slate-500 text-sm"><code>zelta config</code> shows the current settings and lets you change them. <code>zelta whoami</code> shows which account you are signed in to.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Bank Transfers and Plans</h3>
                    <p class="text-slate-500 text-sm"><code>zelta ramp:kyc-link</code> gets the identity check link for bank transfers. <code>zelta ramp:status</code> shows the setup status, and <code>zelta subscription:status</code> shows your plan.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Authentication</h3>
                    <p class="text-slate-500 text-sm"><code>zelta auth:login</code> signs you in with a personal access token. <code>zelta auth:status</code>, <code>zelta auth:token</code> and <code>zelta auth:logout</code> check, show and remove it.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 10V3L4 14h7v7l9-11h-7z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Wallet &amp; Agents</h3>
                    <p class="text-slate-500 text-sm">You can see wallet balances and activity, set spending limits and register agents. The CLI can also generate a client library in 6 languages.</p>
                    <div class="space-y-1.5 font-mono text-xs mt-3">
                        <div class="text-slate-600"><span class="text-slate-800">wallet:balance</span> &middot; <span class="text-slate-800">limits:set</span> &middot; <span class="text-slate-800">agents:register</span> &middot; <span class="text-slate-800">sdk:generate</span></div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Quick Start -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Quick Start">
                Four steps take you from installing the tool to using payment data in your scripts.
            </x-site.section-head>
            <div class="space-y-8 max-w-4xl">
                <div class="flex gap-6">
                    <div class="step-num">1</div>
                    <div class="flex-1">
                        <h3 class="font-display font-semibold text-lg text-slate-900 mb-2">Install the CLI</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code><span class="text-emerald-400">$</span> npm install -g @finaegis/cli

<span class="text-slate-500"># Verify installation</span>
<span class="text-emerald-400">$</span> zelta --version
zelta/0.3.0 linux-x64 node-v20.11.0</code></pre>
                    </div>
                </div>
                <div class="flex gap-6">
                    <div class="step-num">2</div>
                    <div class="flex-1">
                        <h3 class="font-display font-semibold text-lg text-slate-900 mb-2">Authenticate</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code><span class="text-slate-500"># Create a personal access token in the dashboard (Profile &rarr; API Tokens)</span>
<span class="text-emerald-400">$</span> zelta auth:login --key &lt;api-token&gt;

<span class="text-slate-500">Verifying token against the API...</span>
<span class="text-emerald-400">Authenticated as dev@example.com (profile 'default')</span>
Token saved to ~/.zelta/credentials.json</code></pre>
                    </div>
                </div>
                <div class="flex gap-6">
                    <div class="step-num">3</div>
                    <div class="flex-1">
                        <h3 class="font-display font-semibold text-lg text-slate-900 mb-2">Query payments</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code><span class="text-emerald-400">$</span> zelta pay:list --json

<span class="text-slate-500">[</span>
  { <span class="text-emerald-400">"id"</span>: <span class="text-amber-300">"pay_8f3a..."</span>, <span class="text-emerald-400">"amount"</span>: 1500, <span class="text-emerald-400">"status"</span>: <span class="text-amber-300">"settled"</span>, <span class="text-emerald-400">"rail"</span>: <span class="text-amber-300">"x402"</span> },
  { <span class="text-emerald-400">"id"</span>: <span class="text-amber-300">"pay_2c7b..."</span>, <span class="text-emerald-400">"amount"</span>: 990, <span class="text-emerald-400">"status"</span>: <span class="text-amber-300">"settled"</span>, <span class="text-emerald-400">"rail"</span>: <span class="text-amber-300">"stripe"</span> }
<span class="text-slate-500">]</span></code></pre>
                    </div>
                </div>
                <div class="flex gap-6">
                    <div class="step-num">4</div>
                    <div class="flex-1">
                        <h3 class="font-display font-semibold text-lg text-slate-900 mb-2">Use the output in scripts and agents</h3>
                        <pre class="bg-slate-900 text-slate-300 rounded-xl p-4 text-sm overflow-x-auto"><code><span class="text-slate-500"># AI agent consumes JSON output directly</span>
<span class="text-emerald-400">$</span> zelta pay:list --json | jq '.[] | select(.status == "settled")'

<span class="text-slate-500"># CI/CD: fail pipeline if payments are failing</span>
<span class="text-emerald-400">$</span> zelta pay:stats --json --period day | jq -e '.failed == 0'

<span class="text-slate-500"># Bulk SMS from a file</span>
<span class="text-emerald-400">$</span> cat contacts.json | jq -c '.[]' | while read c; do
    zelta sms:send --to $(echo $c | jq -r .phone) --message "Your code: $(openssl rand -hex 3)"
  done</code></pre>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <!-- Features Grid -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Built for Automation">
                The tool is made for scripts, build pipelines and AI agents.
            </x-site.section-head>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 7v10c0 2.21 3.582 4 8 4s8-1.79 8-4V7M4 7c0 2.21 3.582 4 8 4s8-1.79 8-4M4 7c0-2.21 3.582-4 8-4s8 1.79 8 4"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Structured JSON Output</h3>
                    <p class="text-slate-500 text-sm">Every command supports <code>--json</code> for output that programs can read. You can pass it to <code>jq</code> or to a script, or let an AI agent read it.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 4v5h.582m15.356 2A8.001 8.001 0 004.582 9m0 0H9m11 11v-5h-.581m0 0a8.003 8.003 0 01-15.357-2m15.357 2H15"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Payment Rails</h3>
                    <p class="text-slate-500 text-sm">When an endpoint asks for payment, the CLI reads the challenge and picks the rail from it. It pays Machine Payments Protocol challenges by itself. An x402 challenge needs a key on your device, so the CLI shows what the payment requires instead of paying it. Integration adapters for third-party APIs; no partnership or endorsement implied.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Stored Credentials</h3>
                    <p class="text-slate-500 text-sm">The CLI keeps your token in <code>~/.zelta/credentials.json</code>. Only your user account can read the file. You can keep several profiles and switch between them.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Spending Limits</h3>
                    <p class="text-slate-500 text-sm">Each agent can have a daily budget and a limit for each payment. The server enforces them. <code>limits:set</code>, <code>limits:list</code> and <code>limits:remove</code> manage them.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 9l3 3-3 3m5 0h3M5 20h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Shell Completions</h3>
                    <p class="text-slate-500 text-sm">The built-in <code>completion</code> command adds tab completion for bash, zsh and fish. It suggests commands and options as you type.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 17v-2m3 2v-4m3 4v-6m2 10H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Payment History</h3>
                    <p class="text-slate-500 text-sm"><code>pay:list</code> shows recent x402 payments. You can filter by status or network. <code>wallet:transactions</code> shows the wallet's recent activity.</p>
                </div>
            </div>
        </div>
    </section>

    <x-site.cta title="Start building with Zelta CLI">
        Install the CLI and sign in with your token. You can then make your first paid request.
        <x-slot:actions>
            <a href="{{ url('/developers') }}" class="btn-primary btn-lg">Developer Docs</a>
            <a href="{{ route('features.show', 'machine-payments') }}" class="btn-outline-dark btn-lg">Machine Payments</a>
        </x-slot:actions>
        <x-slot:after>
            Related: <a href="{{ url('/features/x402-protocol') }}" class="site-link">x402 Protocol</a> &middot;
            <a href="{{ url('/features/machine-payments') }}" class="site-link">Machine Payments</a> &middot;
            <a href="{{ url('/features/visa-cli') }}" class="site-link">Card-Payment Adapter</a>
        </x-slot:after>
    </x-site.cta>

@endsection

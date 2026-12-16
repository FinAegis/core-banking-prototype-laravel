@extends('layouts.public')

@section('title', 'Virtuals Protocol Adapter for AI Agent Commerce | ' . config('brand.name', 'Zelta'))

@section('seo')
    @include('partials.seo', [
        'title' => 'Virtuals Protocol Adapter for AI Agent Commerce - ' . config('brand.name', 'Zelta'),
        'description' => 'An integration adapter for the Agent Commerce Protocol of the Virtuals Protocol. It tracks agent tokens, enforces spending limits and pays for services on behalf of agents. Integration adapters for third-party APIs; no partnership or endorsement implied.',
        'keywords' => 'virtuals protocol, agent commerce protocol, ai agent commerce, agent token, agent economic output, pimlico, autonomous agents, agent banking, ' . config('brand.name', 'Zelta'),
    ])

    {{-- Schema.org Markup --}}
    <x-schema type="software" />
    <x-schema type="breadcrumb" :data="[
        ['name' => 'Home', 'url' => url('/')],
        ['name' => 'Features', 'url' => url('/features')],
        ['name' => 'Virtuals Protocol', 'url' => url('/features/virtuals-protocol')]
    ]" />
@endsection

@section('content')

    <x-site.hero title="AI Agent Commerce">
        <x-slot:before>
            <p class="text-sm text-slate-400 mb-4">Virtuals Protocol adapter</p>
            @include('partials.breadcrumb', ['items' => [
                ['name' => 'Features', 'url' => url('/features')],
                ['name' => 'Virtuals Protocol', 'url' => url('/features/virtuals-protocol')]
            ]])
        </x-slot:before>
        <p>
            {{ config('brand.name', 'Zelta') }} includes an integration adapter for the Agent Commerce Protocol of the Virtuals Protocol. Agents from that network can use it to pay for services within spending limits. No partnership or endorsement is implied.
        </p>
        <div class="mt-8 flex flex-wrap gap-x-6 gap-y-3">
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                Adapter operations
            </div>
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                Agent token tracking
            </div>
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                Agent economic output reports
            </div>
            <div class="flex items-center gap-2 text-sm text-slate-400">
                <svg class="w-4 h-4 text-blue-300" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
                Spending limits
            </div>
        </div>
    </x-site.hero>

    <!-- How It Works -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="How It Works">
                A request from an agent becomes a payment in three steps.
            </x-site.section-head>
            <div class="grid grid-cols-1 md:grid-cols-3 gap-8">
                <div class="card-feature !p-8">
                    <div class="step-num mb-5">1</div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-3">The agent starts a job</h3>
                    <p class="text-slate-500 text-sm">An agent searches the Agent Commerce Protocol marketplace and finds the adapter's services. It then starts a job, such as a compliance check or a payment.</p>
                </div>
                <div class="card-feature !p-8">
                    <div class="step-num mb-5">2</div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-3">Limits are checked</h3>
                    <p class="text-slate-500 text-sm">{{ config('brand.name', 'Zelta') }} checks the agent's TrustCert identity and status. It then applies the agent's daily budget and its limit for each payment. The limits are enforced in the database. The adapter can also describe them as a spending policy for a Pimlico smart account, and enforcement through Pimlico is planned.</p>
                </div>
                <div class="card-feature !p-8">
                    <div class="step-num mb-5">3</div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-3">The payment is made</h3>
                    <p class="text-slate-500 text-sm">The adapter pays for the requested service through the card-payment adapter. Every step is stored as an event, so it can be audited later.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- ACP Service Catalog -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="Example adapter operations (sandbox)">
                Agents from the Virtuals Protocol can call these operations through the adapter.
            </x-site.section-head>
            <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-8">
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-2.5L13.732 4c-.77-.833-1.964-.833-2.732 0L4.082 16.5c-.77.833.192 2.5 1.732 2.5z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Compliance Check</h3>
                    <p class="text-slate-500 text-sm">The adapter confirms the agent's TrustCert identity and reports whether the agent is active. Payments only run for agents that are registered and active.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 15v2m-6 4h12a2 2 0 002-2v-6a2 2 0 00-2-2H6a2 2 0 00-2 2v6a2 2 0 002 2zm10-10V7a4 4 0 00-8 0v4h8z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Fraud Shield</h3>
                    <p class="text-slate-500 text-sm">An agent can ask the adapter to assess a payment for fraud. In this version the request is recorded and returns a neutral risk score.</p>
                </div>
                <div class="card-feature">
                    <div class="icon-box mb-4">
                        <svg class="w-6 h-6" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
                    </div>
                    <h3 class="font-display text-lg font-semibold text-slate-900 mb-2">Execute Payment</h3>
                    <p class="text-slate-500 text-sm">The adapter pays for a web address on behalf of the agent. Before it pays, it reserves the amount from the budget while it holds a lock on the database row.</p>
                </div>
            </div>
        </div>
    </section>

    <!-- For Agent Developers -->
    <section class="site-section bg-white">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head title="For Agent Developers">
                A Virtuals agent can call the {{ config('brand.name', 'Zelta') }} adapter with a few lines of TypeScript.
            </x-site.section-head>
            <div class="max-w-4xl">
            <div class="bg-slate-900 rounded-xl p-6 font-mono text-sm text-slate-300 overflow-x-auto">
<pre><span class="text-slate-500">// Install: npm i @virtuals-protocol/acp-node</span>
<span class="text-violet-400">import</span> AcpClient <span class="text-violet-400">from</span> <span class="text-emerald-400">"@virtuals-protocol/acp-node"</span>;

<span class="text-slate-500">// Browse for {{ config('brand.name', 'Zelta') }}'s adapter operations</span>
<span class="text-blue-400">const</span> services = <span class="text-violet-400">await</span> acpClient.browseAgents({
  query: <span class="text-emerald-400">"spending limits payments"</span>
});

<span class="text-slate-500">// Hire {{ config('brand.name', 'Zelta') }} to execute a payment</span>
<span class="text-blue-400">const</span> job = <span class="text-violet-400">await</span> acpClient.initiateJob({
  providerId: <span class="text-emerald-400">"your-provider-id"</span>,
  serviceType: <span class="text-emerald-400">"payments"</span>,
  params: {
    chain: <span class="text-emerald-400">"base"</span>,
    dailyLimit: <span class="text-amber-400">50000</span>
  }
});

<span class="text-slate-500">// Monitor job status</span>
<span class="text-blue-400">const</span> status = <span class="text-violet-400">await</span> acpClient.getJobStatus(job.id);
console.log(status);</pre>
            </div>
            <p class="text-sm text-slate-500 mt-4">The Agent Commerce Protocol SDK finds services, negotiates and handles payment between agents. {{ config('brand.name', 'Zelta') }} carries out the jobs on the provider side.</p>
            </div>
        </div>
    </section>

    <!-- Virtuals x Zelta Comparison -->
    <section class="site-section bg-slate-50 border-y border-slate-200">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8">
            <x-site.section-head :title="'Virtuals and ' . config('brand.name', 'Zelta')">
                The two systems do different jobs. The Virtuals Protocol runs the agents. {{ config('brand.name', 'Zelta') }} provides the wallet and the spending limits.
            </x-site.section-head>
            <div class="card-elevated overflow-hidden max-w-4xl">
                <table class="w-full text-sm">
                    <thead class="bg-slate-50 border-b border-slate-200">
                        <tr>
                            <th class="text-left py-4 px-6 font-semibold text-slate-900"></th>
                            <th class="text-center py-4 px-6 font-semibold text-slate-900">Virtuals Protocol</th>
                            <th class="text-center py-4 px-6 font-semibold text-slate-900">{{ config('brand.name', 'Zelta') }}</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-100">
                        <tr>
                            <td class="py-3 px-6 text-slate-700">Core role</td>
                            <td class="py-3 px-6 text-center text-slate-600">Runs the agents and their logic</td>
                            <td class="py-3 px-6 text-center text-slate-600">Wallet and spending limits</td>
                        </tr>
                        <tr>
                            <td class="py-3 px-6 text-slate-700">Agent tokens</td>
                            <td class="py-3 px-6 text-center"><svg class="w-5 h-5 text-blue-600 mx-auto" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg></td>
                            <td class="py-3 px-6 text-center text-slate-500">&mdash;</td>
                        </tr>
                        <tr>
                            <td class="py-3 px-6 text-slate-700">Agent marketplace</td>
                            <td class="py-3 px-6 text-center"><svg class="w-5 h-5 text-blue-600 mx-auto" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg></td>
                            <td class="py-3 px-6 text-center text-slate-500">&mdash;</td>
                        </tr>
                        <tr>
                            <td class="py-3 px-6 text-slate-700">Spending limits</td>
                            <td class="py-3 px-6 text-center text-slate-500">&mdash;</td>
                            <td class="py-3 px-6 text-center"><svg class="w-5 h-5 text-blue-600 mx-auto" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg></td>
                        </tr>
                        <tr>
                            <td class="py-3 px-6 text-slate-700">Agent economic output reports</td>
                            <td class="py-3 px-6 text-center"><svg class="w-5 h-5 text-blue-600 mx-auto" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg></td>
                            <td class="py-3 px-6 text-center"><svg class="w-5 h-5 text-blue-600 mx-auto" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg></td>
                        </tr>
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    <x-site.cta title="Connect a Virtuals agent">
        Connect your Virtuals agent to {{ config('brand.name', 'Zelta') }} through the Agent Commerce Protocol. The agent then gets a wallet with spending limits.
        <x-slot:actions>
            <a href="{{ url('/developers') }}" class="btn-primary btn-lg">Developer Docs</a>
            <a href="{{ route('features.show', 'visa-cli') }}" class="btn-outline-dark btn-lg">Card-Payment Adapter</a>
        </x-slot:actions>
    </x-site.cta>

@endsection
